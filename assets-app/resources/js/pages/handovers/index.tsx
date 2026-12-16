import { Head, Link, router, usePage } from '@inertiajs/react';
import { PackageOpen } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import * as handovers from '@/routes/handovers';
import * as replacements from '@/routes/replacements';
import { show as showAsset } from '@/routes/resources';

type Ref = { id: string; label: string };

type Handover = {
    id: string;
    reference: string;
    kind: 'issue' | 'return';
    status: string;
    statusLabel: string;
    asset: Ref;
    holder: string | null;
    holderType: string;
    source: string;
    sourceReference: string | null;
    accessories: string[];
    missing: string[];
    condition: string | null;
    faults: string | null;
    damaged: boolean;
    returnLocation: string | null;
    remarks: string | null;
    at: string | null;
    confirmedAt: string | null;
    acknowledgedAt: string | null;
    ackMethod: string | null;
    awaitsHolder: boolean;
    /** ADR-0040 O3: an office's accountable custodian, who acknowledges. */
    accountable?: string | null;
};

type Custody = {
    id: string;
    asset: Ref;
    holder: string;
    type: string | null;
    since: string;
    due: string | null;
    overdue: boolean;
    returning: boolean;
};

type Replacement = {
    id: string;
    reference: string;
    original: Ref;
    replacement: Ref;
    holder: string;
    reason: string;
    maintenance: string | null;
    issuedOn: string;
    expectedReturnOn: string;
    overdue: boolean;
    status: string;
    resolution: string | null;
    resolutionNote: string | null;
    held: boolean;
};

type Props = {
    toAcknowledge: Handover[];
    myAssets: Custody[];
    toReceive: Handover[];
    outstanding: Custody[];
    replacements: Replacement[];
    register: Handover[];
    options: {
        locations: Option[];
        conditions: Record<string, string>;
        held: Option[];
        available: Option[];
        maintenance: (Option & { resourceId: string })[];
    };
    can: { officer: boolean };
};

const when = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString() : '';

/**
 * Issue and return (ADR-0039 phase A2, brief §15–§16). Every issue and
 * return has a handover record; custody ends only when an officer
 * confirms the asset is back.
 */
export default function HandoversIndex(props: Props) {
    const {
        toAcknowledge,
        myAssets,
        toReceive,
        outstanding,
        register,
        options,
        can,
    } = props;

    return (
        <>
            <Head title="Issue & return" />
            <PageHeader
                title="Issue & return"
                description="Handover records for every asset issued or returned. A return ends custody only when an asset officer confirms the asset is back."
            />

            {toAcknowledge.length > 0 && (
                <Panel>
                    <PanelHeader title="Waiting for your acknowledgement" />
                    <ul className="divide-y">
                        {toAcknowledge.map((h) => (
                            <HandoverItem key={h.id} row={h} mine />
                        ))}
                    </ul>
                </Panel>
            )}

            {myAssets.length > 0 && (
                <Panel>
                    <PanelHeader title="Assets you hold" />
                    <CustodyList rows={myAssets} options={options} />
                </Panel>
            )}

            {can.officer && (
                <Panel>
                    <PanelHeader
                        title={`Returns to receive (${toReceive.length})`}
                    />
                    {toReceive.length === 0 ? (
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                No return is waiting.
                            </p>
                        </PanelBody>
                    ) : (
                        <ul className="divide-y">
                            {toReceive.map((h) => (
                                <HandoverItem
                                    key={h.id}
                                    row={h}
                                    officer={can.officer}
                                />
                            ))}
                        </ul>
                    )}
                </Panel>
            )}

            {outstanding.length > 0 && (
                <Panel>
                    <PanelHeader title="Outstanding returns" />
                    <CustodyList
                        rows={outstanding}
                        options={options}
                        showHolder
                        canReturn={can.officer}
                    />
                </Panel>
            )}

            {(can.officer || props.replacements.length > 0) && (
                <ReplacementsPanel {...props} />
            )}

            <Panel>
                <PanelHeader title="Handover register" />
                {register.length === 0 ? (
                    <PanelBody>
                        <EmptyState icon={PackageOpen} title="No handovers yet">
                            Each custody set on an asset records its issue here.
                        </EmptyState>
                    </PanelBody>
                ) : (
                    <ul className="divide-y">
                        {register.map((h) => (
                            <HandoverItem
                                key={h.id}
                                row={h}
                                officer={can.officer}
                            />
                        ))}
                    </ul>
                )}
            </Panel>
        </>
    );
}

