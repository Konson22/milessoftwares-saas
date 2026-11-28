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
} | null;

export type CustodianOptions = {
    people: Option[];
    departments: Option[];
    locations: Option[];
} | null;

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
                            : 'Nobody is accountable for it yet'}
                    </p>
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
    const [type, setType] = useState('user');
    const [target, setTarget] = useState('');
    const [from, setFrom] = useState('');
    const [condition, setCondition] = useState('');
    const [note, setNote] = useState('');
    const choices: Record<string, Option[]> = {
        user: members,
        person: options.people,
        department: options.departments,
        location: options.locations,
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
                        starts_on: from || null,
                        condition: condition || null,
                        note: note || null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="Custodian is"
                value={type}
                onChange={(v) => {
                    setType(v);
                    setTarget('');
                }}
                options={[
                    { value: 'user', label: 'A member (signs in)' },
                    { value: 'person', label: 'A person without a login' },
                    { value: 'department', label: 'A department' },
                    { value: 'location', label: 'A location' },
                ]}
            />
            <SelectField
                label="Who or where"
                value={target}
                onChange={setTarget}
                options={choices[type] ?? []}
                empty="Choose"
                error={errors.target_id}
            />
            <TextField
                label="From"
                type="date"
                value={from}
                onChange={setFrom}
                error={errors.starts_on}
                hint="Empty: today. The current custodian's custody ends the day before."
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
        !can('logbook.manage') ||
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
                        logbook. A sheet already made there for this type of
                        asset is linked, not copied; doing it twice changes
                        nothing.
                    </p>
                    <SelectField
                        label="Logbook"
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
