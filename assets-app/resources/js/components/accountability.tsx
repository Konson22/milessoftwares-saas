import { router, usePage } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { QrImage } from '@/components/qr';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import type { WorkFile } from '@/lib/work';
import * as disposals from '@/routes/disposals';
import { document as describeDocument } from '@/routes/resources/files';
import * as expenses from '@/routes/resources/expenses';
import { store as requestDisposal } from '@/routes/resources/disposals';
import { replace as replaceLabel } from '@/routes/resources/label';
import { store as requestTransfer } from '@/routes/resources/transfers';
import * as transfers from '@/routes/transfers';

type Tone = 'neutral' | 'info' | 'success' | 'warning' | 'danger';

const toOptions = (labels: Record<string, string>): Option[] =>
    Object.entries(labels).map(([value, label]) => ({ value, label }));

const money = (value: number | string) =>
    Number(value).toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

// ---- Transfers ----

export type TransferRow = {
    id: string;
    reference: string;
    status: string;
    statusLabel: string;
    resource: { id: string; label: string };
    from: string;
    to: string;
    reason: string;
    plannedOn: string | null;
    requestedBy: string;
    createdAt: string | null;
    decidedBy: string | null;
    decisionNote: string | null;
    receivedBy: string | null;
    receivedAt: string | null;
    receivedCondition: string | null;
    receivedNote: string | null;
    cancelledReason: string | null;
    needsDispatch?: boolean;
    consignment?: string | null;
    carrier?: string | null;
    dispatchedAt?: string | null;
    expectedArrival?: string | null;
    outcome?: string | null;
    outcomeLabel?: string | null;
    resolution?: string | null;
    resolutionNote?: string | null;
    resolutions?: Record<string, string>;
    can: {
        decide: boolean;
        receive: boolean;
        cancel: boolean;
        dispatch?: boolean;
        resolve?: boolean;
    };
};

const TRANSFER_TONE: Record<string, Tone> = {
    requested: 'warning',
    approved: 'info',
    in_transit: 'info',
    disputed: 'danger',
    completed: 'success',
    returned: 'neutral',
    lost: 'danger',
    rejected: 'neutral',
    cancelled: 'neutral',
};

export function TransferStatus({ row }: { row: TransferRow }) {
    return (
        <Badge tone={TRANSFER_TONE[row.status] ?? 'neutral'}>
            {row.statusLabel}
        </Badge>
    );
}

/** Approve, reject, confirm receipt, cancel: only what the server allows. */
export function TransferActions({
    row,
    conditions,
}: {
    row: TransferRow;
    conditions: Record<string, string>;
}) {
    return (
        <div className="flex flex-wrap gap-2">
            {row.can.decide && (
                <>
                    <ActionButton
                        url={
                            transfers.decide({
                                transfer: row.id,
                                decision: 'approve',
                            }).url
                        }
                        label="Approve"
                        reason="Note (optional)"
                        reasonOptional
                    />
                    <ActionButton
                        url={
                            transfers.decide({
                                transfer: row.id,
                                decision: 'reject',
                            }).url
                        }
                        label="Reject"
                        reason="Why is it rejected?"
                        variant="outline"
                    />
                </>
            )}
            {row.can.receive && (
                <Toggle label="Confirm received">
                    {(done) => (
                        <ReceiveForm
                            row={row}
                            conditions={conditions}
                            onDone={done}
                        />
                    )}
                </Toggle>
            )}
            {row.can.resolve &&
                Object.entries(row.resolutions ?? {}).map(([value, label]) => (
                    <ActionButton
                        key={value}
                        url={transfers.resolve(row.id).url}
                        label={label}
                        reason="How was it resolved?"
                        variant="outline"
                        data={{ resolution: value }}
                    />
                ))}
            {row.can.cancel && (
                <ActionButton
                    url={transfers.cancel(row.id).url}
                    label="Cancel"
                    reason="Why is it cancelled?"
                    variant="outline"
                />
            )}
        </div>
    );
}

