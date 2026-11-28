import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import {
    Badge,
    Detail,
    Errors,
    SelectField,
    TextArea,
    TextField,
} from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { CheckoutRow, ReleaseHints } from '@/components/checkouts';
import { CheckoutStatus, ReleaseForm } from '@/components/checkouts';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import { holdTone, requestTone } from '@/lib/requests';
import { extend, finish, release, replace, trip } from '@/routes/allocations';
import { decide } from '@/routes/extensions';
import {
    allocate,
    approve,
    cancel,
    edit,
    index,
    info,
    reject,
    review,
    submit,
} from '@/routes/requests';

type Candidate = {
    id: string;
    label: string;
    location: string | null;
    free: boolean;
    why: string[];
};

type Line = {
    id: string;
    label: string;
    quantity: number;
    note: string | null;
    given: number;
    candidates: Candidate[];
};

type Allocation = {
    id: string;
    lineId: string;
    asset: string;
    status: string;
    operator: string | null;
    reason: string | null;
    hold: {
        reference: string;
        status: string;
        handover: boolean;
        endsAt: string;
        flag: string | null;
    } | null;
    trips: {
        id: string;
        day: string;
        time: string | null;
        status: string;
        driver: string;
    }[];
    checkout: CheckoutRow | null;
    hints: ReleaseHints | null;
};

type Extension = {
    id: string;
    asset: string;
    from: string;
    to: string;
    reason: string;
    status: string;
    requestedBy: string;
    note: string | null;
};

type Props = {
    request: {
        id: string;
        reference: string;
        purpose: string;
        project: string | null;
        destination: string | null;
        location: string | null;
        requirements: string | null;
        operatorNeeded: boolean;
        status: string;
        statusLabel: string;
        priority: string;
        startsAt: string;
        endsAt: string;
        requester: string;
        department: string | null;
        infoRequested: string | null;
        decisionNote: string | null;
        decidedBy: string | null;
        cancelReason: string | null;
        lines: Line[];
        allocations: Allocation[];
        extensions: Extension[];
    };
    members: Option[];
    tripSheets: Option[];
    can: {
        edit: boolean;
        submit: boolean;
        decide: boolean;
        allocate: boolean;
        cancel: boolean;
        decideExtensions: boolean;
        checkout: boolean;
    };
};

