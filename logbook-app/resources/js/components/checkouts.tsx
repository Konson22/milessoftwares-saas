import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { checkout as releaseRoute } from '@/routes/allocations';
import { confirm, decline, receive } from '@/routes/checkouts';
import { create as entryCreate, show as entryShow } from '@/routes/entries';
import { show as rentalShow } from '@/routes/rentals';

/** A check-out as the server presents it (ADR-0036 phase 3). */
export type CheckoutRow = {
    id: string;
    reference: string;
    status: string;
    statusLabel: string;
    asset: string;
    resourceId: string;
    requestId: string | null;
    holder: string;
    releasedBy: string;
    releasedAt: string;
    dueAt: string;
    returnedAt: string | null;
    overdue: boolean;
    measure: string | null;
    openingReading: string | null;
    closingReading: string | null;
    openingCondition: string;
    returnCondition: string | null;
    accessoriesOut: { name: string; present: boolean }[];
    accessoriesBack: { name: string; present: boolean }[];
    outcome: string | null;
    outcomeLabel: string | null;
    declineReason: string | null;
    returnNote: string | null;
    issueId: string | null;
    rentalId: string | null;
    entries: { count: number; latest: { id: string; at: string }[] };
    can: {
        confirm: boolean;
        decline: boolean;
        receive: boolean;
        record?: boolean;
    };
};

export type ReleaseHints = {
    accessories: string[];
    measure: string | null;
    lastReading: number | null;
    condition: string | null;
    needsCheckoutSheet: boolean;
    needsReturnSheet: boolean;
};

const CONDITIONS = [
    { value: 'new', label: 'New' },
    { value: 'good', label: 'Good' },
    { value: 'fair', label: 'Fair' },
    { value: 'poor', label: 'Poor' },
    { value: 'damaged', label: 'Damaged' },
    { value: 'unusable', label: 'Unserviceable' },
];

const OUTCOMES = [
    { value: 'good', label: 'Returned in good order' },
    { value: 'needs_cleaning', label: 'Needs cleaning' },
    { value: 'needs_attention', label: 'Needs attention' },
    { value: 'damaged', label: 'Damaged' },
    { value: 'incomplete', label: 'Accessories missing' },
    { value: 'lost', label: 'Lost' },
];

const MEASURES = [
    { value: 'odometer', label: 'Odometer (km)' },
    { value: 'hour_meter', label: 'Hour meter (h)' },
];

export function checkoutTone(c: CheckoutRow) {
    if (c.overdue || c.status === 'lost') {
        return 'danger' as const;
    }
    if (c.status === 'pending') {
        return 'warning' as const;
    }

    return c.status === 'out' ? ('info' as const) : ('neutral' as const);
}

