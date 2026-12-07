import { Form, Head } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    CheckCheck,
    Clock,
    FileText,
    HandCoins,
    Printer,
    ShoppingBag,
    UserCheck,
    Wallet,
    X,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { AppDialog } from '@/components/dialogs';
import { Field } from '@/components/field';
import { RowActions, type RowAction } from '@/components/row-actions';
import type { AttendantCashRow, HandIn } from '@/lib/attendant-cash';
import { formatMoney } from '@/lib/money';
import { confirm, records, reject, remit, report } from '@/routes/cash';
import { take } from '@/routes/cash/desk';

type Props = {
    shift: { id: string; number: string } | null;
    cashier: { id: string; name: string; since: string | null } | null;
    isCashier: boolean;
    drawers: { currency: string; minor: number }[];
    attendants: AttendantCashRow[];
    waiting: HandIn[];
    counted: HandIn[];
    canCount: boolean;
    canReject: boolean;
    sessions?: Session[];
};

type Session = {
    id: string;
    cashier: string | null;
    openedAt: string;
    closedAt: string | null;
    closedHow: string | null;
    currencies: {
        currency: string;
        openingMinor: number | null;
        inMinor: number;
        outMinor: number;
        expectedMinor: number | null;
        countedMinor: number | null;
        differenceMinor: number | null;
    }[];
};

type Dialog =
    | { kind: 'record' }
    | { kind: 'take' }
    | { kind: 'count'; handIn: HandIn }
    | { kind: 'refuse'; handIn: HandIn };

type MoneyLine = { currency: string; minor: number };

const SELECT =
    'h-9 w-full rounded-md border border-input bg-white px-3 text-sm';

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
        .map((part) => part[0]?.toUpperCase())
        .join('');

/** Add amounts per currency; never across currencies. */
function byCurrency(lines: MoneyLine[]): MoneyLine[] {
    const totals = new Map<string, number>();
    for (const line of lines) {
        totals.set(
            line.currency,
            (totals.get(line.currency) ?? 0) + line.minor,
        );
    }
    return [...totals.entries()].map(([currency, minor]) => ({
        currency,
        minor,
    }));
}

const money = (lines: MoneyLine[]) =>
    lines.length === 0
        ? '0'
        : lines
              .map((line) => formatMoney(line.minor, line.currency))
              .join(' · ');

const TONES = {
    blue: { bar: 'bg-blue-600', icon: 'bg-blue-100 text-blue-800' },
    amber: { bar: 'bg-amber-500', icon: 'bg-amber-100 text-amber-800' },
    emerald: { bar: 'bg-emerald-600', icon: 'bg-emerald-100 text-emerald-800' },
    red: { bar: 'bg-red-600', icon: 'bg-red-100 text-red-700' },
    slate: { bar: 'bg-slate-400', icon: 'bg-slate-100 text-slate-700' },
} as const;
type Tone = keyof typeof TONES;

function Pill({
    tone,
    children,
}: {
    tone: 'warning' | 'danger' | 'neutral' | 'success' | 'info';
    children: ReactNode;
}) {
    const tones = {
        success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        info: 'bg-blue-50 text-blue-700 ring-blue-200',
        warning: 'bg-amber-50 text-amber-800 ring-amber-200',
        danger: 'bg-red-50 text-red-700 ring-red-200',
        neutral: 'bg-slate-100 text-slate-600 ring-slate-200',
    };
    return (
        <span
            className={cn(
                'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
                tones[tone],
            )}
        >
            {children}
        </span>
    );
}