function HandoverItem({
    row,
    mine,
    officer,
}: {
    row: Handover;
    mine?: boolean;
    officer?: boolean;
}) {
    return (
        <li className="grid gap-1 px-4 py-3 text-sm">
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">{row.reference}</span>
                <Badge tone={row.kind === 'issue' ? 'info' : 'neutral'}>
                    {row.kind === 'issue' ? 'Issue' : 'Return'}
                </Badge>
                <Badge
                    tone={
                        row.status === 'awaiting_receipt'
                            ? 'warning'
                            : row.status === 'cancelled'
                              ? 'neutral'
                              : 'success'
                    }
                >
                    {row.statusLabel}
                </Badge>
                {row.awaitsHolder ? (
                    <Badge tone="warning">Not acknowledged</Badge>
                ) : (
                    row.ackMethod &&
                    row.ackMethod !== 'not_required' && (
                        <Badge tone="success">
                            {row.ackMethod === 'paper'
                                ? 'Signed form recorded'
                                : 'Acknowledged'}
                        </Badge>
                    )
                )}
                {row.damaged && <Badge tone="danger">Damaged</Badge>}
            </div>
            <div>
                <Link
                    href={showAsset(row.asset.id).url}
                    className="font-medium underline-offset-2 hover:underline"
                >
                    {row.asset.label}
                </Link>{' '}
                · {row.kind === 'issue' ? 'to' : 'from'} {row.holder} ·{' '}
                {when(row.at)}
                {row.sourceReference && (
                    <span className="text-muted-foreground">
                        {' '}
                        · {row.source} {row.sourceReference}
                    </span>
                )}
            </div>
            <div className="text-muted-foreground">
                {row.condition && <>Condition: {row.condition} · </>}
                Accessories:{' '}
                {row.accessories.length > 0
                    ? row.accessories.join(', ')
                    : 'none'}
                {row.missing.length > 0 && (
                    <> · Missing: {row.missing.join(', ')}</>
                )}
                {row.returnLocation && <> · To: {row.returnLocation}</>}
            </div>
            {row.accountable && (
                <div>Accountable custodian: {row.accountable}</div>
            )}
            {row.faults && <div>Faults: {row.faults}</div>}
            <div className="mt-1 flex flex-wrap gap-2">
                <Button variant="outline" size="sm" asChild>
                    <a href={handovers.pdf(row.id).url}>Print form (PDF)</a>
                </Button>
                {mine && row.awaitsHolder && (
                    <ActionButton
                        url={handovers.acknowledge(row.id).url}
                        label="Acknowledge"
                        confirm={
                            row.kind === 'issue'
                                ? `Confirm you received ${row.asset.label} as described?`
                                : `Confirm this return of ${row.asset.label} as described?`
                        }
                    />
                )}
                {officer && row.status === 'awaiting_receipt' && (
                    <>
                        <ActionButton
                            url={handovers.receive(row.id).url}
                            label="Confirm received"
                            reason="Receipt note (optional)"
                            reasonOptional
                        />
                        <ActionButton
                            url={handovers.cancel(row.id).url}
                            label="Cancel return"
                            variant="outline"
                            confirm="Cancel this return? Custody stays as it is."
                        />
                    </>
                )}
                {officer &&
                    row.awaitsHolder &&
                    (row.holderType === 'person' || row.accountable) && (
                        <ActionButton
                            url={handovers.paper(row.id).url}
                            label="Record signed form"
                            reason="Where is the signed form kept?"
                            variant="outline"
                        />
                    )}
            </div>
        </li>
    );
}

