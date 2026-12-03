import { ArrowLeftRight } from 'lucide-react';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import type { TransferRow } from '@/components/accountability';
import { TransferTable } from '@/components/accountability';
import { Pagination } from '@/components/entries-table';
import { SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Tabs, Toggle } from '@/components/work';
import type { Option, Paginated } from '@/lib/logbook';
import * as routes from '@/routes/transfers';

type RequestOptions = {
    locations: Option[];
    departments: Option[];
    members: Option[];
    people: Option[];
    assets: Option[];
};

type Props = {
    tab: string;
    counts: Record<string, number>;
    transfers: Paginated<TransferRow>;
    conditions: Record<string, string>;
    requestOptions: RequestOptions | null;
};

const TABS = [
    { value: 'open', label: 'In progress' },
    { value: 'to_approve', label: 'To approve' },
    { value: 'to_dispatch', label: 'To dispatch' },
    { value: 'to_receive', label: 'To receive' },
    { value: 'disputed', label: 'Disputed' },
    { value: 'done', label: 'Done' },
    { value: 'any', label: 'All' },
];

/**
 * Asset transfers (ADR-0034 phase 3; ADR-0039 B2): requested → approved →
 * dispatched (in transit) → received, per asset, with disputes for damaged,
 * missing or refused deliveries.
 */
