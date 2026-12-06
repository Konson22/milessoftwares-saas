import { Form, Head } from '@inertiajs/react';
import {
    ArrowRight,
    ArrowRightLeft,
    CheckCheck,
    Clock,
    Coffee,
    Fuel,
    LogOut,
    Repeat,
    ShieldCheck,
    TimerReset,
    X,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { AppDialog } from '@/components/dialogs';
import { Field } from '@/components/field';
import { RowActions, type RowAction } from '@/components/row-actions';

type Assignment = {
    id: string;
    attendant: string;
    attendantId: string;
    pump: string;
    nozzle: string;
    status: string;
    startedAt: string | null;
    endedAt: string | null;
    opening: string | null;
    closing: string | null;
    active: boolean;
};

type Handover = {
    id: string;
    nozzle: string;
    status: string;
    outgoing: string | null;
    incoming: string;
    at: string | null;
    closing: string;
    opening: string;
    event: string | null;
};

type Break = {
    id: string;
    reason: string;
    attendant: string;
    nozzle: string;
    reading: string;
    started_at: string | null;
    ended_at: string | null;
    nozzle_available: boolean;
    covered: boolean;
};

type Dialog =
    | { kind: 'handover' | 'reassign' | 'break' | 'depart'; row: Assignment }
    | { kind: 'reject'; handover: Handover }
    | { kind: 'endBreak'; brk: Break };

const time = (iso: string | null) =>
    iso
        ? new Date(iso).toLocaleTimeString([], {
              hour: '2-digit',
              minute: '2-digit',
          })
        : '';

const initials = (name: string) =>
    name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');

const TONES = {
    success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    info: 'bg-blue-50 text-blue-700 ring-blue-200',
    warning: 'bg-amber-50 text-amber-800 ring-amber-200',
    danger: 'bg-red-50 text-red-700 ring-red-200',
    neutral: 'bg-slate-100 text-slate-600 ring-slate-200',
} as const;
const DOTS = {
    success: 'bg-emerald-500',
    info: 'bg-blue-500',
    warning: 'bg-amber-500',
    danger: 'bg-red-500',
    neutral: 'bg-slate-400',
} as const;

function Pill({
    tone,
    children,
}: {
    tone: keyof typeof TONES;
    children: ReactNode;
}) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
                TONES[tone],
            )}
        >
            <span
                aria-hidden
                className={cn('size-1.5 rounded-full', DOTS[tone])}
            />
            {children}
        </span>
    );
}

const HANDOVER_STATUS: Record<
    string,
    { label: string; tone: keyof typeof TONES }
> = {
    requested: { label: 'Waiting to verify', tone: 'warning' },
    verified: { label: 'Verified, to approve', tone: 'info' },
    approved: { label: 'Approved', tone: 'success' },
    rejected: { label: 'Rejected', tone: 'danger' },
};

const ASSIGNMENT_STATUS: Record<
    string,
    { label: string; tone: keyof typeof TONES }
> = {
    active: { label: 'On the pump', tone: 'success' },
    break: { label: 'On break', tone: 'warning' },
    closed: { label: 'Finished', tone: 'neutral' },
};

const statusOf = (
    map: Record<string, { label: string; tone: keyof typeof TONES }>,
    status: string,
) => map[status] ?? { label: status.replace(/_/g, ' '), tone: 'neutral' };

/**
 * Who is on which pump of the open shift, handing a pump to another
 * attendant (the meter reading changes hands, the cash does not), breaks,
 * and the approvals they wait for.
 */