function CustodyList({
    rows,
    options,
    showHolder,
    canReturn = true,
}: {
    rows: Custody[];
    options: Props['options'];
    showHolder?: boolean;
    canReturn?: boolean;
}) {
    return (
        <ul className="divide-y">
            {rows.map((c) => (
                <li
                    key={c.id}
                    className="flex flex-wrap items-center gap-3 px-4 py-3 text-sm"
                >
                    <div className="min-w-0 flex-1">
                        <Link
                            href={showAsset(c.asset.id).url}
                            className="font-medium underline-offset-2 hover:underline"
                        >
                            {c.asset.label}
                        </Link>
                        <div className="text-muted-foreground">
                            {showHolder && <>{c.holder} · </>}
                            since {c.since}
                            {c.due && <> · due back {c.due}</>}
                            {c.type && c.type !== 'individual' && (
                                <> · {c.type}</>
                            )}
                        </div>
                    </div>
                    {c.overdue && <Badge tone="danger">Overdue</Badge>}
                    {c.returning ? (
                        <Badge tone="warning">Return waiting for receipt</Badge>
                    ) : (
                        canReturn && (
                            <Toggle label="Return">
                                {(done) => (
                                    <ReturnForm
                                        custody={c}
                                        options={options}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                        )
                    )}
                </li>
            ))}
        </ul>
    );
}

function ReturnForm({
    custody,
    options,
    onDone,
}: {
    custody: Custody;
    options: Props['options'];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        accessories: '',
        missing_accessories: '',
        condition: '',
        faults: '',
        damaged: false,
        return_location_id: '',
        remarks: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid w-full gap-3 md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(handovers.returnMethod(custody.id).url, data, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            <SelectField
                label="Returned to"
                value={data.return_location_id}
                onChange={(return_location_id) => set({ return_location_id })}
                options={options.locations}
                empty="Choose…"
                error={errors.return_location_id}
            />
            <SelectField
                label="Condition"
                value={data.condition}
                onChange={(condition) => set({ condition })}
                options={Object.entries(options.conditions).map(
                    ([value, label]) => ({ value, label }),
                )}
                empty="Not assessed"
                error={errors.condition}
            />
            <TextField
                label="Accessories returned"
                value={data.accessories}
                onChange={(accessories) => set({ accessories })}
                hint="Separate with commas: charger, bag"
            />
            <TextField
                label="Accessories missing"
                value={data.missing_accessories}
                onChange={(missing_accessories) => set({ missing_accessories })}
            />
            <TextArea
                label="Reported faults"
                value={data.faults}
                onChange={(faults) => set({ faults })}
                rows={2}
            />
            <TextArea
                label="Remarks"
                value={data.remarks}
                onChange={(remarks) => set({ remarks })}
                rows={2}
            />
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={data.damaged}
                    onChange={(e) => set({ damaged: e.target.checked })}
                />
                The asset is damaged
            </label>
            {errors.return && (
                <p className="text-sm text-destructive md:col-span-2">
                    {errors.return}
                </p>
            )}
            <div className="md:col-span-2">
                <Button type="submit">Record return</Button>
            </div>
        </form>
    );
}

function ReplacementsPanel({ replacements: rows, options, can }: Props) {
    return (
        <Panel>
            <PanelHeader title="Temporary replacements" />
            {can.officer && (
                <PanelBody>
                    <Toggle label="Issue a replacement">
                        {(done) => (
                            <ReplacementForm options={options} onDone={done} />
                        )}
                    </Toggle>
                </PanelBody>
            )}
            {rows.length === 0 ? (
                <PanelBody>
                    <p className="text-sm text-muted-foreground">
                        No temporary replacement out.
                    </p>
                </PanelBody>
            ) : (
                <ul className="divide-y">
                    {rows.map((r) => (
                        <li key={r.id} className="grid gap-1 px-4 py-3 text-sm">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium">
                                    {r.reference}
                                </span>
                                <Badge
                                    tone={
                                        r.status === 'open'
                                            ? r.overdue
                                                ? 'danger'
                                                : 'warning'
                                            : 'success'
                                    }
                                >
                                    {r.status === 'open'
                                        ? r.overdue
                                            ? 'Overdue'
                                            : 'Out'
                                        : r.resolution}
                                </Badge>
                            </div>
                            <div>
                                {r.replacement.label} for {r.original.label} ·{' '}
                                {r.holder} · {r.issuedOn} → {r.expectedReturnOn}
                                {r.maintenance && (
                                    <> · repair {r.maintenance}</>
                                )}
                            </div>
                            <div className="text-muted-foreground">
                                {r.reason}
                                {r.resolutionNote && <> · {r.resolutionNote}</>}
                            </div>
                            {can.officer && r.status === 'open' && (
                                <div className="mt-1 flex flex-wrap gap-2">
                                    {r.held ? (
                                        <ActionButton
                                            url={
                                                replacements.permanent(r.id).url
                                            }
                                            label="Make permanent"
                                            reason="Why it stays (optional)"
                                            reasonOptional
                                            variant="outline"
                                        />
                                    ) : (
                                        <ActionButton
                                            url={replacements.resolve(r.id).url}
                                            label="Resolve"
                                            reason="How was it resolved?"
                                            variant="outline"
                                        />
                                    )}
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

function ReplacementForm({
    options,
    onDone,
}: {
    options: Props['options'];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        original_resource_id: '',
        replacement_resource_id: '',
        reason: '',
        maintenance_id: '',
        expected_return_on: '',
        accessories: '',
        condition: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));
    const repairs = options.maintenance.filter(
        (m) => m.resourceId === data.original_resource_id,
    );

    return (
        <form
            className="grid gap-3 md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(replacements.store().url, data, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            <SelectField
                label="Asset being replaced"
                value={data.original_resource_id}
                onChange={(original_resource_id) =>
                    set({ original_resource_id, maintenance_id: '' })
                }
                options={options.held}
                empty="Choose…"
                error={errors.original_resource_id}
            />
            <SelectField
                label="Replacement asset"
                value={data.replacement_resource_id}
                onChange={(replacement_resource_id) =>
                    set({ replacement_resource_id })
                }
                options={options.available}
                empty="Choose…"
                error={errors.replacement_resource_id}
            />
            <SelectField
                label="Related repair (optional)"
                value={data.maintenance_id}
                onChange={(maintenance_id) => set({ maintenance_id })}
                options={repairs}
                empty="None"
                error={errors.maintenance_id}
            />
            <TextField
                label="Expected back"
                type="date"
                value={data.expected_return_on}
                onChange={(expected_return_on) => set({ expected_return_on })}
                error={errors.expected_return_on}
            />
            <TextField
                label="Accessories issued"
                value={data.accessories}
                onChange={(accessories) => set({ accessories })}
                hint="Separate with commas"
            />
            <SelectField
                label="Condition at issue"
                value={data.condition}
                onChange={(condition) => set({ condition })}
                options={Object.entries(options.conditions).map(
                    ([value, label]) => ({ value, label }),
                )}
                empty="Not recorded"
            />
            <TextArea
                label="Reason"
                value={data.reason}
                onChange={(reason) => set({ reason })}
                error={errors.reason}
                className="md:col-span-2"
            />
            {errors.target_id && (
                <p className="text-sm text-destructive md:col-span-2">
                    {errors.target_id}
                </p>
            )}
            <p className="text-xs text-muted-foreground md:col-span-2">
                Allocation rules apply: if the holder is at their limit, an
                approved policy exception is needed first.
            </p>
            <div className="md:col-span-2">
                <Button type="submit">Issue replacement</Button>
            </div>
        </form>
    );
}