export default function TransfersIndex({
    tab,
    counts,
    transfers,
    conditions,
    requestOptions,
}: Props) {
    const dispatchable = transfers.data.filter((t) => t.can.dispatch);

    return (
        <>
            <Head title="Transfers" />
            <PageHeader
                title="Transfers"
                description="Assets moving to another custodian or place. Assets that change place are dispatched first; custody and location change only when the receiving side confirms what arrived."
            />
            {requestOptions && (
                <Panel>
                    <PanelHeader title="Request a transfer" />
                    <PanelBody>
                        <Toggle label="Transfer several assets">
                            {(done) => (
                                <BatchRequest
                                    options={requestOptions}
                                    onDone={done}
                                />
                            )}
                        </Toggle>
                    </PanelBody>
                </Panel>
            )}
            <Tabs
                items={TABS.map((t) => ({
                    label:
                        counts[t.value] !== undefined
                            ? `${t.label} (${counts[t.value]})`
                            : t.label,
                    href: routes.index({ query: { tab: t.value } }).url,
                    active: tab === t.value,
                }))}
            />
            {dispatchable.length > 0 && (
                <Panel>
                    <PanelHeader title="Dispatch" />
                    <PanelBody>
                        <DispatchForm
                            rows={dispatchable}
                            conditions={conditions}
                        />
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                {transfers.data.length === 0 ? (
                    <PanelBody>
                        <EmptyState
                            icon={ArrowLeftRight}
                            title="No transfers here"
                        >
                            Transfers show here once requested.
                        </EmptyState>
                    </PanelBody>
                ) : (
                    <TransferTable
                        rows={transfers.data}
                        conditions={conditions}
                    />
                )}
                <Pagination page={transfers} />
            </Panel>
        </>
    );
}

function DispatchForm({
    rows,
    conditions,
}: {
    rows: TransferRow[];
    conditions: Record<string, string>;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [selected, setSelected] = useState<string[]>([]);
    const [data, setData] = useState({
        carrier: '',
        expected_arrival_on: '',
        dispatch_condition: '',
        notes: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-3 md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    routes.dispatch().url,
                    { ...data, transfer_ids: selected },
                    {
                        preserveScroll: true,
                        onSuccess: () => setSelected([]),
                    },
                );
            }}
        >
            <fieldset className="grid gap-1 text-sm md:col-span-2">
                <legend className="mb-1 font-medium">
                    Approved transfers to send together
                </legend>
                {rows.map((t) => (
                    <label key={t.id} className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={selected.includes(t.id)}
                            onChange={(e) =>
                                setSelected((s) =>
                                    e.target.checked
                                        ? [...s, t.id]
                                        : s.filter((x) => x !== t.id),
                                )
                            }
                        />
                        {t.reference} · {t.resource.label} → {t.to}
                    </label>
                ))}
                {errors.transfer_ids && (
                    <p className="text-destructive">{errors.transfer_ids}</p>
                )}
            </fieldset>
            <TextField
                label="Carried by"
                value={data.carrier}
                onChange={(carrier) => set({ carrier })}
                hint="The person, driver or courier who answers for it in transit."
                error={errors.carrier}
            />
            <TextField
                label="Expected arrival"
                type="date"
                value={data.expected_arrival_on}
                onChange={(expected_arrival_on) => set({ expected_arrival_on })}
                error={errors.expected_arrival_on}
            />
            <SelectField
                label="Condition at dispatch"
                value={data.dispatch_condition}
                onChange={(dispatch_condition) => set({ dispatch_condition })}
                options={Object.entries(conditions).map(([value, label]) => ({
                    value,
                    label,
                }))}
                empty="Not assessed"
            />
            <TextArea
                label="Notes (optional)"
                value={data.notes}
                onChange={(notes) => set({ notes })}
                rows={2}
            />
            <div className="md:col-span-2">
                <Button type="submit" disabled={selected.length === 0}>
                    Dispatch {selected.length || ''}
                </Button>
            </div>
        </form>
    );
}

function BatchRequest({
    options,
    onDone,
}: {
    options: RequestOptions;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [assets, setAssets] = useState<string[]>([]);
    const [data, setData] = useState({
        to_type: '',
        to_id: '',
        to_location_id: '',
        reason: '',
        planned_on: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));
    const targets: Record<string, Option[]> = {
        user: options.members,
        person: options.people,
        department: options.departments,
        location: options.locations,
    };

    return (
        <form
            className="grid gap-3 md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    routes.batch().url,
                    { ...data, resource_ids: assets },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <label className="grid gap-1 text-sm md:col-span-2">
                <span className="font-medium">Assets</span>
                <select
                    multiple
                    className="min-h-32 rounded-md border px-2 py-1"
                    value={assets}
                    onChange={(e) =>
                        setAssets(
                            Array.from(e.target.selectedOptions).map(
                                (o) => o.value,
                            ),
                        )
                    }
                >
                    {options.assets.map((a) => (
                        <option key={a.value} value={a.value}>
                            {a.label}
                        </option>
                    ))}
                </select>
                <span className="text-xs text-muted-foreground">
                    Hold Ctrl (or Cmd) to choose several. Each asset gets its
                    own transfer, received on its own.
                </span>
                {(errors.resource_ids || errors.resource) && (
                    <span className="text-destructive">
                        {errors.resource_ids ?? errors.resource}
                    </span>
                )}
            </label>
            <SelectField
                label="New custodian (optional)"
                value={data.to_type}
                onChange={(to_type) => set({ to_type, to_id: '' })}
                options={[
                    { value: 'user', label: 'A member' },
                    { value: 'person', label: 'A person without a login' },
                    { value: 'department', label: 'A department' },
                    { value: 'location', label: 'A location' },
                ]}
                empty="Keep the custodian"
            />
            {data.to_type !== '' && (
                <SelectField
                    label="Who or where"
                    value={data.to_id}
                    onChange={(to_id) => set({ to_id })}
                    options={targets[data.to_type] ?? []}
                    empty="Choose…"
                    error={errors.to_id}
                />
            )}
            <SelectField
                label="Destination location"
                value={data.to_location_id}
                onChange={(to_location_id) => set({ to_location_id })}
                options={options.locations}
                empty="Same place"
                error={errors.to_location_id}
            />
            <TextField
                label="Planned on (optional)"
                type="date"
                value={data.planned_on}
                onChange={(planned_on) => set({ planned_on })}
            />
            <TextArea
                label="Reason"
                value={data.reason}
                onChange={(reason) => set({ reason })}
                error={errors.reason}
                className="md:col-span-2"
            />
            <div className="md:col-span-2">
                <Button type="submit" disabled={assets.length === 0}>
                    Request {assets.length || ''} transfer(s)
                </Button>
            </div>
        </form>
    );
}
