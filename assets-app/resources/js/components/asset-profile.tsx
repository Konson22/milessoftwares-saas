import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { Toggle } from '@/components/work';
import { useCan } from '@/lib/access';
import { custodian, lifecycle, packageMethod } from '@/routes/resources';

type Option = { value: string; label: string };

export type AssetRegistration = {
    barcode: string | null;
    ownership: string | null;
    purchaseCost: string | null;
    purchaseCurrency: string | null;
    supplier: string | null;
    purchaseReference: string | null;
    warrantyExpiresOn: string | null;
    usefulLifeMonths: number | null;
    commissionedOn: string | null;
    condition: string | null;
    lifecycleStage: string;
    isVehicle: boolean;
    vehicle: {
        registrationNumber: string | null;
        vin: string | null;
        engineNumber: string | null;
        year: number | null;
        fuelType: string | null;
        tankCapacityL: string | null;
        transmission: string | null;
        odometerAtRegistration: number | null;
        licenceClass: string | null;
    } | null;
};

export type Custodian = {
    holder: string;
    type: 'user' | 'person' | 'department' | 'location';
    from: string;
    condition: string | null;
    assignmentType?: string | null;
    accountable?: string | null;
} | null;

type PlaceOption = Option & {
    kind?: string;
    responsibleId?: string | null;
    otherBranch?: boolean;
};

export type CustodianOptions = {
    people: Option[];
    departments: Option[];
    locations: PlaceOption[];
    staff?: Option[];
} | null;

/** ADR-0040 O3: assignment types as people read them. */
export const ASSIGNMENT_LABELS: Record<string, string> = {
    staff: 'Staff assignment',
    office: 'Office assignment',
    store: 'In store (unallocated)',
    location: 'At a place',
    department: 'Department',
};

/** The asset at a glance (ADR-0034 §7). */
export function AssetSummary({
    items,
}: {
    items: { label: string; value: string; tone?: 'danger' | 'warning' }[];
}) {
    return (
        <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            {items.map((i) => (
                <div
                    key={i.label}
                    className="rounded-lg border bg-card px-4 py-3"
                >
                    <div
                        className={`truncate text-base font-semibold ${
                            i.tone === 'danger'
                                ? 'text-destructive'
                                : i.tone === 'warning'
                                  ? 'text-[#8a5a00]'
                                  : ''
                        }`}
                    >
                        {i.value}
                    </div>
                    <div className="text-xs text-muted-foreground">
                        {i.label}
                    </div>
                </div>
            ))}
        </div>
    );
}

/**
 * Lifecycle stage and custody (ADR-0034 §8, §9). Both change only through
 * audited steps; the previous custodian's record is kept.
 */
export function LifecycleCustodyPanel({
    resourceId,
    stage,
    labels,
    next,
    custodian: current,
    options,
    members,
    conditions,
    canManage,
}: {
    resourceId: string;
    stage: string;
    labels: Record<string, string>;
    next: Option[];
    custodian: Custodian;
    options: CustodianOptions;
    members: Option[];
    conditions: Record<string, string>;
    canManage: boolean;
}) {
    return (
        <Panel className="mb-4">
            <PanelHeader title="Lifecycle and custody" />
            <PanelBody className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2 text-sm">
                    <p className="text-muted-foreground">Lifecycle stage</p>
                    <p>
                        <Badge
                            tone={stage === 'active' ? 'success' : 'neutral'}
                        >
                            {labels[stage] ?? stage}
                        </Badge>
                    </p>
                    {canManage && next.length > 0 && (
                        <div>
                            <Toggle label="Change stage" variant="outline">
                                {(close) => (
                                    <StageForm
                                        resourceId={resourceId}
                                        next={next}
                                        onDone={close}
                                    />
                                )}
                            </Toggle>
                        </div>
                    )}
                </div>
                <div className="grid gap-2 text-sm">
                    <p className="text-muted-foreground">Custodian</p>
                    <p className="font-medium">
                        {current
                            ? `${current.holder} · since ${current.from}`
                            : 'Unallocated: nobody holds it'}
                    </p>
                    {current?.assignmentType && (
                        <p className="text-muted-foreground">
                            {ASSIGNMENT_LABELS[current.assignmentType] ??
                                current.assignmentType}
                            {current.accountable &&
                                ` · accountable custodian ${current.accountable}`}
                        </p>
                    )}
                    {current?.condition && (
                        <p className="text-muted-foreground">
                            Handed over in{' '}
                            {conditions[current.condition]?.toLowerCase()}{' '}
                            condition
                        </p>
                    )}
                    {canManage && options && (
                        <div>
                            <Toggle
                                label={
                                    current
                                        ? 'Change custodian'
                                        : 'Set a custodian'
                                }
                                variant="outline"
                            >
                                {(close) => (
                                    <CustodianForm
                                        resourceId={resourceId}
                                        options={options}
                                        members={members}
                                        conditions={conditions}
                                        onDone={close}
                                    />
                                )}
                            </Toggle>
                        </div>
                    )}
                </div>
            </PanelBody>
        </Panel>
    );
}