function Stat({
    icon: Icon,
    label,
    value,
    note,
    tone,
}: {
    icon: LucideIcon;
    label: string;
    value: ReactNode;
    note?: ReactNode;
    tone: Tone;
}) {
    return (
        <div className="flex min-w-0 flex-col overflow-hidden rounded-xl border bg-card shadow-sm">
            <div aria-hidden className={cn('h-1', TONES[tone].bar)} />
            <div className="flex items-start gap-3 p-4">
                <span
                    className={cn(
                        'flex size-10 shrink-0 items-center justify-center rounded-lg',
                        TONES[tone].icon,
                    )}
                >
                    <Icon className="size-5" aria-hidden />
                </span>
                <div className="min-w-0">
                    <p className="text-xs font-semibold tracking-wide text-slate-500 uppercase">
                        {label}
                    </p>
                    <div className="mt-1 text-xl font-semibold text-slate-900 tabular-nums">
                        {value}
                    </div>
                    {note && (
                        <p className="mt-1 text-xs text-muted-foreground">
                            {note}
                        </p>
                    )}
                </div>
            </div>
        </div>
    );
}

function Section({
    title,
    count,
    aside,
    children,
    className,
}: {
    title: string;
    count?: number;
    aside?: ReactNode;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section
            className={cn(
                'flex min-w-0 flex-col rounded-xl border bg-card shadow-sm',
                className,
            )}
        >
            <header className="flex flex-wrap items-center gap-2 border-b px-4 py-3">
                <h2 className="font-semibold text-slate-900">{title}</h2>
                {count !== undefined && (
                    <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">
                        {count}
                    </span>
                )}
                {aside && <div className="ml-auto">{aside}</div>}
            </header>
            {children}
        </section>
    );
}

function Avatar({ name, tone = 'slate' }: { name: string; tone?: Tone }) {
    return (
        <span
            className={cn(
                'flex size-10 shrink-0 items-center justify-center rounded-full text-sm font-semibold',
                TONES[tone].icon,
            )}
        >
            {initials(name) || '?'}
        </span>
    );
}

function Empty({
    icon: Icon,
    children,
}: {
    icon: LucideIcon;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col items-center gap-2 px-4 py-10 text-center text-sm text-muted-foreground">
            <span className="flex size-10 items-center justify-center rounded-full bg-slate-100 text-slate-500">
                <Icon className="size-5" aria-hidden />
            </span>
            {children}
        </div>
    );
}