function ReceiveForm({
    row,
    conditions,
    onDone,
}: {
    row: TransferRow;
    conditions: Record<string, string>;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        outcome: 'received',
        received_condition: '',
        received_note: '',
    });

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(transfers.receive(row.id).url, data, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            <p className="text-sm">
                {row.resource.label} → {row.to}
            </p>
            <SelectField
                label="What arrived"
                value={data.outcome}
                onChange={(outcome) => setData((d) => ({ ...d, outcome }))}
                options={[
                    { value: 'received', label: 'Received in order' },
                    { value: 'damaged', label: 'Received damaged' },
                    { value: 'missing', label: 'Did not arrive' },
                    { value: 'rejected', label: 'Refused at delivery' },
                ]}
                error={errors.outcome}
            />
            <SelectField
                label="Condition it arrived in"
                value={data.received_condition}
                onChange={(received_condition) =>
                    setData((d) => ({ ...d, received_condition }))
                }
                options={toOptions(conditions)}
                empty="Not assessed"
                error={errors.received_condition}
            />
            <TextArea
                label={
                    data.outcome === 'received'
                        ? 'Note (optional)'
                        : 'What is wrong with the delivery?'
                }
                value={data.received_note}
                onChange={(received_note) =>
                    setData((d) => ({ ...d, received_note }))
                }
                error={errors.received_note}
            />
            {errors.transfer && (
                <p className="text-sm text-destructive">{errors.transfer}</p>
            )}
            <p className="text-xs text-muted-foreground">
                {data.outcome === 'received' || data.outcome === 'damaged'
                    ? 'Custody and location change now, and the movement history keeps the move.'
                    : 'Nothing moves: the transfer stays disputed until an approver resolves it.'}
            </p>
            <div>
                <Button type="submit">Confirm received</Button>
            </div>
        </form>
    );
}