/** One asset request: details, decision, allocation, bookings, extensions. */
export default function RequestShow({
    request: r,
    members,
    tripSheets,
    can,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const active = r.allocations.filter((a) => a.status === 'active');
    const past = r.allocations.filter((a) => a.status !== 'active');

    return (
        <>
            <Head title={r.reference} />
            <PageHeader
                title={`${r.reference} · ${r.purpose}`}
                badges={
                    <Badge tone={requestTone(r.status)}>{r.statusLabel}</Badge>
                }
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" asChild>
                            <Link href={index().url}>All requests</Link>
                        </Button>
                        {can.edit && (
                            <Button variant="outline" asChild>
                                <Link href={edit(r.id).url}>Change</Link>
                            </Button>
                        )}
                        {can.submit && (
                            <ActionButton
                                url={submit(r.id).url}
                                label="Send for approval"
                            />
                        )}
                        {can.cancel && (
                            <ActionButton
                                url={cancel(r.id).url}
                                label="Cancel request"
                                reason="Why is it cancelled?"
                                variant="outline"
                            />
                        )}
                    </div>
                }
            />
            <Errors errors={errors} />

            {r.status === 'needs_info' && r.infoRequested && (
                <div className="mb-4 rounded-md border border-[#e8c66a] bg-[#fcf1cf] p-3 text-sm text-[#5c3d00]">
                    <strong>More information asked:</strong> {r.infoRequested}
                </div>
            )}

            <div className="grid gap-5 lg:grid-cols-3">
                <div className="grid gap-5 lg:col-span-2">
                    <Panel>
                        <PanelHeader title="Request" />
                        <PanelBody className="grid gap-4 sm:grid-cols-2">
                            <Detail label="Period">
                                {r.startsAt} to {r.endsAt}
                            </Detail>
                            <Detail label="Requested by">
                                {r.requester}
                                {r.department ? ` · ${r.department}` : ''}
                            </Detail>
                            <Detail label="Project or activity">
                                {r.project ?? '—'}
                            </Detail>
                            <Detail label="Destination">
                                {r.destination ?? '—'}
                            </Detail>
                            <Detail label="Pick-up location">
                                {r.location ?? '—'}
                            </Detail>
                            <Detail label="Priority">{r.priority}</Detail>
                            <Detail label="Operator needed">
                                {r.operatorNeeded ? 'Yes' : 'No'}
                            </Detail>
                            {r.requirements && (
                                <Detail label="Requirements">
                                    {r.requirements}
                                </Detail>
                            )}
                            {r.decisionNote && (
                                <Detail label="Decision">
                                    {r.decisionNote}
                                    {r.decidedBy ? ` (${r.decidedBy})` : ''}
                                </Detail>
                            )}
                            {r.cancelReason && (
                                <Detail label="Cancelled because">
                                    {r.cancelReason}
                                </Detail>
                            )}
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader title="Assets asked for" />
                        <PanelBody className="grid gap-4">
                            {r.lines.map((l) => (
                                <div
                                    key={l.id}
                                    className="rounded-md border p-3"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <div className="font-medium">
                                                {l.quantity > 1
                                                    ? `${l.quantity} × `
                                                    : ''}
                                                {l.label}
                                            </div>
                                            {l.note && (
                                                <div className="text-xs text-muted-foreground">
                                                    {l.note}
                                                </div>
                                            )}
                                        </div>
                                        <Badge
                                            tone={
                                                l.given >= l.quantity
                                                    ? 'success'
                                                    : 'neutral'
                                            }
                                        >
                                            {l.given} of {l.quantity} reserved
                                        </Badge>
                                    </div>
                                    {can.allocate && l.given < l.quantity && (
                                        <div className="mt-3">
                                            <Toggle
                                                label="Allocate"
                                                variant="outline"
                                            >
                                                {(close) => (
                                                    <AllocateForm
                                                        requestId={r.id}
                                                        line={l}
                                                        members={members}
                                                        onDone={close}
                                                    />
                                                )}
                                            </Toggle>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader title="Reserved assets" />
                        <PanelBody className="grid gap-3">
                            {active.length === 0 && (
                                <p className="text-sm text-muted-foreground">
                                    Nothing reserved yet.
                                </p>
                            )}
                            {active.map((a) => (
                                <BookingRow
                                    key={a.id}
                                    a={a}
                                    line={r.lines.find(
                                        (l) => l.id === a.lineId,
                                    )}
                                    can={can}
                                    tripSheets={tripSheets}
                                />
                            ))}
                            {past.length > 0 && (
                                <div className="border-t pt-3 text-xs text-muted-foreground">
                                    {past.map((a) => (
                                        <div key={a.id}>
                                            {a.asset} ·{' '}
                                            {a.status === 'replaced'
                                                ? 'replaced'
                                                : 'taken back'}
                                            {a.reason ? `: ${a.reason}` : ''}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </PanelBody>
                    </Panel>
                </div>

                <div className="grid content-start gap-5">
                    {can.decide && (
                        <Panel>
                            <PanelHeader title="Decision" />
                            <PanelBody className="grid gap-2">
                                {r.status === 'submitted' && (
                                    <ActionButton
                                        url={review(r.id).url}
                                        label="Start review"
                                        variant="outline"
                                    />
                                )}
                                <ActionButton
                                    url={approve(r.id).url}
                                    label="Approve"
                                    reason="A note for the requester (optional)"
                                    reasonOptional
                                />
                                <ActionButton
                                    url={info(r.id).url}
                                    label="Ask for information"
                                    reason="What do you need to know?"
                                    variant="outline"
                                />
                                <ActionButton
                                    url={reject(r.id).url}
                                    label="Reject"
                                    reason="Why is it rejected?"
                                    variant="destructive"
                                />
                            </PanelBody>
                        </Panel>
                    )}
                    <Panel>
                        <PanelHeader title="Extensions" />
                        <PanelBody className="grid gap-3 text-sm">
                            {r.extensions.length === 0 && (
                                <p className="text-muted-foreground">
                                    None asked for.
                                </p>
                            )}
                            {r.extensions.map((e) => (
                                <div
                                    key={e.id}
                                    className="rounded-md border p-3"
                                >
                                    <div className="font-medium">{e.asset}</div>
                                    <div>
                                        {e.from} → {e.to}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {e.requestedBy}: {e.reason}
                                    </div>
                                    <div className="mt-1">
                                        <Badge
                                            tone={
                                                e.status === 'approved'
                                                    ? 'success'
                                                    : e.status === 'rejected'
                                                      ? 'danger'
                                                      : 'info'
                                            }
                                        >
                                            {e.status}
                                        </Badge>
                                        {e.note && (
                                            <span className="ml-2 text-xs">
                                                {e.note}
                                            </span>
                                        )}
                                    </div>
                                    {e.status === 'pending' &&
                                        can.decideExtensions && (
                                            <div className="mt-2 flex gap-2">
                                                <ActionButton
                                                    url={decide(e.id).url}
                                                    label="Approve"
                                                    data={{ approve: 1 }}
                                                />
                                                <ActionButton
                                                    url={decide(e.id).url}
                                                    label="Refuse"
                                                    reason="Why is it refused?"
                                                    variant="outline"
                                                    data={{ approve: 0 }}
                                                />
                                            </div>
                                        )}
                                </div>
                            ))}
                        </PanelBody>
                    </Panel>
                </div>
            </div>
        </>
    );
}

function BookingRow({
    a,
    line,
    can,
    tripSheets,
}: {
    a: Allocation;
    line: Line | undefined;
    can: Props['can'];
    tripSheets: Option[];
}) {
    const hold = a.hold;
    const confirmed = hold?.status === 'confirmed';
    const hints = a.hints;

    return (
        <div className="rounded-md border p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <div className="font-medium">{a.asset}</div>
                    <div className="text-xs text-muted-foreground">
                        {hold?.reference}
                        {a.operator ? ` · operator ${a.operator}` : ''}
                        {hold ? ` · until ${hold.endsAt}` : ''}
                        {hold?.handover ? ' · check-out needed' : ''}
                    </div>
                </div>
                {hold && (
                    <Badge tone={holdTone('request', hold.status)}>
                        {hold.status}
                    </Badge>
                )}
            </div>
            {hold?.flag && (
                <div className="mt-2 rounded-md border border-[#f2b8b8] bg-[#fde6e6] p-2 text-xs text-[#8f1414]">
                    <strong>Affected:</strong> {hold.flag} The booking is kept:
                    replace the asset or change the dates.
                </div>
            )}
            {a.trips.length > 0 && (
                <div className="mt-2 text-xs text-muted-foreground">
                    Trips:{' '}
                    {a.trips
                        .map(
                            (t) =>
                                `${t.day}${t.time ? ` ${t.time}` : ''} · ${t.driver} · ${t.status}`,
                        )
                        .join('; ')}
                </div>
            )}
            {a.checkout && (
                <div className="mt-2">
                    <CheckoutStatus
                        checkout={a.checkout}
                        toggle={(label, body) => (
                            <Toggle label={label} variant="outline">
                                {body}
                            </Toggle>
                        )}
                    />
                </div>
            )}
            <div className="mt-2 flex flex-wrap gap-2">
                {confirmed &&
                    hold?.handover &&
                    hints &&
                    a.checkout?.status !== 'pending' && (
                        <Toggle label="Check out">
                            {(close) => (
                                <ReleaseForm
                                    allocationId={a.id}
                                    hints={hints}
                                    onDone={close}
                                />
                            )}
                        </Toggle>
                    )}
                {can.allocate &&
                    tripSheets.length > 0 &&
                    hold &&
                    ['confirmed', 'active'].includes(hold.status) && (
                        <Toggle label="Plan a trip" variant="outline">
                            {(close) => (
                                <TripForm
                                    id={a.id}
                                    sheets={tripSheets}
                                    onDone={close}
                                />
                            )}
                        </Toggle>
                    )}
                {hold && ['confirmed', 'active'].includes(hold.status) && (
                    <Toggle label="Ask to extend" variant="outline">
                        {(close) => <ExtendForm id={a.id} onDone={close} />}
                    </Toggle>
                )}
                {confirmed && !hold?.handover && (
                    <ActionButton
                        url={finish(a.id).url}
                        label="Mark finished"
                        variant="outline"
                        confirm="Mark this booking finished? The asset becomes free from now."
                    />
                )}
                {can.allocate && confirmed && (
                    <>
                        {line && (
                            <Toggle label="Replace" variant="outline">
                                {(close) => (
                                    <ReplaceForm
                                        id={a.id}
                                        line={line}
                                        onDone={close}
                                    />
                                )}
                            </Toggle>
                        )}
                        <ActionButton
                            url={release(a.id).url}
                            label="Take back"
                            reason="Why is it taken back?"
                            variant="outline"
                        />
                    </>
                )}
            </div>
        </div>
    );
}

function Candidates({
    line,
    chosen,
    onToggle,
}: {
    line: Line;
    chosen: string[];
    onToggle: (id: string) => void;
}) {
    if (line.candidates.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                No asset of this kind is registered.
            </p>
        );
    }

    return (
        <div className="grid max-h-80 gap-1 overflow-y-auto">
            {line.candidates.map((c) => (
                <label
                    key={c.id}
                    className={`flex items-start gap-2 rounded-md border p-2 text-sm ${c.free ? 'cursor-pointer' : 'bg-muted text-muted-foreground'}`}
                >
                    <input
                        type="checkbox"
                        disabled={!c.free}
                        checked={chosen.includes(c.id)}
                        onChange={() => onToggle(c.id)}
                        className="mt-0.5"
                    />
                    <span>
                        <span className="font-medium">{c.label}</span>
                        {c.location && (
                            <span className="text-xs"> · {c.location}</span>
                        )}
                        {!c.free && (
                            <span className="block text-xs">
                                {c.why.join(' ')}
                            </span>
                        )}
                    </span>
                </label>
            ))}
        </div>
    );
}

function AllocateForm({
    requestId,
    line,
    members,
    onDone,
}: {
    requestId: string;
    line: Line;
    members: Option[];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [chosen, setChosen] = useState<string[]>([]);
    const [operator, setOperator] = useState('');
    const [busy, setBusy] = useState(false);
    const left = line.quantity - line.given;

    return (
        <div className="grid gap-3">
            <p className="text-sm">
                Choose up to {left} for <strong>{line.label}</strong>. Assets
                that are not free for the whole period cannot be chosen.
            </p>
            <Candidates
                line={line}
                chosen={chosen}
                onToggle={(id) =>
                    setChosen((c) =>
                        c.includes(id)
                            ? c.filter((x) => x !== id)
                            : c.length < left
                              ? [...c, id]
                              : c,
                    )
                }
            />
            {errors.resource_ids && (
                <p className="text-sm text-[#c01c1c]">{errors.resource_ids}</p>
            )}
            <SelectField
                label="Operator or driver"
                value={operator}
                onChange={setOperator}
                options={members}
                empty="None"
                error={errors.operator_id}
            />
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={onDone}>
                    Back
                </Button>
                <Button
                    disabled={busy || chosen.length === 0}
                    onClick={() => {
                        setBusy(true);
                        router.post(
                            allocate({ id: requestId, line: line.id }).url,
                            { resource_ids: chosen, operator_id: operator },
                            {
                                preserveScroll: true,
                                onSuccess: onDone,
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    Reserve
                </Button>
            </div>
        </div>
    );
}

function ReplaceForm({
    id,
    line,
    onDone,
}: {
    id: string;
    line: Line;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [chosen, setChosen] = useState('');
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);

    return (
        <div className="grid gap-3">
            <Candidates
                line={line}
                chosen={chosen ? [chosen] : []}
                onToggle={(x) => setChosen(chosen === x ? '' : x)}
            />
            {errors.resource_id && (
                <p className="text-sm text-[#c01c1c]">{errors.resource_id}</p>
            )}
            <TextArea
                label="Why is it replaced?"
                value={reason}
                onChange={setReason}
                error={errors.reason}
            />
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={onDone}>
                    Back
                </Button>
                <Button
                    disabled={busy || !chosen || reason.trim() === ''}
                    onClick={() => {
                        setBusy(true);
                        router.post(
                            replace(id).url,
                            { resource_id: chosen, reason },
                            {
                                preserveScroll: true,
                                onSuccess: onDone,
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    Replace
                </Button>
            </div>
        </div>
    );
}

function ExtendForm({ id, onDone }: { id: string; onDone: () => void }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [until, setUntil] = useState('');
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);

    return (
        <div className="grid gap-3">
            <TextField
                label="New return"
                type="datetime-local"
                value={until}
                onChange={setUntil}
                error={errors.requested_ends_at}
            />
            <TextArea
                label="Why is it needed longer?"
                value={reason}
                onChange={setReason}
                error={errors.reason}
            />
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={onDone}>
                    Back
                </Button>
                <Button
                    disabled={busy || !until || reason.trim() === ''}
                    onClick={() => {
                        setBusy(true);
                        router.post(
                            extend(id).url,
                            { requested_ends_at: until, reason },
                            {
                                preserveScroll: true,
                                onSuccess: onDone,
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    Ask
                </Button>
            </div>
        </div>
    );
}

function TripForm({
    id,
    sheets,
    onDone,
}: {
    id: string;
    sheets: Option[];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [sheet, setSheet] = useState(sheets[0]?.value ?? '');
    const [day, setDay] = useState('');
    const [time, setTime] = useState('');
    const [busy, setBusy] = useState(false);

    return (
        <div className="grid gap-3">
            <p className="text-sm text-muted-foreground">
                The driver is the operator, or else the requester. Their licence
                is checked for the day.
            </p>
            <SelectField
                label="Log sheet"
                value={sheet}
                onChange={setSheet}
                options={sheets}
                error={errors.sheet_id ?? errors.resource_id}
            />
            <div className="grid grid-cols-2 gap-2">
                <TextField
                    label="Day"
                    type="date"
                    value={day}
                    onChange={setDay}
                    error={errors.planned_on}
                />
                <TextField
                    label="Time"
                    type="time"
                    value={time}
                    onChange={setTime}
                    error={errors.planned_time}
                />
            </div>
            {(errors.user_id || errors.allocation_id) && (
                <p className="text-sm text-[#c01c1c]">
                    {errors.user_id ?? errors.allocation_id}
                </p>
            )}
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={onDone}>
                    Back
                </Button>
                <Button
                    disabled={busy || !sheet || !day}
                    onClick={() => {
                        setBusy(true);
                        router.post(
                            trip(id).url,
                            {
                                sheet_id: sheet,
                                planned_on: day,
                                planned_time: time,
                            },
                            {
                                preserveScroll: true,
                                onSuccess: onDone,
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    Plan trip
                </Button>
            </div>
        </div>
    );
}