/** A one-off key so a retried submission is not recorded twice. */
function newKey() {
    return `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function Accessories({
    names,
    value,
    onChange,
    error,
}: {
    names: string[];
    value: Record<string, boolean | undefined>;
    onChange: (v: Record<string, boolean | undefined>) => void;
    error?: string;
}) {
    if (names.length === 0) {
        return null;
    }

    return (
        <fieldset className="grid gap-1 text-sm">
            <legend className="mb-1 font-medium">Accessories</legend>
            {names.map((n) => (
                <div
                    key={n}
                    className="flex items-center justify-between gap-2"
                >
                    <span>{n}</span>
                    <span className="flex gap-3">
                        {[
                            ['Present', true],
                            ['Missing', false],
                        ].map(([label, present]) => (
                            <label
                                key={String(label)}
                                className="flex items-center gap-1"
                            >
                                <input
                                    type="radio"
                                    name={`acc-${n}`}
                                    checked={value[n] === present}
                                    onChange={() =>
                                        onChange({
                                            ...value,
                                            [n]: present as boolean,
                                        })
                                    }
                                />
                                {label}
                            </label>
                        ))}
                    </span>
                </div>
            ))}
            {error && <p className="text-[#c01c1c]">{error}</p>}
        </fieldset>
    );
}

/** Release a booked asset: condition, reading, accessories, inspection. */
export function ReleaseForm({
    allocationId,
    hints,
    onDone,
}: {
    allocationId: string;
    hints: ReleaseHints;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [key] = useState(newKey);
    const [busy, setBusy] = useState(false);
    const [condition, setCondition] = useState(hints.condition ?? 'good');
    const [measure, setMeasure] = useState(hints.measure ?? '');
    const [reading, setReading] = useState('');
    const [entry, setEntry] = useState('');
    const [note, setNote] = useState('');
    const [acc, setAcc] = useState<Record<string, boolean | undefined>>({});

    return (
        <div className="grid gap-3">
            {errors.checkout && (
                <p className="text-sm text-[#c01c1c]">{errors.checkout}</p>
            )}
            <SelectField
                label="Condition now"
                value={condition}
                onChange={setCondition}
                options={CONDITIONS}
                error={errors.condition}
            />
            <div className="grid grid-cols-2 gap-2">
                <SelectField
                    label="Meter"
                    value={measure}
                    onChange={setMeasure}
                    options={MEASURES}
                    empty="No meter"
                    error={errors.reading_measure}
                />
                <TextField
                    label="Reading"
                    type="number"
                    value={reading}
                    onChange={setReading}
                    error={errors.opening_reading}
                    hint={
                        hints.lastReading !== null
                            ? `Last recorded: ${hints.lastReading}`
                            : undefined
                    }
                />
            </div>
            <Accessories
                names={hints.accessories}
                value={acc}
                onChange={setAcc}
                error={errors.accessories}
            />
            {hints.needsCheckoutSheet && (
                <TextField
                    label="Check-out inspection entry (ID)"
                    value={entry}
                    onChange={setEntry}
                    error={errors.entry_id}
                    hint="Submit the inspection sheet first, then paste its entry ID."
                />
            )}
            <TextArea label="Note" value={note} onChange={setNote} />
            {errors.holder_id && (
                <p className="text-sm text-[#c01c1c]">{errors.holder_id}</p>
            )}
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={onDone}>
                    Back
                </Button>
                <Button
                    disabled={busy}
                    onClick={() => {
                        setBusy(true);
                        router.post(
                            releaseRoute(allocationId).url,
                            {
                                key,
                                condition,
                                reading_measure: measure,
                                opening_reading: reading,
                                entry_id: entry,
                                note,
                                accessories: Object.entries(acc).map(
                                    ([name, present]) => ({ name, present }),
                                ),
                            },
                            {
                                preserveScroll: true,
                                onSuccess: onDone,
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    Check out
                </Button>
            </div>
        </div>
    );
}

/** Receive an asset back: outcome, condition, reading, accessories. */
export function ReceiveForm({
    checkout,
    needsReturnSheet,
    onDone,
}: {
    checkout: CheckoutRow;
    needsReturnSheet?: boolean;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [key] = useState(newKey);
    const [busy, setBusy] = useState(false);
    const [outcome, setOutcome] = useState('good');
    const [condition, setCondition] = useState(checkout.openingCondition);
    const [reading, setReading] = useState('');
    const [entry, setEntry] = useState('');
    const [note, setNote] = useState('');
    const [acc, setAcc] = useState<Record<string, boolean | undefined>>({});
    const lost = outcome === 'lost';
    const expected = checkout.accessoriesOut
        .filter((a) => a.present)
        .map((a) => a.name);

    return (
        <div className="grid gap-3">
            {errors.checkout && (
                <p className="text-sm text-[#c01c1c]">{errors.checkout}</p>
            )}
            <SelectField
                label="How it came back"
                value={outcome}
                onChange={setOutcome}
                options={OUTCOMES}
                error={errors.outcome}
            />
            {!lost && (
                <>
                    <SelectField
                        label="Condition"
                        value={condition}
                        onChange={setCondition}
                        options={CONDITIONS}
                        error={errors.condition}
                    />
                    {checkout.measure && (
                        <TextField
                            label={`Closing ${checkout.measure === 'hour_meter' ? 'hour meter' : 'odometer'}`}
                            type="number"
                            value={reading}
                            onChange={setReading}
                            error={errors.closing_reading}
                            hint={`Out at ${checkout.openingReading}`}
                        />
                    )}
                    <Accessories
                        names={expected}
                        value={acc}
                        onChange={setAcc}
                        error={errors.accessories}
                    />
                    {needsReturnSheet && (
                        <TextField
                            label="Return inspection entry (ID)"
                            value={entry}
                            onChange={setEntry}
                            error={errors.entry_id}
                        />
                    )}
                </>
            )}
            <TextArea
                label={
                    ['damaged', 'lost', 'needs_attention'].includes(outcome)
                        ? 'What is wrong?'
                        : 'Note'
                }
                value={note}
                onChange={setNote}
                error={errors.note}
            />
            {['damaged', 'lost', 'needs_attention', 'incomplete'].includes(
                outcome,
            ) && (
                <p className="text-xs text-muted-foreground">
                    An issue is raised on the asset.
                    {lost ? ' It stays out of service until cleared.' : ''}
                </p>
            )}
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={onDone}>
                    Back
                </Button>
                <Button
                    disabled={busy}
                    variant={lost ? 'destructive' : 'default'}
                    onClick={() => {
                        setBusy(true);
                        router.post(
                            receive(checkout.id).url,
                            {
                                key,
                                outcome,
                                condition,
                                closing_reading: reading,
                                entry_id: entry,
                                note,
                                accessories: Object.entries(acc).map(
                                    ([name, present]) => ({ name, present }),
                                ),
                            },
                            {
                                preserveScroll: true,
                                onSuccess: onDone,
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    {lost ? 'Record lost' : 'Check in'}
                </Button>
            </div>
        </div>
    );
}

/** Status line and the receiver's / keeper's actions for one check-out. */
export function CheckoutStatus({
    checkout: c,
    toggle,
}: {
    checkout: CheckoutRow;
    toggle: (
        label: string,
        body: (close: () => void) => React.ReactNode,
    ) => React.ReactNode;
}) {
    return (
        <div className="grid gap-2 rounded-md bg-muted p-2 text-xs">
            <div className="flex flex-wrap items-center gap-2">
                <Badge tone={checkoutTone(c)}>
                    {c.overdue ? 'Overdue' : c.statusLabel}
                </Badge>
                <span>
                    {c.reference} · to {c.holder} · released {c.releasedAt} by{' '}
                    {c.releasedBy} · due {c.dueAt}
                    {c.openingReading ? ` · out at ${c.openingReading}` : ''}
                    {c.returnedAt ? ` · back ${c.returnedAt}` : ''}
                    {c.closingReading ? ` at ${c.closingReading}` : ''}
                    {c.outcomeLabel ? ` · ${c.outcomeLabel}` : ''}
                </span>
            </div>
            {c.declineReason && <div>Declined: {c.declineReason}</div>}
            {c.rentalId && (
                <div>
                    Hired out:{' '}
                    <Link
                        href={rentalShow(c.rentalId).url}
                        className="text-primary hover:underline"
                    >
                        handover and return on the rental
                    </Link>
                </div>
            )}
            {c.entries.count > 0 && (
                <div>
                    {c.entries.count} entr{c.entries.count === 1 ? 'y' : 'ies'}{' '}
                    recorded while out:{' '}
                    {c.entries.latest.map((e, i) => (
                        <span key={e.id}>
                            {i > 0 ? ', ' : ''}
                            <Link
                                href={entryShow(e.id).url}
                                className="text-primary hover:underline"
                            >
                                {e.at}
                            </Link>
                        </span>
                    ))}
                </div>
            )}
            {c.returnNote && <div>{c.returnNote}</div>}
            <div className="flex flex-wrap gap-2">
                {c.can.confirm && (
                    <ActionButton
                        url={confirm(c.id).url}
                        label="I have it"
                        confirm="Confirm you took this asset? You are responsible for it until it is checked in."
                    />
                )}
                {c.can.decline && (
                    <ActionButton
                        url={decline(c.id).url}
                        label="Decline"
                        reason="Why is it not taken?"
                        variant="outline"
                    />
                )}
                {c.can.record && (
                    <Link
                        href={
                            entryCreate({
                                query: { context: `checkout:${c.id}` },
                            }).url
                        }
                        className="inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium hover:bg-muted"
                    >
                        Record an entry
                    </Link>
                )}
                {c.can.receive &&
                    toggle('Check in', (close) => (
                        <ReceiveForm checkout={c} onDone={close} />
                    ))}
            </div>
        </div>
    );
}