export default function Handovers({
    shift,
    assignments,
    handovers,
    attendants,
    canInitiate,
    canConfirm,
    canApprove,
    canReassign,
    breaks = [],
}: {
    shift: { id: string; number: string } | null;
    assignments: Assignment[];
    handovers: Handover[];
    attendants: { id: string; name: string }[];
    canInitiate: boolean;
    canConfirm: boolean;
    canApprove: boolean;
    canReassign: boolean;
    breaks?: Break[];
}) {
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const close = () => setDialog(null);

    const active = assignments.filter((row) => row.active);
    const waiting = handovers.filter(
        (row) => row.status === 'requested' || row.status === 'verified',
    );
    const onBreak = breaks.filter((row) => row.ended_at === null);
    const byNozzle = assignments.reduce<Record<string, Assignment[]>>(
        (groups, row) => {
            groups[row.nozzle] = [...(groups[row.nozzle] ?? []), row];
            return groups;
        },
        {},
    );

    const actionsFor = (row: Assignment): RowAction[] => [
        ...(canInitiate
            ? [
                  {
                      label: 'Hand over',
                      icon: ArrowRightLeft,
                      onSelect: () => setDialog({ kind: 'handover', row }),
                  },
              ]
            : []),
        ...(canReassign
            ? [
                  {
                      label: 'Break',
                      icon: Coffee,
                      onSelect: () => setDialog({ kind: 'break', row }),
                  },
                  {
                      label: 'Reassign',
                      icon: Repeat,
                      onSelect: () => setDialog({ kind: 'reassign', row }),
                  },
                  {
                      label: 'End dispensing',
                      icon: LogOut,
                      tone: 'danger' as const,
                      onSelect: () => setDialog({ kind: 'depart', row }),
                  },
              ]
            : []),
    ];

    if (shift === null) {
        return (
            <>
                <Head title="Handovers" />
                <PageHeader title="Pump handovers" />
                <Panel>
                    <PanelBody>
                        <EmptyState icon={Clock} title="No shift is open">
                            <p className="text-sm text-muted-foreground">
                                Open a shift and put attendants on pumps;
                                handovers happen during the shift.
                            </p>
                        </EmptyState>
                    </PanelBody>
                </Panel>
            </>
        );
    }

    return (
        <>
            <Head title="Handovers" />
            <PageHeader
                title="Pump handovers"
                description={`Shift ${shift.number}. A handover passes the pump and its meter reading to another attendant; the shift stays open and the cash each one took stays theirs.`}
            />

            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="On the pumps"
                    value={active.length}
                    hint="Attendants dispensing now"
                    icon={Fuel}
                    accent="emerald"
                />
                <StatCard
                    label="Waiting"
                    value={waiting.length}
                    hint="Handovers to verify or approve"
                    icon={ShieldCheck}
                    accent={waiting.length > 0 ? 'amber' : 'slate'}
                />
                <StatCard
                    label="On break"
                    value={onBreak.length}
                    hint={
                        onBreak.some((row) => !row.covered)
                            ? 'A pump is left without cover'
                            : 'Every break is covered'
                    }
                    icon={Coffee}
                    accent={
                        onBreak.some((row) => !row.covered) ? 'amber' : 'slate'
                    }
                />
                <StatCard
                    label="Handovers"
                    value={handovers.length}
                    hint="Recent, at this station"
                    icon={ArrowRightLeft}
                    accent="blue"
                />
            </div>

            {waiting.length > 0 && (
                <Panel className="mt-4 border-amber-300">
                    <PanelHeader
                        title="Waiting for you"
                        description="The incoming attendant's opening reading is checked, then a supervisor approves."
                    />
                    <ul className="divide-y">
                        {waiting.map((row) => {
                            const status = statusOf(
                                HANDOVER_STATUS,
                                row.status,
                            );
                            return (
                                <li
                                    key={row.id}
                                    className="flex flex-wrap items-center gap-3 px-4 py-3"
                                >
                                    <span className="flex size-10 items-center justify-center rounded-lg bg-amber-100 font-semibold text-amber-900">
                                        {row.nozzle}
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="flex flex-wrap items-center gap-1.5 font-medium">
                                            {row.outgoing ?? 'Previous'}
                                            <ArrowRight
                                                className="size-4 text-slate-400"
                                                aria-hidden
                                            />
                                            {row.incoming}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {time(row.at)} · closing{' '}
                                            {row.closing} L · opening{' '}
                                            {row.opening} L
                                            {row.event ? ` · ${row.event}` : ''}
                                        </p>
                                    </div>
                                    <Pill tone={status.tone}>
                                        {status.label}
                                    </Pill>
                                    <div className="flex flex-wrap gap-1.5">
                                        {row.status === 'requested' &&
                                            canConfirm && (
                                                <Form
                                                    action={`/petrol/handovers/${row.id}/confirm`}
                                                    method="post"
                                                    options={{
                                                        preserveScroll: true,
                                                    }}
                                                >
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                        variant="outline"
                                                    >
                                                        <CheckCheck
                                                            className="size-3.5"
                                                            aria-hidden
                                                        />
                                                        Verify opening
                                                    </Button>
                                                </Form>
                                            )}
                                        {canApprove && (
                                            <>
                                                <Form
                                                    action={`/petrol/handovers/${row.id}/approve`}
                                                    method="post"
                                                    options={{
                                                        preserveScroll: true,
                                                    }}
                                                >
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                    >
                                                        <ShieldCheck
                                                            className="size-3.5"
                                                            aria-hidden
                                                        />
                                                        Approve
                                                    </Button>
                                                </Form>
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="border-red-200 text-red-700 hover:bg-red-50"
                                                    onClick={() =>
                                                        setDialog({
                                                            kind: 'reject',
                                                            handover: row,
                                                        })
                                                    }
                                                >
                                                    <X
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                    Reject
                                                </Button>
                                            </>
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </Panel>
            )}

            <Panel className="mt-4">
                <PanelHeader
                    title="On the pumps now"
                    description="Hand a pump over, send someone on a break, or end their dispensing."
                />
                {active.length === 0 ? (
                    <PanelBody>
                        <EmptyState icon={Fuel} title="Nobody is on a pump">
                            <p className="text-sm text-muted-foreground">
                                Put attendants on pumps from the shift or the
                                Staff page.
                            </p>
                        </EmptyState>
                    </PanelBody>
                ) : (
                    <div className="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-3">
                        {active.map((row) => (
                            <article
                                key={row.id}
                                className="flex flex-col overflow-hidden rounded-xl border bg-card shadow-sm transition-shadow hover:border-slate-300 hover:shadow-md"
                            >
                                <div
                                    aria-hidden
                                    className="h-1 bg-emerald-500"
                                />
                                <div className="flex items-start gap-3 px-4 pt-4">
                                    <span className="flex size-11 shrink-0 items-center justify-center rounded-lg bg-slate-900 text-sm font-bold text-white">
                                        {row.nozzle}
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-xs font-medium tracking-wide text-slate-500 uppercase">
                                            Pump {row.pump}
                                        </p>
                                        <p className="mt-0.5 flex items-center gap-2 truncate font-semibold">
                                            <span className="flex size-6 items-center justify-center rounded-full bg-emerald-100 text-[10px] font-semibold text-emerald-800">
                                                {initials(row.attendant)}
                                            </span>
                                            {row.attendant}
                                        </p>
                                    </div>
                                    <Pill tone="success">On it</Pill>
                                </div>
                                <div className="grid grid-cols-2 gap-2 px-4 py-4">
                                    <div className="rounded-lg bg-slate-50 px-3 py-2">
                                        <p className="text-[11px] font-medium tracking-wide text-slate-500 uppercase">
                                            Since
                                        </p>
                                        <p className="mt-0.5 font-semibold tabular-nums">
                                            {time(row.startedAt) || '—'}
                                        </p>
                                    </div>
                                    <div className="rounded-lg bg-slate-50 px-3 py-2">
                                        <p className="text-[11px] font-medium tracking-wide text-slate-500 uppercase">
                                            Opening
                                        </p>
                                        <p className="mt-0.5 font-semibold tabular-nums">
                                            {row.opening
                                                ? `${row.opening} L`
                                                : '—'}
                                        </p>
                                    </div>
                                </div>
                                {actionsFor(row).length > 0 && (
                                    <div className="mt-auto border-t bg-slate-50 px-3 py-2.5">
                                        <RowActions
                                            actions={actionsFor(row)}
                                            inline={2}
                                            label={row.attendant}
                                            stretch
                                        />
                                    </div>
                                )}
                            </article>
                        ))}
                    </div>
                )}
            </Panel>

            {onBreak.length > 0 && (
                <Panel className="mt-4">
                    <PanelHeader title="On break" />
                    <ul className="divide-y">
                        {onBreak.map((row) => (
                            <li
                                key={row.id}
                                className="flex flex-wrap items-center gap-3 px-4 py-3"
                            >
                                <span className="flex size-10 items-center justify-center rounded-lg bg-amber-100 text-amber-900">
                                    <Coffee className="size-5" aria-hidden />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <p className="font-medium">
                                        {row.attendant} · {row.nozzle}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {row.reason} · since{' '}
                                        {time(row.started_at)} · meter{' '}
                                        {row.reading} L
                                    </p>
                                </div>
                                {row.covered ? (
                                    <Pill tone="info">Covered</Pill>
                                ) : (
                                    <Pill tone="warning">
                                        {row.nozzle_available
                                            ? 'Pump open, no cover'
                                            : 'Pump unattended'}
                                    </Pill>
                                )}
                                {canReassign && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            setDialog({
                                                kind: 'endBreak',
                                                brk: row,
                                            })
                                        }
                                    >
                                        <TimerReset
                                            className="size-3.5"
                                            aria-hidden
                                        />
                                        End break
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}

            <div className="mt-4 grid gap-4 xl:grid-cols-2">
                <Panel>
                    <PanelHeader
                        title="Today on each pump"
                        description="Who held each pump on this shift, in order."
                    />
                    {assignments.length === 0 ? (
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                No assignments on the open shift.
                            </p>
                        </PanelBody>
                    ) : (
                        <div className="grid gap-4 p-4">
                            {Object.entries(byNozzle).map(([nozzle, rows]) => (
                                <div key={nozzle} className="flex gap-3">
                                    <span className="flex h-8 min-w-10 items-center justify-center rounded-md bg-slate-900 px-2 text-xs font-bold text-white">
                                        {nozzle}
                                    </span>
                                    <ol className="relative flex-1 border-l-2 border-slate-200 pl-4">
                                        {rows.map((row) => {
                                            const status = statusOf(
                                                ASSIGNMENT_STATUS,
                                                row.active
                                                    ? 'active'
                                                    : row.status,
                                            );
                                            return (
                                                <li
                                                    key={row.id}
                                                    className="relative pb-3 last:pb-0"
                                                >
                                                    <span
                                                        aria-hidden
                                                        className={cn(
                                                            'absolute top-1.5 -left-[1.4rem] size-2.5 rounded-full ring-2 ring-white',
                                                            DOTS[status.tone],
                                                        )}
                                                    />
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="text-sm font-medium">
                                                            {row.attendant}
                                                        </span>
                                                        <Pill
                                                            tone={status.tone}
                                                        >
                                                            {status.label}
                                                        </Pill>
                                                    </div>
                                                    <p className="text-xs text-muted-foreground tabular-nums">
                                                        {time(row.startedAt) ||
                                                            '—'}
                                                        –
                                                        {row.endedAt
                                                            ? time(row.endedAt)
                                                            : 'now'}
                                                        {row.opening
                                                            ? ` · ${row.opening} L`
                                                            : ''}
                                                        {row.closing
                                                            ? ` → ${row.closing} L`
                                                            : ''}
                                                    </p>
                                                </li>
                                            );
                                        })}
                                    </ol>
                                </div>
                            ))}
                        </div>
                    )}
                </Panel>

                <Panel>
                    <PanelHeader
                        title="Handover record"
                        description="The latest handovers at this station."
                    />
                    {handovers.length === 0 ? (
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                No handovers yet.
                            </p>
                        </PanelBody>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-slate-50 text-xs tracking-wide text-slate-600 uppercase">
                                    <tr>
                                        <th className="px-4 py-2.5 font-semibold">
                                            Pump
                                        </th>
                                        <th className="px-4 py-2.5 font-semibold">
                                            From → to
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-semibold">
                                            Meter
                                        </th>
                                        <th className="px-4 py-2.5 font-semibold">
                                            Status
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {handovers.map((row) => {
                                        const status = statusOf(
                                            HANDOVER_STATUS,
                                            row.status,
                                        );
                                        return (
                                            <tr key={row.id}>
                                                <td className="px-4 py-3">
                                                    <p className="font-semibold">
                                                        {row.nozzle}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {time(row.at)}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3">
                                                    {row.outgoing ?? '—'} →{' '}
                                                    {row.incoming}
                                                    {row.event && (
                                                        <p className="text-xs text-amber-700">
                                                            {row.event}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right text-xs tabular-nums">
                                                    {row.closing} L
                                                    {row.opening !==
                                                        row.closing && (
                                                        <p className="text-amber-700">
                                                            opened {row.opening}{' '}
                                                            L
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <Pill tone={status.tone}>
                                                        {status.label}
                                                    </Pill>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Panel>
            </div>

            <Dialogs dialog={dialog} attendants={attendants} onClose={close} />
        </>
    );
}

/** The forms, one dialog each, for the record they were opened from. */
function Dialogs({
    dialog,
    attendants,
    onClose,
}: {
    dialog: Dialog | null;
    attendants: { id: string; name: string }[];
    onClose: () => void;
}) {
    const open = (kind: Dialog['kind']) => dialog?.kind === kind;
    const row = dialog && 'row' in dialog ? dialog.row : null;
    const others = attendants.filter((a) => a.id !== row?.attendantId);
    const who = row ? `${row.attendant} · ${row.nozzle}` : '';

    const select = (name: string, id: string, blank?: string) => (
        <select
            id={id}
            name={name}
            required={blank === undefined}
            className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm"
        >
            {blank !== undefined && <option value="">{blank}</option>}
            {others.map((a) => (
                <option key={a.id} value={a.id}>
                    {a.name}
                </option>
            ))}
        </select>
    );

    const footer = (label: string, processing: boolean, danger = false) => (
        <div className="flex justify-end gap-2 border-t pt-4 sm:col-span-2">
            <Button type="button" variant="outline" onClick={onClose}>
                Cancel
            </Button>
            <Button
                type="submit"
                disabled={processing}
                variant={danger ? 'destructive' : 'default'}
            >
                {label}
            </Button>
        </div>
    );

    const readings = (errors: Record<string, string | undefined>) => (
        <>
            <Field
                id="closing"
                label="Meter now (litres)"
                hint="Optional. Blank: the last known reading plus the litres recorded since, flagged for checking."
                error={errors.closing}
            >
                <Input
                    id="closing"
                    name="closing"
                    inputMode="decimal"
                    placeholder="Last known"
                />
            </Field>
            <Field
                id="opening"
                label="Incoming opening (litres)"
                hint="Optional. Blank: the same as the closing reading."
                error={errors.opening}
            >
                <Input
                    id="opening"
                    name="opening"
                    inputMode="decimal"
                    placeholder="Same as closing"
                />
            </Field>
            <Field
                id="event_reason"
                label="Meter event"
                hint="Only when the two readings differ (meter replaced or corrected)."
                error={errors.event_reason}
                className="sm:col-span-2"
            >
                <Input id="event_reason" name="event_reason" />
            </Field>
        </>
    );

    return (
        <>
            <AppDialog
                open={open('handover') || open('reassign')}
                onOpenChange={(next) => !next && onClose()}
                icon={open('reassign') ? Repeat : ArrowRightLeft}
                title={
                    open('reassign')
                        ? 'Reassign the pump'
                        : 'Hand over the pump'
                }
                description={who}
                maxWidth="xl"
            >
                {row && (
                    <Form
                        action={
                            open('reassign')
                                ? '/petrol/handovers/reassign'
                                : '/petrol/handovers'
                        }
                        method="post"
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="assignment_id"
                                    value={row.id}
                                />
                                <Field
                                    id="incoming_attendant_id"
                                    label={
                                        open('reassign')
                                            ? 'Replacement'
                                            : 'Incoming attendant'
                                    }
                                    error={errors.incoming_attendant_id}
                                    className="sm:col-span-2"
                                >
                                    {select(
                                        'incoming_attendant_id',
                                        'incoming_attendant_id',
                                    )}
                                </Field>
                                {readings(errors)}
                                {errors.assignment_id && (
                                    <p className="text-sm text-destructive sm:col-span-2">
                                        {errors.assignment_id}
                                    </p>
                                )}
                                {footer(
                                    open('reassign')
                                        ? 'Reassign'
                                        : 'Request handover',
                                    processing,
                                )}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            <AppDialog
                open={open('break')}
                onOpenChange={(next) => !next && onClose()}
                icon={Coffee}
                title="Start a break"
                description={who}
                maxWidth="xl"
            >
                {row && (
                    <Form
                        action="/petrol/handovers/breaks"
                        method="post"
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="assignment_id"
                                    value={row.id}
                                />
                                <Field
                                    id="reason"
                                    label="Reason"
                                    error={errors.reason}
                                >
                                    <Input
                                        id="reason"
                                        name="reason"
                                        maxLength={32}
                                        placeholder="Lunch, prayer…"
                                        required
                                    />
                                </Field>
                                <Field
                                    id="reading"
                                    label="Meter now (litres)"
                                    hint="Optional. Blank: the last known reading plus the litres recorded since, flagged for checking."
                                    error={errors.reading}
                                >
                                    <Input
                                        id="reading"
                                        name="reading"
                                        inputMode="decimal"
                                        placeholder="Last known"
                                    />
                                </Field>
                                <Field
                                    id="replacement_id"
                                    label="Covering attendant"
                                    hint="Nobody: the gap is flagged."
                                    error={errors.replacement_id}
                                    className="sm:col-span-2"
                                >
                                    {select(
                                        'replacement_id',
                                        'replacement_id',
                                        'Nobody',
                                    )}
                                </Field>
                                {footer('Start break', processing)}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            <AppDialog
                open={open('depart')}
                onOpenChange={(next) => !next && onClose()}
                icon={LogOut}
                tone="danger"
                title="End dispensing"
                description={`${who}. They leave the pump before the shift ends; their cash stays theirs to hand in.`}
                maxWidth="md"
            >
                {row && (
                    <Form
                        action="/petrol/handovers/depart"
                        method="post"
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="assignment_id"
                                    value={row.id}
                                />
                                <Field
                                    id="depart_closing"
                                    label="Closing reading (litres)"
                                    hint="Optional. Blank: the last known reading plus the litres recorded since, flagged for checking."
                                    error={errors.closing}
                                >
                                    <Input
                                        id="depart_closing"
                                        name="closing"
                                        inputMode="decimal"
                                        placeholder="Last known"
                                    />
                                </Field>
                                {footer('End dispensing', processing, true)}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            <AppDialog
                open={open('reject')}
                onOpenChange={(next) => !next && onClose()}
                icon={X}
                tone="danger"
                title="Reject the handover"
                description={
                    dialog?.kind === 'reject'
                        ? `${dialog.handover.nozzle}: ${dialog.handover.outgoing ?? 'previous'} → ${dialog.handover.incoming}. The assignment stays as it is.`
                        : undefined
                }
                maxWidth="md"
            >
                {dialog?.kind === 'reject' && (
                    <Form
                        action={`/petrol/handovers/${dialog.handover.id}/reject`}
                        method="post"
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="notes"
                                    label="Why"
                                    error={errors.notes}
                                >
                                    <Input id="notes" name="notes" required />
                                </Field>
                                {footer('Reject', processing, true)}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            <AppDialog
                open={open('endBreak')}
                onOpenChange={(next) => !next && onClose()}
                icon={TimerReset}
                title="End the break"
                description={
                    dialog?.kind === 'endBreak'
                        ? `${dialog.brk.attendant} · ${dialog.brk.nozzle} · meter at the start ${dialog.brk.reading} L`
                        : undefined
                }
                maxWidth="md"
            >
                {dialog?.kind === 'endBreak' && (
                    <Form
                        action={`/petrol/handovers/breaks/${dialog.brk.id}/end`}
                        method="post"
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="return_reading"
                                    label="Meter on return (litres)"
                                    hint="Optional. Blank: the last known reading plus the litres recorded since, flagged for checking."
                                    error={errors.reading}
                                >
                                    <Input
                                        id="return_reading"
                                        name="reading"
                                        inputMode="decimal"
                                        placeholder="Last known"
                                    />
                                </Field>
                                {footer('End break', processing)}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>
        </>
    );
}