export function TransferTable({
    rows,
    conditions,
    showAsset = true,
}: {
    rows: TransferRow[];
    conditions: Record<string, string>;
    showAsset?: boolean;
}) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead className="border-b text-left text-xs text-muted-foreground">
                    <tr>
                        <th className="px-4 py-2 font-medium">Transfer</th>
                        {showAsset && (
                            <th className="px-4 py-2 font-medium">Asset</th>
                        )}
                        <th className="px-4 py-2 font-medium">From</th>
                        <th className="px-4 py-2 font-medium">To</th>
                        <th className="px-4 py-2 font-medium">Status</th>
                        <th className="px-4 py-2 font-medium" />
                    </tr>
                </thead>
                <tbody>
                    {rows.map((t) => (
                        <tr
                            key={t.id}
                            className="border-b align-top last:border-0"
                        >
                            <td className="px-4 py-2">
                                <div className="font-medium">{t.reference}</div>
                                <div className="text-muted-foreground">
                                    {t.reason}
                                </div>
                                <div className="text-xs text-muted-foreground">
                                    {t.requestedBy} · {t.createdAt}
                                    {t.plannedOn && ` · planned ${t.plannedOn}`}
                                </div>
                            </td>
                            {showAsset && (
                                <td className="px-4 py-2">
                                    {t.resource.label}
                                </td>
                            )}
                            <td className="px-4 py-2">{t.from}</td>
                            <td className="px-4 py-2">{t.to}</td>
                            <td className="px-4 py-2">
                                <TransferStatus row={t} />
                                <div className="mt-1 text-xs text-muted-foreground">
                                    {t.consignment &&
                                        `${t.consignment} · carried by ${t.carrier}${t.expectedArrival ? ` · expected ${t.expectedArrival}` : ''} · `}
                                    {t.outcomeLabel && `${t.outcomeLabel} · `}
                                    {t.resolution &&
                                        `${t.resolution}: ${t.resolutionNote} · `}
                                    {t.receivedBy &&
                                        `Received by ${t.receivedBy} · ${t.receivedAt}`}
                                    {!t.receivedBy &&
                                        t.decidedBy &&
                                        `Decided by ${t.decidedBy}`}
                                    {t.decisionNote && ` · ${t.decisionNote}`}
                                    {t.cancelledReason &&
                                        ` · ${t.cancelledReason}`}
                                </div>
                            </td>
                            <td className="px-4 py-2">
                                <TransferActions
                                    row={t}
                                    conditions={conditions}
                                />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

type Targets = Record<'user' | 'person' | 'department' | 'location', Option[]>;

function RequestTransferForm({
    resourceId,
    targets,
    onDone,
}: {
    resourceId: string;
    targets: Targets;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        to_type: 'user',
        to_id: '',
        to_location_id: '',
        reason: '',
        planned_on: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    requestTransfer(resourceId).url,
                    {
                        ...data,
                        to_type: data.to_type || null,
                        to_id: data.to_type ? data.to_id || null : null,
                        to_location_id: data.to_location_id || null,
                        planned_on: data.planned_on || null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="New custodian"
                value={data.to_type}
                onChange={(to_type) => set({ to_type, to_id: '' })}
                options={[
                    { value: 'user', label: 'A member' },
                    { value: 'person', label: 'A person without a login' },
                    { value: 'department', label: 'A department' },
                    { value: 'location', label: 'A location' },
                ]}
                empty="No change (move it only)"
            />
            {data.to_type !== '' && (
                <SelectField
                    label="Who"
                    value={data.to_id}
                    onChange={(to_id) => set({ to_id })}
                    options={targets[data.to_type as keyof Targets] ?? []}
                    empty="Choose…"
                    error={errors.to_id}
                />
            )}
            <SelectField
                label="New location"
                value={data.to_location_id}
                onChange={(to_location_id) => set({ to_location_id })}
                options={targets.location}
                empty="No change"
                error={errors.to_location_id}
            />
            <TextField
                label="Planned for (optional)"
                type="date"
                value={data.planned_on}
                onChange={(planned_on) => set({ planned_on })}
            />
            <TextArea
                label="Why it moves"
                value={data.reason}
                onChange={(reason) => set({ reason })}
                error={errors.reason ?? errors.resource}
                className="sm:col-span-2"
            />
            <p className="text-xs text-muted-foreground sm:col-span-2">
                A transfer approver other than you approves it. Nothing moves
                until the receiving side confirms it arrived.
            </p>
            <div className="sm:col-span-2">
                <Button type="submit">Request transfer</Button>
            </div>
        </form>
    );
}

// ---- Disposal ----

type Disposal = {
    id: string;
    reference: string;
    method: string;
    status: string;
    statusLabel: string;
    reason: string;
    requestedBy: string;
    decidedBy: string | null;
    decisionNote: string | null;
    disposedOn: string | null;
    recipient: string | null;
    value: string | null;
    valueCurrency: string | null;
    storesData?: boolean;
    sanitization?: string | null;
    sanitizationReference?: string | null;
    sanitizedOn?: string | null;
    sanitizedBy?: string | null;
    canDecide: boolean;
    canComplete: boolean;
    canCancel: boolean;
} | null;

export type AssetAccountability = {
    targets: Targets | null;
    transfers: TransferRow[];
    openTransfer: string | null;
    disposal: Disposal;
    expenses: {
        id: string;
        spentOn: string;
        category: string;
        description: string;
        amount: string;
        currency: string;
        supplier: string | null;
        reference: string | null;
    }[];
    costTotals: Record<
        string,
        {
            purchase: number;
            maintenance: number;
            expenses: number;
            total: number;
        }
    >;
    expenseCategories: Record<string, string>;
    documentTypes: Record<string, string>;
    disposalMethods: Record<string, string>;
    can: { transfer: boolean; dispose: boolean; costs: boolean };
};

const DISPOSAL_TONE: Record<string, Tone> = {
    requested: 'warning',
    approved: 'info',
    completed: 'danger',
    rejected: 'neutral',
    cancelled: 'neutral',
};

function RequestDisposalForm({
    resourceId,
    methods,
    onDone,
}: {
    resourceId: string;
    methods: Record<string, string>;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        method: '',
        reason: '',
        proposed_on: '',
    });

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    requestDisposal(resourceId).url,
                    { ...data, proposed_on: data.proposed_on || null },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="How it leaves"
                value={data.method}
                onChange={(method) => setData((d) => ({ ...d, method }))}
                options={toOptions(methods)}
                empty="Choose…"
                error={errors.method}
            />
            <TextArea
                label="Why"
                value={data.reason}
                onChange={(reason) => setData((d) => ({ ...d, reason }))}
                error={errors.reason}
            />
            <TextField
                label="Proposed date (optional)"
                type="date"
                value={data.proposed_on}
                onChange={(proposed_on) =>
                    setData((d) => ({ ...d, proposed_on }))
                }
            />
            <p className="text-xs text-muted-foreground">
                A disposal approver other than you approves it. The asset and
                all its records stay; it is only marked disposed when the
                disposal is recorded as done.
            </p>
            <div>
                <Button type="submit">Request disposal</Button>
            </div>
        </form>
    );
}

const SANITIZATION = [
    { value: 'wiped', label: 'Securely erased (overwritten)' },
    { value: 'degaussed', label: 'Degaussed' },
    { value: 'destroyed', label: 'Storage physically destroyed' },
    { value: 'removed', label: 'Storage removed and kept' },
    { value: 'not_possible', label: 'Not possible (lost or stolen; reported)' },
];

function CompleteDisposalForm({
    id,
    storesData,
    onDone,
}: {
    id: string;
    storesData: boolean;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        disposed_on: '',
        recipient: '',
        value: '',
        value_currency: '',
        completion_note: '',
        sanitization_method: '',
        sanitization_reference: '',
        sanitized_on: '',
        sanitized_by: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    disposals.complete(id).url,
                    {
                        ...data,
                        disposed_on: data.disposed_on || null,
                        value: data.value || null,
                        value_currency: data.value_currency || null,
                        sanitization_method: data.sanitization_method || null,
                        sanitized_on: data.sanitized_on || null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <TextField
                label="Disposed on"
                type="date"
                value={data.disposed_on}
                onChange={(disposed_on) => set({ disposed_on })}
                error={errors.disposed_on}
            />
            <TextField
                label="To whom (buyer, recipient, authority)"
                value={data.recipient}
                onChange={(recipient) => set({ recipient })}
            />
            <TextField
                label="Amount received (optional)"
                inputMode="decimal"
                value={data.value}
                onChange={(value) => set({ value })}
            />
            <TextField
                label="Currency"
                value={data.value_currency}
                onChange={(value_currency) =>
                    set({ value_currency: value_currency.toUpperCase() })
                }
                placeholder="SSP"
                error={errors.value_currency}
            />
            <TextArea
                label="Note (optional)"
                value={data.completion_note}
                onChange={(completion_note) => set({ completion_note })}
                className="sm:col-span-2"
            />
            {storesData && (
                <fieldset className="grid gap-4 rounded-md border p-3 sm:col-span-2 sm:grid-cols-2">
                    <legend className="px-1 text-sm font-medium">
                        Data sanitization (this asset stores data)
                    </legend>
                    <SelectField
                        label="How the data was removed"
                        value={data.sanitization_method}
                        onChange={(sanitization_method) =>
                            set({ sanitization_method })
                        }
                        options={SANITIZATION}
                        empty="Choose…"
                        error={errors.sanitization_method}
                    />
                    <TextField
                        label="Certificate or report reference"
                        value={data.sanitization_reference}
                        onChange={(sanitization_reference) =>
                            set({ sanitization_reference })
                        }
                        error={errors.sanitization_reference}
                    />
                    <TextField
                        label="Done on"
                        type="date"
                        value={data.sanitized_on}
                        onChange={(sanitized_on) => set({ sanitized_on })}
                        error={errors.sanitized_on}
                    />
                    <TextField
                        label="Done by (person or company)"
                        value={data.sanitized_by}
                        onChange={(sanitized_by) => set({ sanitized_by })}
                        error={errors.sanitized_by}
                    />
                </fieldset>
            )}
            {errors.disposal && (
                <p className="text-sm text-destructive sm:col-span-2">
                    {errors.disposal}
                </p>
            )}
            <p className="text-xs text-muted-foreground sm:col-span-2">
                Custody and assignments end, the asset becomes inactive and
                disposed. Nothing is deleted.
            </p>
            <div className="sm:col-span-2">
                <Button type="submit" variant="destructive">
                    Record as disposed
                </Button>
            </div>
        </form>
    );
}

// ---- The asset page ----

/** The asset page's Transfers tab. */
export function AssetTransfersPanel({
    resourceId,
    data,
    conditions,
}: {
    resourceId: string;
    data: AssetAccountability;
    conditions: Record<string, string>;
}) {
    return (
        <div className="grid gap-6">
            <Panel>
                <PanelHeader
                    title={`Transfers (${data.transfers.length})`}
                    description="Moves to another custodian or place: requested, approved by someone else, then confirmed by whoever receives it."
                    actions={
                        data.can.transfer &&
                        data.targets && (
                            <Toggle label="Request transfer" variant="outline">
                                {(done) => (
                                    <RequestTransferForm
                                        resourceId={resourceId}
                                        targets={data.targets!}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                        )
                    }
                />
                {data.transfers.length === 0 ? (
                    <PanelBody>
                        <EmptyState icon={ArrowLeftRight} title="No transfers">
                            Custody changes made by asset managers directly show
                            in History.
                        </EmptyState>
                    </PanelBody>
                ) : (
                    <TransferTable
                        rows={data.transfers}
                        conditions={conditions}
                        showAsset={false}
                    />
                )}
            </Panel>
            <DisposalPanel resourceId={resourceId} data={data} />
        </div>
    );
}

function DisposalPanel({
    resourceId,
    data,
}: {
    resourceId: string;
    data: AssetAccountability;
}) {
    const d = data.disposal;
    if (!d && !data.can.dispose) {
        return null;
    }

    return (
        <Panel>
            <PanelHeader
                title="Disposal"
                actions={
                    data.can.dispose && (
                        <Toggle label="Request disposal" variant="outline">
                            {(done) => (
                                <RequestDisposalForm
                                    resourceId={resourceId}
                                    methods={data.disposalMethods}
                                    onDone={done}
                                />
                            )}
                        </Toggle>
                    )
                }
            />
            <PanelBody>
                {!d ? (
                    <p className="text-sm text-muted-foreground">
                        No disposal requested.
                    </p>
                ) : (
                    <div className="grid gap-3 text-sm">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="font-medium">{d.reference}</span>
                            <span>{d.method}</span>
                            <Badge tone={DISPOSAL_TONE[d.status] ?? 'neutral'}>
                                {d.statusLabel}
                            </Badge>
                        </div>
                        <p>{d.reason}</p>
                        <p className="text-xs text-muted-foreground">
                            Requested by {d.requestedBy}
                            {d.decidedBy && ` · decided by ${d.decidedBy}`}
                            {d.decisionNote && ` · ${d.decisionNote}`}
                            {d.disposedOn && ` · disposed ${d.disposedOn}`}
                            {d.recipient && ` to ${d.recipient}`}
                            {d.value &&
                                ` · ${money(d.value)} ${d.valueCurrency}`}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            {d.canDecide && (
                                <>
                                    <ActionButton
                                        url={
                                            disposals.decide({
                                                disposal: d.id,
                                                decision: 'approve',
                                            }).url
                                        }
                                        label="Approve"
                                        reason="Note (optional)"
                                        reasonOptional
                                    />
                                    <ActionButton
                                        url={
                                            disposals.decide({
                                                disposal: d.id,
                                                decision: 'reject',
                                            }).url
                                        }
                                        label="Reject"
                                        reason="Why is it rejected?"
                                        variant="outline"
                                    />
                                </>
                            )}
                            {d.canComplete && (
                                <Toggle label="Record as disposed">
                                    {(done) => (
                                        <CompleteDisposalForm
                                            id={d.id}
                                            storesData={d.storesData ?? false}
                                            onDone={done}
                                        />
                                    )}
                                </Toggle>
                            )}
                            {d.canCancel && (
                                <ActionButton
                                    url={disposals.cancel(d.id).url}
                                    label="Cancel"
                                    reason="Why is it cancelled?"
                                    variant="outline"
                                />
                            )}
                        </div>
                    </div>
                )}
            </PanelBody>
        </Panel>
    );
}

export function CostTotals({
    totals,
}: {
    totals: AssetAccountability['costTotals'];
}) {
    const rows = Object.entries(totals);
    if (rows.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                No costs recorded yet.
            </p>
        );
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead className="border-b text-left text-xs text-muted-foreground">
                    <tr>
                        <th className="px-4 py-2 font-medium">Currency</th>
                        <th className="px-4 py-2 text-right font-medium">
                            Purchase
                        </th>
                        <th className="px-4 py-2 text-right font-medium">
                            Maintenance
                        </th>
                        <th className="px-4 py-2 text-right font-medium">
                            Other expenses
                        </th>
                        <th className="px-4 py-2 text-right font-medium">
                            Total
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map(([currency, t]) => (
                        <tr key={currency} className="border-b last:border-0">
                            <td className="px-4 py-2 font-medium">
                                {currency}
                            </td>
                            <td className="px-4 py-2 text-right">
                                {money(t.purchase)}
                            </td>
                            <td className="px-4 py-2 text-right">
                                {money(t.maintenance)}
                            </td>
                            <td className="px-4 py-2 text-right">
                                {money(t.expenses)}
                            </td>
                            <td className="px-4 py-2 text-right font-medium">
                                {money(t.total)}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function ExpenseForm({
    resourceId,
    categories,
    today,
    onDone,
}: {
    resourceId: string;
    categories: Record<string, string>;
    today: string;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        spent_on: today,
        category: '',
        description: '',
        amount: '',
        currency: '',
        supplier: '',
        reference: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(expenses.store(resourceId).url, data, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            <TextField
                label="Paid on"
                type="date"
                value={data.spent_on}
                onChange={(spent_on) => set({ spent_on })}
                error={errors.spent_on}
            />
            <SelectField
                label="For"
                value={data.category}
                onChange={(category) => set({ category })}
                options={toOptions(categories)}
                empty="Choose…"
                error={errors.category}
            />
            <TextField
                label="What was paid for"
                value={data.description}
                onChange={(description) => set({ description })}
                error={errors.description}
                className="sm:col-span-2"
            />
            <TextField
                label="Amount"
                inputMode="decimal"
                value={data.amount}
                onChange={(amount) => set({ amount })}
                error={errors.amount}
            />
            <TextField
                label="Currency"
                value={data.currency}
                onChange={(currency) =>
                    set({ currency: currency.toUpperCase() })
                }
                placeholder="SSP"
                error={errors.currency}
            />
            <TextField
                label="Supplier (optional)"
                value={data.supplier}
                onChange={(supplier) => set({ supplier })}
            />
            <TextField
                label="Receipt or reference (optional)"
                value={data.reference}
                onChange={(reference) => set({ reference })}
            />
            <div className="sm:col-span-2">
                <Button type="submit">Record expense</Button>
            </div>
        </form>
    );
}

/** The asset page's Costs tab: totals per currency and the expenses kept here. */
export function AssetCostsPanel({
    resourceId,
    data,
    canManage,
    today,
}: {
    resourceId: string;
    data: AssetAccountability;
    canManage: boolean;
    today: string;
}) {
    return (
        <div className="grid gap-6">
            <Panel>
                <PanelHeader
                    title="What it has cost"
                    description="Purchase, completed maintenance and other expenses, each in its own currency. Currencies are never added together or converted."
                />
                <CostTotals totals={data.costTotals} />
            </Panel>
            <Panel>
                <PanelHeader
                    title={`Other expenses (${data.expenses.length})`}
                    description="Fuel is in Fuel; repair costs are on maintenance records."
                    actions={
                        canManage && (
                            <Toggle label="Record expense" variant="outline">
                                {(done) => (
                                    <ExpenseForm
                                        resourceId={resourceId}
                                        categories={data.expenseCategories}
                                        today={today}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                        )
                    }
                />
                {data.expenses.length === 0 ? (
                    <PanelBody>
                        <p className="text-sm text-muted-foreground">
                            None recorded.
                        </p>
                    </PanelBody>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <tbody>
                                {data.expenses.map((e) => (
                                    <tr
                                        key={e.id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-4 py-2 whitespace-nowrap">
                                            {e.spentOn}
                                        </td>
                                        <td className="px-4 py-2">
                                            <div className="font-medium">
                                                {e.description}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {[
                                                    e.category,
                                                    e.supplier,
                                                    e.reference,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2 text-right whitespace-nowrap">
                                            {money(e.amount)} {e.currency}
                                        </td>
                                        <td className="px-4 py-2 text-right">
                                            {canManage && (
                                                <ActionButton
                                                    url={
                                                        expenses.destroy(e.id)
                                                            .url
                                                    }
                                                    method="delete"
                                                    label="Remove"
                                                    variant="outline"
                                                    confirm="Remove this expense? The history keeps a note of it."
                                                />
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>
        </div>
    );
}

// ---- Documents and the label ----

export type AssetDocument = WorkFile & {
    docType: string | null;
    docReference: string | null;
    issuedOn: string | null;
    expiresOn: string | null;
    expiry: 'expired' | 'soon' | 'valid' | null;
};

const EXPIRY: Record<string, { tone: Tone; label: string }> = {
    expired: { tone: 'danger', label: 'Expired' },
    soon: { tone: 'warning', label: 'Expires soon' },
    valid: { tone: 'success', label: 'Valid' },
};

function DocumentForm({
    file,
    types,
    onDone,
}: {
    file: AssetDocument;
    types: Record<string, string>;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        doc_type: file.docType ?? '',
        doc_reference: file.docReference ?? '',
        issued_on: file.issuedOn ?? '',
        expires_on: file.expiresOn ?? '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.put(
                    describeDocument(file.id).url,
                    {
                        doc_type: data.doc_type || null,
                        doc_reference: data.doc_reference || null,
                        issued_on: data.issued_on || null,
                        expires_on: data.expires_on || null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="Type"
                value={data.doc_type}
                onChange={(doc_type) => set({ doc_type })}
                options={toOptions(types)}
                empty="Not set"
                error={errors.doc_type}
            />
            <TextField
                label="Number or reference"
                value={data.doc_reference}
                onChange={(doc_reference) => set({ doc_reference })}
            />
            <TextField
                label="Issued on"
                type="date"
                value={data.issued_on}
                onChange={(issued_on) => set({ issued_on })}
            />
            <TextField
                label="Expires on"
                type="date"
                value={data.expires_on}
                onChange={(expires_on) => set({ expires_on })}
                error={errors.expires_on}
                hint="Reminders go out 30 days and 7 days before, and on the day."
            />
            <div className="sm:col-span-2">
                <Button type="submit">Save</Button>
            </div>
        </form>
    );
}

/** Document files of the asset with their type and expiry. */
export function AssetDocumentsPanel({
    files,
    types,
    canManage,
}: {
    files: AssetDocument[];
    types: Record<string, string>;
    canManage: boolean;
}) {
    const docs = files.filter((f) => f.kind === 'document');
    if (docs.length === 0) {
        return null;
    }

    return (
        <Panel>
            <PanelHeader
                title={`Documents (${docs.length})`}
                description="Registration, insurance, licences, warranties: give each its type and expiry to be reminded before it lapses."
            />
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <tbody>
                        {docs.map((f) => (
                            <tr key={f.id} className="border-b last:border-0">
                                <td className="px-4 py-2">
                                    <div className="font-medium">{f.name}</div>
                                    <div className="text-xs text-muted-foreground">
                                        {[
                                            f.docType && types[f.docType],
                                            f.docReference,
                                            f.issuedOn &&
                                                `issued ${f.issuedOn}`,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ') || 'No details yet'}
                                    </div>
                                </td>
                                <td className="px-4 py-2 whitespace-nowrap">
                                    {f.expiresOn ?? '—'}
                                </td>
                                <td className="px-4 py-2">
                                    {f.expiry && (
                                        <Badge tone={EXPIRY[f.expiry].tone}>
                                            {EXPIRY[f.expiry].label}
                                        </Badge>
                                    )}
                                </td>
                                <td className="px-4 py-2 text-right">
                                    {canManage && (
                                        <Toggle
                                            label="Details"
                                            variant="outline"
                                        >
                                            {(done) => (
                                                <DocumentForm
                                                    file={f}
                                                    types={types}
                                                    onDone={done}
                                                />
                                            )}
                                        </Toggle>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </Panel>
    );
}

/** The asset's QR label: the scan address only, never names or serials. */
export function AssetLabelPanel({
    resourceId,
    url,
}: {
    resourceId: string;
    url: string;
}) {
    return (
        <Panel>
            <PanelHeader
                title="QR label"
                description="The label holds a random code only. Scanning it opens this asset after sign-in, for people who may see it."
                actions={
                    <ActionButton
                        url={replaceLabel(resourceId).url}
                        label="Replace label"
                        variant="outline"
                        confirm="Make a new label? The printed one stops working."
                    />
                }
            />
            <PanelBody>
                <QrImage value={url} size={128} />
            </PanelBody>
        </Panel>
    );
}