function StageForm({
    resourceId,
    next,
    onDone,
}: {
    resourceId: string;
    next: Option[];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [stage, setStage] = useState(next[0]?.value ?? '');
    const [note, setNote] = useState('');

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.put(
                    lifecycle(resourceId).url,
                    { lifecycle_stage: stage, lifecycle_note: note || null },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="New stage"
                value={stage}
                onChange={setStage}
                options={next}
                error={errors.lifecycle_stage}
            />
            <TextArea
                label="Why"
                value={note}
                onChange={setNote}
                error={errors.lifecycle_note}
                rows={2}
            />
            <p className="text-xs text-muted-foreground">
                Decommissioned and retired assets keep every record but take no
                new ones. Disposal needs an approved request.
            </p>
            <div>
                <Button type="submit">Save stage</Button>
            </div>
        </form>
    );
}

function CustodianForm({
    resourceId,
    options,
    members,
    conditions,
    onDone,
}: {
    resourceId: string;
    options: NonNullable<CustodianOptions>;
    members: Option[];
    conditions: Record<string, string>;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    // ADR-0040 O3: what it is assigned to; offices, stores and other places are all locations.
    const [kind, setKind] = useState('user');
    const [target, setTarget] = useState('');
    const [accountable, setAccountable] = useState('');
    const [from, setFrom] = useState('');
    const [condition, setCondition] = useState('');
    const [note, setNote] = useState('');
    const [allocation, setAllocation] = useState('');
    const [accessories, setAccessories] = useState('');
    const [returnOn, setReturnOn] = useState('');
    const type = ['office', 'store', 'place'].includes(kind)
        ? 'location'
        : kind;
    const personal = type === 'user' || type === 'person';
    const placeKind = (l: PlaceOption) =>
        l.kind === 'store'
            ? 'store'
            : l.kind === 'office' || l.kind === 'room'
              ? 'office'
              : 'place';
    const places = (want: string) =>
        options.locations
            .filter((l) => placeKind(l) === want)
            .map((l) => ({
                value: l.value,
                label: l.otherBranch
                    ? `${l.label} (another branch: transfer)`
                    : l.label,
            }));
    const choices: Record<string, Option[]> = {
        user: members,
        person: options.people,
        department: options.departments,
        office: places('office'),
        store: places('store'),
        place: places('place'),
    };
    const pickTarget = (id: string) => {
        setTarget(id);
        // An office's responsible person answers for it unless someone else is named.
        const place = options.locations.find((l) => l.value === id);
        if (place?.responsibleId && accountable === '') {
            setAccountable(place.responsibleId);
        }
    };

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    custodian(resourceId).url,
                    {
                        target_type: type,
                        target_id: target,
                        accountable_person_id:
                            type === 'location' ? accountable || null : null,
                        starts_on: from || null,
                        condition: condition || null,
                        allocation_type: personal ? allocation || null : null,
                        accessories: accessories || null,
                        expected_return_on: returnOn || null,
                        note: note || null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="Assign to"
                value={kind}
                onChange={(v) => {
                    setKind(v);
                    setTarget('');
                    setAccountable('');
                }}
                options={[
                    { value: 'user', label: 'A staff member (signs in)' },
                    {
                        value: 'person',
                        label: 'A staff member without a login',
                    },
                    { value: 'office', label: 'An office (shared use)' },
                    { value: 'store', label: 'A store (unallocated)' },
                    { value: 'department', label: 'A department' },
                    { value: 'place', label: 'Another place (site, building)' },
                ]}
            />
            <SelectField
                label="Who or where"
                value={target}
                onChange={pickTarget}
                options={choices[kind] ?? []}
                empty="Choose"
                error={errors.target_id}
            />
            {(kind === 'office' || kind === 'store') && (
                <SelectField
                    label={
                        kind === 'office'
                            ? 'Accountable custodian'
                            : 'Storekeeper (optional)'
                    }
                    value={accountable}
                    onChange={setAccountable}
                    options={options.staff ?? []}
                    empty={
                        kind === 'office'
                            ? 'Choose who answers for it'
                            : "The store's responsible person"
                    }
                    error={errors.accountable_person_id}
                    hint={
                        kind === 'office'
                            ? 'They acknowledge receipt. It is not counted as allocated to them personally.'
                            : undefined
                    }
                />
            )}
            {personal && (
                <SelectField
                    label="Allocation type"
                    value={allocation}
                    onChange={setAllocation}
                    options={[
                        { value: 'individual', label: 'Individual assignment' },
                        {
                            value: 'shared',
                            label: 'Shared use (they are the accountable custodian)',
                        },
                        { value: 'temporary', label: 'Temporary assignment' },
                        {
                            value: 'replacement',
                            label: 'Replacement assignment',
                        },
                    ]}
                    empty="Individual assignment"
                    hint="Allocation rules count individual, temporary and replacement custody, in every branch."
                    error={errors.allocation_type}
                />
            )}
            <TextField
                label="From"
                type="date"
                value={from}
                onChange={setFrom}
                error={errors.starts_on}
                hint="Empty: today. The current custodian's custody ends the day before."
            />
            <TextField
                label="Expected back"
                type="date"
                value={returnOn}
                onChange={setReturnOn}
                error={errors.expected_return_on}
                hint="Needed for temporary and replacement assignments."
            />
            <TextField
                label="Accessories issued"
                value={accessories}
                onChange={setAccessories}
                hint="Separate with commas: charger, bag. Recorded on the handover form."
            />
            <SelectField
                label="Condition at handover"
                value={condition}
                onChange={setCondition}
                options={Object.entries(conditions).map(([value, label]) => ({
                    value,
                    label,
                }))}
                empty="Not recorded"
                error={errors.condition}
            />
            <TextArea
                label="Remarks"
                value={note}
                onChange={setNote}
                rows={2}
            />
            <div>
                <Button type="submit" disabled={!target}>
                    Save custodian
                </Button>
            </div>
        </form>
    );
}

/** Registration, acquisition and vehicle details, read-only (changed on the asset form). */
export function AssetDetailsPanel({
    asset,
    conditions,
}: {
    asset: AssetRegistration & {
        manufacturer: string | null;
        model: string | null;
        serialNumber: string | null;
        department: string | null;
        acquiredOn: string | null;
    };
    conditions: Record<string, string>;
}) {
    const money =
        asset.purchaseCost !== null
            ? `${Number(asset.purchaseCost).toLocaleString(undefined, { minimumFractionDigits: 2 })} ${asset.purchaseCurrency ?? ''}`
            : null;
    const groups: [string, [string, string | number | null][]][] = [
        [
            'Identification',
            [
                ['Manufacturer', asset.manufacturer],
                ['Model', asset.model],
                ['Serial number', asset.serialNumber],
                ['Barcode', asset.barcode],
            ],
        ],
        [
            'Ownership and acquisition',
            [
                ['Ownership', asset.ownership],
                ['Acquired on', asset.acquiredOn],
                ['Purchase cost', money],
                ['Supplier', asset.supplier],
                ['Purchase reference', asset.purchaseReference],
                ['Warranty until', asset.warrantyExpiresOn],
                [
                    'Expected useful life',
                    asset.usefulLifeMonths
                        ? `${asset.usefulLifeMonths} months`
                        : null,
                ],
            ],
        ],
        [
            'Operation',
            [
                ['Department', asset.department],
                ['Commissioned on', asset.commissionedOn],
                [
                    'Physical condition',
                    asset.condition ? conditions[asset.condition] : null,
                ],
            ],
        ],
    ];
    if (asset.isVehicle) {
        const v = asset.vehicle;
        groups.push([
            'Vehicle',
            [
                ['Registration number', v?.registrationNumber ?? null],
                ['VIN', v?.vin ?? null],
                ['Engine number', v?.engineNumber ?? null],
                ['Year', v?.year ?? null],
                ['Fuel', v?.fuelType ?? null],
                ['Tank', v?.tankCapacityL ? `${v.tankCapacityL} L` : null],
                ['Transmission', v?.transmission ?? null],
                [
                    'Odometer at registration',
                    v?.odometerAtRegistration != null
                        ? `${v.odometerAtRegistration.toLocaleString()} km`
                        : null,
                ],
                ['Licence class needed', v?.licenceClass ?? null],
            ],
        ]);
    }

    return (
        <div className="grid gap-4 lg:grid-cols-2">
            {groups.map(([title, rows]) => (
                <Panel key={title}>
                    <PanelHeader title={title} />
                    <PanelBody>
                        <dl className="grid grid-cols-[minmax(0,12rem)_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm">
                            {rows.map(([label, value]) => (
                                <div key={label} className="contents">
                                    <dt className="text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd>
                                        {value ?? (
                                            <span className="text-muted-foreground">
                                                Not recorded
                                            </span>
                                        )}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </PanelBody>
                </Panel>
            ))}
        </div>
    );
}

/** Sets up every log sheet the asset's type suggests, in one logbook (ADR-0034 §5). */
export function PackageButton({
    resourceId,
    suggested,
    logbooks,
}: {
    resourceId: string;
    suggested: { key: string; name: string; code: string }[];
    logbooks: Option[];
}) {
    const can = useCan();
    const [logbook, setLogbook] = useState(logbooks[0]?.value ?? '');
    if (
        !can('assets.manage') ||
        suggested.length === 0 ||
        logbooks.length === 0
    ) {
        return null;
    }

    return (
        <Toggle label="Set up its log sheets" variant="outline">
            {(close) => (
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.post(
                            packageMethod(resourceId).url,
                            { logbook_id: logbook },
                            { preserveScroll: true, onSuccess: close },
                        );
                    }}
                >
                    <p className="text-sm text-muted-foreground">
                        Sets up {suggested.map((s) => s.name).join(', ')} in one
                        logsheet. A sheet already made there for this type of
                        asset is linked, not copied; doing it twice changes
                        nothing.
                    </p>
                    <SelectField
                        label="Logsheet"
                        value={logbook}
                        onChange={setLogbook}
                        options={logbooks}
                    />
                    <div>
                        <Button type="submit" disabled={!logbook}>
                            Set up
                        </Button>
                    </div>
                </form>
            )}
        </Toggle>
    );
}