export default function CashDesk({
    shift,
    cashier,
    isCashier,
    drawers,
    attendants,
    waiting,
    counted,
    canCount,
    canReject,
    sessions = [],
}: Props) {
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const [tab, setTab] = useState<'counted' | 'cashiers'>('counted');
    const close = () => setDialog(null);

    const links: RowAction[] = [
        { label: 'Cashier report', icon: FileText, href: report.url() },
        { label: 'Hand-in records', icon: Printer, href: records.url() },
    ];

    if (shift === null) {
        return (
            <>
                <Head title="Cash desk" />
                <PageHeader
                    title="Cash desk"
                    description="No shift is open. Open a shift first; past hand-ins are in the hand-in records."
                    actions={
                        <RowActions
                            actions={links}
                            inline={2}
                            label="Cash desk"
                        />
                    }
                />
                <div className="rounded-xl border bg-card shadow-sm">
                    <Empty icon={Clock}>No shift is open.</Empty>
                </div>
            </>
        );
    }

    const actions: RowAction[] = [
        ...(isCashier && canCount && attendants.length > 0
            ? [
                  {
                      label: 'Record a hand-in',
                      icon: HandCoins,
                      onSelect: () => setDialog({ kind: 'record' }),
                  },
              ]
            : []),
        ...(!isCashier && canCount
            ? [
                  {
                      label: 'Take the desk',
                      icon: UserCheck,
                      onSelect: () => setDialog({ kind: 'take' }),
                  },
              ]
            : []),
        ...links,
    ];

    const waitingTotals = byCurrency(
        waiting.map((row) => ({
            currency: row.currency,
            minor: row.declaredMinor,
        })),
    );
    const bagLines = attendants.flatMap((row) => row.currencies);
    const inBags = byCurrency(
        bagLines.map((line) => ({
            currency: line.currency,
            minor: Math.max(0, line.heldMinor),
        })),
    );
    const full = attendants.filter((row) => row.overLimit).length;
    const handIn = dialog && 'handIn' in dialog ? dialog.handIn : null;

    return (
        <>
            <Head title="Cash desk" />
            <PageHeader
                title="Cash desk"
                description={`Shift ${shift.number}. Attendants hand in their cash here when the bag is full and at the end of the shift. What you count is what enters the drawer.`}
                actions={
                    <RowActions
                        actions={actions}
                        inline={2}
                        label="Cash desk"
                    />
                }
            />

            <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div className="flex min-w-0 items-center gap-3 rounded-xl bg-[#012769] p-4 text-white shadow-sm">
                    <span className="flex size-12 shrink-0 items-center justify-center rounded-full bg-white text-base font-semibold text-[#012769]">
                        {cashier ? initials(cashier.name) : '–'}
                    </span>
                    <div className="min-w-0">
                        <p className="text-xs font-semibold tracking-wide text-blue-200 uppercase">
                            Cashier on duty
                        </p>
                        <p className="truncate text-lg font-semibold">
                            {cashier?.name ?? 'Nobody'}
                            {isCashier && (
                                <span className="ml-2 rounded-full bg-white px-2 py-0.5 align-middle text-xs font-medium text-[#012769]">
                                    you
                                </span>
                            )}
                        </p>
                        <p className="text-xs text-blue-100">
                            {cashier?.since
                                ? `Since ${time(cashier.since)} · `
                                : ''}
                            Shift {shift.number}
                        </p>
                    </div>
                </div>
                <Stat
                    icon={Wallet}
                    label="In the drawer"
                    tone="blue"
                    value={
                        <span className="flex flex-col">
                            {drawers.map((row) => (
                                <span key={row.currency}>
                                    {formatMoney(row.minor, row.currency)}
                                </span>
                            ))}
                        </span>
                    }
                />
                <Stat
                    icon={Clock}
                    label="Waiting to count"
                    tone={waiting.length > 0 ? 'amber' : 'emerald'}
                    value={waiting.length}
                    note={
                        waiting.length > 0
                            ? `${money(waitingTotals)} declared`
                            : 'Nothing waiting'
                    }
                />
                <Stat
                    icon={ShoppingBag}
                    label="Still in bags"
                    tone={full > 0 ? 'red' : 'slate'}
                    value={money(inBags)}
                    note={
                        full > 0
                            ? `${full} bag${full === 1 ? '' : 's'} full: call them in`
                            : `${attendants.length} attendant${attendants.length === 1 ? '' : 's'} on the shift`
                    }
                />
            </div>

            <div className="mb-4 grid gap-4 lg:grid-cols-3">
                <Section
                    title="Waiting to be counted"
                    count={waiting.length}
                    className="lg:col-span-2"
                >
                    {waiting.length === 0 ? (
                        <Empty icon={CheckCheck}>
                            Nothing waiting. Hand-ins appear here as attendants
                            send them.
                        </Empty>
                    ) : (
                        <ul className="divide-y">
                            {waiting.map((row) => (
                                <li
                                    key={row.id}
                                    className="flex flex-wrap items-center gap-3 px-4 py-3"
                                >
                                    <Avatar name={row.attendant} tone="amber" />
                                    <div className="min-w-0 flex-1">
                                        <p className="font-medium text-slate-900">
                                            {row.attendant}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {time(row.at)} · to{' '}
                                            {row.cashier ?? 'the cashier'}
                                            {row.note ? ` · ${row.note}` : ''}
                                        </p>
                                    </div>
                                    <div className="text-right">
                                        <p className="text-xs text-muted-foreground">
                                            Says
                                        </p>
                                        <p className="text-lg font-semibold tabular-nums">
                                            {formatMoney(
                                                row.declaredMinor,
                                                row.currency,
                                            )}
                                        </p>
                                    </div>
                                    <div className="flex gap-1.5">
                                        {canCount && (
                                            <Button
                                                size="sm"
                                                onClick={() =>
                                                    setDialog({
                                                        kind: 'count',
                                                        handIn: row,
                                                    })
                                                }
                                            >
                                                <CheckCheck
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                                Count
                                            </Button>
                                        )}
                                        {canReject && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                className="border-red-200 text-red-700 hover:bg-red-50"
                                                onClick={() =>
                                                    setDialog({
                                                        kind: 'refuse',
                                                        handIn: row,
                                                    })
                                                }
                                            >
                                                <X
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                                Refuse
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    <p className="mt-auto border-t px-4 py-3 text-xs text-muted-foreground">
                        Only the cashier the attendant handed to can count it. A
                        count below what was said is kept as a difference to
                        explain, not as a finding against the attendant.
                    </p>
                </Section>

                <Section title="Attendants' bags" count={attendants.length}>
                    {attendants.length === 0 ? (
                        <Empty icon={ShoppingBag}>
                            No attendant is on this shift yet.
                        </Empty>
                    ) : (
                        <ul className="divide-y">
                            {attendants.map((row) => (
                                <li key={row.attendantId} className="px-4 py-3">
                                    <div className="flex items-center gap-2">
                                        <p className="min-w-0 flex-1 truncate font-medium text-slate-900">
                                            {row.name}
                                        </p>
                                        {!row.onPump && (
                                            <Pill tone="neutral">off pump</Pill>
                                        )}
                                        {row.overLimit && (
                                            <Pill tone="danger">bag full</Pill>
                                        )}
                                    </div>
                                    {row.currencies.length === 0 ? (
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            No cash sales yet.
                                        </p>
                                    ) : (
                                        row.currencies.map((line) => {
                                            const held = Math.max(
                                                0,
                                                line.heldMinor,
                                            );
                                            const share =
                                                line.limitMinor > 0
                                                    ? Math.min(
                                                          100,
                                                          (held /
                                                              line.limitMinor) *
                                                              100,
                                                      )
                                                    : null;
                                            return (
                                                <div
                                                    key={line.currency}
                                                    className="mt-2"
                                                >
                                                    <div className="flex items-baseline justify-between gap-2">
                                                        <span className="text-xs text-muted-foreground">
                                                            In bag
                                                        </span>
                                                        <span className="font-semibold tabular-nums">
                                                            {formatMoney(
                                                                line.heldMinor,
                                                                line.currency,
                                                            )}
                                                        </span>
                                                    </div>
                                                    {share !== null && (
                                                        <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-100">
                                                            <div
                                                                className={cn(
                                                                    'h-full rounded-full',
                                                                    line.overLimit
                                                                        ? 'bg-red-600'
                                                                        : share >=
                                                                            75
                                                                          ? 'bg-amber-500'
                                                                          : 'bg-emerald-600',
                                                                )}
                                                                style={{
                                                                    width: `${share}%`,
                                                                }}
                                                            />
                                                        </div>
                                                    )}
                                                    <p className="mt-1 text-xs text-muted-foreground">
                                                        Sold{' '}
                                                        {formatMoney(
                                                            line.cashSoldMinor,
                                                            line.currency,
                                                        )}{' '}
                                                        · handed in{' '}
                                                        {formatMoney(
                                                            line.handedInMinor,
                                                            line.currency,
                                                        )}
                                                        {line.pendingMinor >
                                                            0 &&
                                                            ` · ${formatMoney(line.pendingMinor, line.currency)} waiting`}
                                                        {line.shortMinor >
                                                            0 && (
                                                            <span className="text-red-700">
                                                                {' '}
                                                                · short{' '}
                                                                {formatMoney(
                                                                    line.shortMinor,
                                                                    line.currency,
                                                                )}
                                                            </span>
                                                        )}
                                                    </p>
                                                </div>
                                            );
                                        })
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            </div>

            <Section
                title="This shift"
                aside={
                    <div className="inline-flex rounded-lg border bg-slate-50 p-0.5 text-sm">
                        {(
                            [
                                ['counted', `Counted (${counted.length})`],
                                ['cashiers', `Cashiers (${sessions.length})`],
                            ] as const
                        ).map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setTab(key)}
                                className={cn(
                                    'rounded-md px-3 py-1',
                                    tab === key
                                        ? 'bg-white font-medium text-slate-900 shadow-sm'
                                        : 'text-slate-600',
                                )}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                }
            >
                {tab === 'counted' ? (
                    counted.length === 0 ? (
                        <Empty icon={HandCoins}>
                            Nothing counted on this shift yet.
                        </Empty>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="bg-slate-50 text-left text-xs text-slate-500 uppercase">
                                    <tr>
                                        <th className="px-4 py-2">Time</th>
                                        <th className="px-4 py-2">Attendant</th>
                                        <th className="px-4 py-2 text-right">
                                            Said
                                        </th>
                                        <th className="px-4 py-2 text-right">
                                            Counted
                                        </th>
                                        <th className="px-4 py-2">Status</th>
                                        <th className="px-4 py-2">Cashier</th>
                                        <th className="px-4 py-2" />
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {counted.map((row) => (
                                        <tr key={row.id}>
                                            <td className="px-4 py-2 tabular-nums">
                                                {time(row.countedAt ?? row.at)}
                                            </td>
                                            <td className="px-4 py-2">
                                                {row.attendant}
                                                {row.recordedByCashier && (
                                                    <span className="ml-2">
                                                        <Pill
                                                            tone={
                                                                row.acknowledged
                                                                    ? 'success'
                                                                    : 'info'
                                                            }
                                                        >
                                                            {row.acknowledged
                                                                ? 'attendant confirmed'
                                                                : 'recorded by cashier'}
                                                        </Pill>
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2 text-right tabular-nums">
                                                {formatMoney(
                                                    row.declaredMinor,
                                                    row.currency,
                                                )}
                                            </td>
                                            <td className="px-4 py-2 text-right font-medium tabular-nums">
                                                {row.countedMinor === null
                                                    ? '–'
                                                    : formatMoney(
                                                          row.countedMinor,
                                                          row.currency,
                                                      )}
                                            </td>
                                            <td className="px-4 py-2">
                                                <Pill
                                                    tone={
                                                        row.status ===
                                                        'confirmed'
                                                            ? 'success'
                                                            : row.status ===
                                                                'disputed'
                                                              ? 'danger'
                                                              : 'neutral'
                                                    }
                                                >
                                                    {row.status === 'confirmed'
                                                        ? 'Counted'
                                                        : row.status ===
                                                            'disputed'
                                                          ? 'Counted short'
                                                          : row.status}
                                                </Pill>
                                            </td>
                                            <td className="px-4 py-2 text-muted-foreground">
                                                {row.cashier ?? ''}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                <a
                                                    className="inline-flex items-center gap-1 text-blue-700 hover:underline"
                                                    href={`/petrol/cash/transfers/${row.id}/slip`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                >
                                                    <Printer
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                    Slip
                                                </a>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )
                ) : sessions.length === 0 ? (
                    <Empty icon={UserCheck}>No cashier sessions yet.</Empty>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-slate-50 text-left text-xs text-slate-500 uppercase">
                                <tr>
                                    <th className="px-4 py-2">Cashier</th>
                                    <th className="px-4 py-2">Time</th>
                                    <th className="px-4 py-2">Currency</th>
                                    <th className="px-4 py-2 text-right">
                                        Opened with
                                    </th>
                                    <th className="px-4 py-2 text-right">In</th>
                                    <th className="px-4 py-2 text-right">
                                        Out
                                    </th>
                                    <th className="px-4 py-2 text-right">
                                        Should hold
                                    </th>
                                    <th className="px-4 py-2 text-right">
                                        Counted
                                    </th>
                                    <th className="px-4 py-2 text-right">
                                        Difference
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {sessions.flatMap((session) =>
                                    session.currencies.map((row, i) => (
                                        <tr
                                            key={session.id + row.currency}
                                            className={cn(
                                                i === 0 && 'border-t',
                                            )}
                                        >
                                            <td className="px-4 py-2 font-medium">
                                                {i === 0 ? session.cashier : ''}
                                            </td>
                                            <td className="px-4 py-2 tabular-nums">
                                                {i === 0 &&
                                                    `${time(session.openedAt)}–${session.closedAt ? time(session.closedAt) : 'now'}`}
                                            </td>
                                            <td className="px-4 py-2">
                                                {row.currency}
                                            </td>
                                            {[
                                                row.openingMinor,
                                                row.inMinor,
                                                row.outMinor,
                                                row.expectedMinor,
                                                row.countedMinor,
                                            ].map((value, j) => (
                                                <td
                                                    key={j}
                                                    className="px-4 py-2 text-right tabular-nums"
                                                >
                                                    {value === null
                                                        ? '–'
                                                        : formatMoney(
                                                              value,
                                                              row.currency,
                                                          )}
                                                </td>
                                            ))}
                                            <td
                                                className={cn(
                                                    'px-4 py-2 text-right tabular-nums',
                                                    row.differenceMinor !==
                                                        null &&
                                                        row.differenceMinor <
                                                            0 &&
                                                        'font-semibold text-red-700',
                                                )}
                                            >
                                                {row.differenceMinor === null
                                                    ? '–'
                                                    : formatMoney(
                                                          row.differenceMinor,
                                                          row.currency,
                                                      )}
                                            </td>
                                        </tr>
                                    )),
                                )}
                            </tbody>
                        </table>
                    </div>
                )}
            </Section>

            {/* Count a hand-in. */}
            <AppDialog
                open={dialog?.kind === 'count'}
                onOpenChange={(open) => !open && close()}
                icon={CheckCheck}
                title={handIn ? `Count ${handIn.attendant}'s cash` : 'Count'}
                description={
                    handIn
                        ? `They say ${formatMoney(handIn.declaredMinor, handIn.currency)}. Count it in front of them and enter what you find.`
                        : undefined
                }
                maxWidth="md"
            >
                {dialog?.kind === 'count' && handIn && (
                    <Form
                        {...confirm.form(handIn.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={close}
                        className="grid gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="count_amount"
                                    label={`Counted (${handIn.currency})`}
                                    error={errors.counted ?? errors.transfer}
                                    hint="Less than they said is kept as a difference to explain."
                                >
                                    <Input
                                        id="count_amount"
                                        name="counted"
                                        inputMode="decimal"
                                        required
                                        autoFocus
                                    />
                                </Field>
                                <DialogButtons
                                    onCancel={close}
                                    processing={processing}
                                    submit="Counted into drawer"
                                />
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            {/* Refuse a hand-in. */}
            <AppDialog
                open={dialog?.kind === 'refuse'}
                onOpenChange={(open) => !open && close()}
                icon={X}
                tone="danger"
                title={
                    handIn ? `Refuse ${handIn.attendant}'s hand-in` : 'Refuse'
                }
                description="The cash stays with the attendant."
                maxWidth="md"
            >
                {dialog?.kind === 'refuse' && handIn && (
                    <Form
                        {...reject.form(handIn.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={close}
                        className="grid gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="refuse_notes"
                                    label="Why it is refused"
                                    error={errors.notes ?? errors.transfer}
                                >
                                    <Input
                                        id="refuse_notes"
                                        name="notes"
                                        required
                                        autoFocus
                                    />
                                </Field>
                                <DialogButtons
                                    onCancel={close}
                                    processing={processing}
                                    submit="Refuse hand-in"
                                    danger
                                />
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            {/* Take the desk: a count of every currency. */}
            <AppDialog
                open={dialog?.kind === 'take'}
                onOpenChange={(open) => !open && close()}
                icon={UserCheck}
                title="Take the desk"
                description={`Count the drawer with ${cashier?.name ?? 'the cashier'}. You start from what you count; a difference is theirs to explain.`}
                maxWidth="md"
            >
                {dialog?.kind === 'take' && (
                    <Form
                        {...take.form()}
                        options={{ preserveScroll: true }}
                        onSuccess={close}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                {drawers.map((row, i) => (
                                    <Field
                                        key={row.currency}
                                        id={`take_${row.currency}`}
                                        label={`Counted ${row.currency}`}
                                        error={errors[`counts.${i}.amount`]}
                                    >
                                        <input
                                            type="hidden"
                                            name={`counts[${i}][currency]`}
                                            value={row.currency}
                                        />
                                        <Input
                                            id={`take_${row.currency}`}
                                            name={`counts[${i}][amount]`}
                                            inputMode="decimal"
                                            required
                                            autoFocus={i === 0}
                                        />
                                    </Field>
                                ))}
                                {errors.counts && (
                                    <p className="text-sm text-red-700 sm:col-span-2">
                                        {errors.counts}
                                    </p>
                                )}
                                <div className="sm:col-span-2">
                                    <DialogButtons
                                        onCancel={close}
                                        processing={processing}
                                        submit="I am the cashier now"
                                    />
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            {/* Record a hand-in for an attendant without a phone. */}
            <AppDialog
                open={dialog?.kind === 'record'}
                onOpenChange={(open) => !open && close()}
                icon={HandCoins}
                title="Record a hand-in"
                description="For an attendant without a phone: count the cash in front of them, record it here, then print the slip for them to sign."
                maxWidth="lg"
            >
                {dialog?.kind === 'record' && (
                    <Form
                        {...remit.form()}
                        options={{ preserveScroll: true }}
                        onSuccess={close}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="handin_attendant"
                                    label="Attendant"
                                    error={
                                        errors.attendant_id ?? errors.attendant
                                    }
                                    className="sm:col-span-2"
                                >
                                    <select
                                        id="handin_attendant"
                                        name="attendant_id"
                                        required
                                        className={SELECT}
                                    >
                                        {attendants.map((row) => (
                                            <option
                                                key={row.attendantId}
                                                value={row.attendantId}
                                            >
                                                {row.name}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <Field
                                    id="handin_amount"
                                    label="Counted"
                                    error={errors.amount}
                                >
                                    <Input
                                        id="handin_amount"
                                        name="amount"
                                        inputMode="decimal"
                                        required
                                        autoFocus
                                    />
                                </Field>
                                <Field
                                    id="handin_currency"
                                    label="Currency"
                                    error={errors.currency}
                                >
                                    <select
                                        id="handin_currency"
                                        name="currency"
                                        className={SELECT}
                                    >
                                        {drawers.map((row) => (
                                            <option
                                                key={row.currency}
                                                value={row.currency}
                                            >
                                                {row.currency}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <label className="flex items-start gap-2 text-sm sm:col-span-2">
                                    <input
                                        type="checkbox"
                                        name="settles"
                                        value="1"
                                        className="mt-1"
                                    />
                                    Foreign cash paying for fuel priced in the
                                    books currency: count it toward that, at the
                                    station rate
                                </label>
                                {errors.settles && (
                                    <p className="text-sm text-red-700 sm:col-span-2">
                                        {errors.settles}
                                    </p>
                                )}
                                <div className="sm:col-span-2">
                                    <DialogButtons
                                        onCancel={close}
                                        processing={processing}
                                        submit="Count into drawer"
                                    />
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>
        </>
    );
}

function DialogButtons({
    onCancel,
    processing,
    submit,
    danger = false,
}: {
    onCancel: () => void;
    processing: boolean;
    submit: string;
    danger?: boolean;
}) {
    return (
        <div className="flex justify-end gap-2 border-t pt-4">
            <Button type="button" variant="outline" onClick={onCancel}>
                Cancel
            </Button>
            <Button
                type="submit"
                disabled={processing}
                variant={danger ? 'destructive' : 'default'}
            >
                {submit}
            </Button>
        </div>
    );
}
