import { Head, Link, router, usePage } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import {
    index as resourcesIndex,
    show,
    store,
    templates as templatesPage,
    update,
} from '@/routes/resources';

export type CategoryOption = {
    value: string;
    label: string;
    active: boolean;
    /** Types suggested in it (Car, Pickup...). */
    types: string[];
    /** The default it started as (vehicles, generators...), null for the workspace's own. */
    key: string | null;
};

export type AssetTemplate = {
    key: string;
    id: string | null;
    starter: boolean;
    version: number;
    active: boolean;
    name: string;
    type: string;
    /** The workspace category new assets go in. */
    categoryId: string | null;
    kind: 'asset' | 'monitored_location';
    description: string;
    fields: { name: string; label: string; type: string; unit?: string }[];
    measurements: string[];
    fuel: { method: 'distance' | 'hours'; fuel_type: string } | null;
    suggested_sheets: string[];
};

type Detail = { label: string; value: string; unit: string };

type Props = {
    resource: {
        id: string;
        code: string;
        name: string;
        type: string;
        categoryId: string | null;
        kind: 'asset' | 'monitored_location';
        status: 'active' | 'inactive' | 'retired';
        description: string | null;
        locationId: string | null;
        manufacturer: string | null;
        model: string | null;
        serialNumber: string | null;
        responsibleId: string | null;
        departmentId: string | null;
        acquiredOn: string | null;
        barcode: string | null;
        ownershipType: string | null;
        purchaseCost: string | null;
        purchaseCurrency: string | null;
        supplier: string | null;
        purchaseReference: string | null;
        warrantyExpiresOn: string | null;
        usefulLifeMonths: number | null;
        commissionedOn: string | null;
        condition: string | null;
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
        metadata: {
            name: string;
            label: string;
            value: string;
            unit?: string;
        }[];
        template: { name: string; version: number } | null;
    } | null;
    templates: AssetTemplate[];
    chosen: string;
    locations: { value: string; label: string }[];
    members: { value: string; label: string }[];
    /** Central's departments (ADR-0033). */
    departments: { value: string; label: string }[];
    ownership: { value: string; label: string }[];
    conditions: { value: string; label: string }[];
    fuels: { value: string; label: string }[];
    /** The workspace currency, the default for a purchase cost. */
    currency: string;
    categories: CategoryOption[];
    /** Types already used, by category id. */
    usedTypes: Record<string, string[]>;
    now: string;
};

const KINDS = [
    { value: 'asset', label: 'Physical asset (equipment, vehicle, unit)' },
    {
        value: 'monitored_location',
        label: 'Monitored location (a room or store that is checked)',
    },
];

/** The details a template asks for, empty, ready to fill. */
function detailsOf(template: AssetTemplate | null): Detail[] {
    return (template?.fields ?? []).map((f) => ({
        label: f.label,
        value: '',
        unit: f.unit ?? '',
    }));
}

/**
 * Registers or changes an asset (ADR-0031 §5). A new asset starts from a
 * template: its category, kind, the details to fill and the log sheets
 * suggested. The asset keeps a copy of the template as it was, so later
 * changes to the template never change it.
 */
export default function ResourceForm({
    resource,
    templates,
    chosen,
    locations,
    members,
    departments,
    ownership,
    conditions,
    fuels,
    currency,
    categories,
    usedTypes,
    now,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const initialTemplate =
        templates.find((t) => t.key === chosen) ??
        (resource === null ? null : null);
    const [templateKey, setTemplateKey] = useState(
        resource === null ? (initialTemplate?.key ?? '') : '',
    );
    const template = templates.find((t) => t.key === templateKey) ?? null;
    const [data, setData] = useState({
        code: resource?.code ?? '',
        name: resource?.name ?? '',
        type: resource?.type ?? initialTemplate?.type ?? '',
        category_id: resource?.categoryId ?? initialTemplate?.categoryId ?? '',
        kind: resource?.kind ?? initialTemplate?.kind ?? 'asset',
        status: resource?.status ?? 'active',
        description: resource?.description ?? '',
        location_id: resource?.locationId ?? '',
        manufacturer: resource?.manufacturer ?? '',
        model: resource?.model ?? '',
        serial_number: resource?.serialNumber ?? '',
        responsible_id: resource?.responsibleId ?? '',
        department_id: resource?.departmentId ?? '',
        acquired_on: resource?.acquiredOn ?? '',
        barcode: resource?.barcode ?? '',
        ownership_type: resource?.ownershipType ?? '',
        purchase_cost: resource?.purchaseCost ?? '',
        purchase_currency: resource?.purchaseCurrency ?? currency,
        supplier: resource?.supplier ?? '',
        purchase_reference: resource?.purchaseReference ?? '',
        warranty_expires_on: resource?.warrantyExpiresOn ?? '',
        useful_life_months:
            resource?.usefulLifeMonths != null
                ? String(resource.usefulLifeMonths)
                : '',
        commissioned_on: resource?.commissionedOn ?? '',
        condition: resource?.condition ?? '',
        lifecycle_stage: 'active',
    });
    const v = resource?.vehicle;
    const [vehicle, setVehicle] = useState({
        registration_number: v?.registrationNumber ?? '',
        vin: v?.vin ?? '',
        engine_number: v?.engineNumber ?? '',
        year: v?.year != null ? String(v.year) : '',
        fuel_type: v?.fuelType ?? '',
        tank_capacity_l: v?.tankCapacityL ?? '',
        transmission: v?.transmission ?? '',
        odometer_at_registration:
            v?.odometerAtRegistration != null
                ? String(v.odometerAtRegistration)
                : '',
        licence_class: v?.licenceClass ?? '',
    });
    const setV = (patch: Partial<typeof vehicle>) =>
        setVehicle({ ...vehicle, ...patch });
    const [details, setDetails] = useState<Detail[]>(
        resource
            ? resource.metadata.map((m) => ({
                  label: m.label,
                  value: m.value,
                  unit: m.unit ?? '',
              }))
            : detailsOf(initialTemplate),
    );
    const [fuel, setFuel] = useState({
        method: initialTemplate?.fuel?.method ?? 'hours',
        fuel_type: initialTemplate?.fuel?.fuel_type ?? 'diesel',
        rate: '',
        effective_from: now,
    });
    const set = (patch: Partial<typeof data>) => setData({ ...data, ...patch });
    const isVehicle =
        data.kind === 'asset' &&
        categories.find((c) => c.value === data.category_id)?.key ===
            'vehicles';

    const pick = (key: string) => {
        const next = templates.find((t) => t.key === key) ?? null;
        setTemplateKey(key);
        if (next) {
            set({
                type: next.type,
                kind: next.kind,
                category_id: next.categoryId ?? data.category_id,
            });
            setDetails(detailsOf(next));
            if (next.fuel) {
                setFuel({
                    ...fuel,
                    method: next.fuel.method,
                    fuel_type: next.fuel.fuel_type,
                });
            }
        }
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const payload = {
            ...data,
            category_id: data.category_id || null,
            location_id: data.location_id || null,
            responsible_id: data.responsible_id || null,
            department_id: data.department_id || null,
            acquired_on: data.acquired_on || null,
            purchase_cost: data.purchase_cost || null,
            purchase_currency: data.purchase_cost
                ? data.purchase_currency
                : null,
            useful_life_months: data.useful_life_months || null,
            ...(isVehicle ? { vehicle } : {}),
            ...(resource === null ? {} : { lifecycle_stage: undefined }),
            metadata: details.filter((d) => d.label.trim() !== ''),
            ...(resource === null
                ? {
                      template: templateKey || null,
                      fuel: fuel.rate.trim() !== '' ? fuel : null,
                  }
                : {}),
        };
        if (resource) {
            router.put(update(resource.id).url, payload, {
                preserveScroll: true,
                onSuccess: () => router.visit(show(resource.id).url),
            });
        } else {
            router.post(store().url, payload, { preserveScroll: true });
        }
    };

    const title = resource
        ? `Change ${resource.code}`
        : 'Register an asset or monitored location';
    const category = categories.find((c) => c.value === data.category_id);
    // The category's suggested types and those already used in it.
    const typeChoices = [
        ...new Set([
            ...(category?.types ?? []),
            ...(usedTypes[data.category_id] ?? []),
        ]),
    ];
    const showFuel =
        resource === null &&
        data.kind === 'asset' &&
        (template?.fuel != null ||
            ['vehicles', 'generators'].includes(category?.key ?? ''));

    return (
        <>
            <Head title={title} />
            <PageHeader
                title={title}
                actions={
                    <Button asChild variant="outline" size="sm">
                        <Link href={templatesPage()}>Asset templates</Link>
                    </Button>
                }
            />
            <form onSubmit={submit} className="grid gap-6">
                {resource === null && (
                    <Panel>
                        <PanelHeader
                            title="Start from a template"
                            description="A template sets the category, the details to record and the log sheets suggested. You can change everything below."
                        />
                        <PanelBody>
                            <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                {templates.map((t) => (
                                    <button
                                        key={t.key}
                                        type="button"
                                        onClick={() => pick(t.key)}
                                        aria-pressed={templateKey === t.key}
                                        className={`rounded-md border p-3 text-left text-sm hover:bg-muted ${
                                            templateKey === t.key
                                                ? 'border-[#0f766e] bg-[#e6f4f2]'
                                                : ''
                                        }`}
                                    >
                                        <span className="flex items-center justify-between gap-2 font-medium">
                                            {t.name}
                                            <Badge
                                                tone={
                                                    t.kind ===
                                                    'monitored_location'
                                                        ? 'info'
                                                        : 'neutral'
                                                }
                                            >
                                                {t.kind === 'monitored_location'
                                                    ? 'Location'
                                                    : t.starter
                                                      ? 'Starter'
                                                      : `v${t.version}`}
                                            </Badge>
                                        </span>
                                        <span className="mt-1 block text-muted-foreground">
                                            {t.description}
                                        </span>
                                    </button>
                                ))}
                                <button
                                    type="button"
                                    onClick={() => {
                                        setTemplateKey('');
                                        setDetails([]);
                                    }}
                                    aria-pressed={templateKey === ''}
                                    className={`rounded-md border p-3 text-left text-sm hover:bg-muted ${
                                        templateKey === ''
                                            ? 'border-[#0f766e] bg-[#e6f4f2]'
                                            : ''
                                    }`}
                                >
                                    <span className="font-medium">
                                        No template
                                    </span>
                                    <span className="mt-1 block text-muted-foreground">
                                        Fill everything in yourself.
                                    </span>
                                </button>
                            </div>
                        </PanelBody>
                    </Panel>
                )}

                <Panel>
                    <PanelHeader
                        title="Identity"
                        description={
                            resource?.template
                                ? `Registered from the ${resource.template.name} template (version ${resource.template.version}).`
                                : undefined
                        }
                    />
                    <PanelBody className="grid gap-4 sm:grid-cols-2">
                        <TextField
                            label="Code"
                            value={data.code}
                            onChange={(code) => set({ code })}
                            error={errors.code}
                            placeholder={
                                resource ? 'GEN-01' : 'Leave empty: GEN-0001…'
                            }
                            required={resource !== null}
                            hint={
                                resource
                                    ? undefined
                                    : 'Empty: the next code for its category.'
                            }
                        />
                        <TextField
                            label="Name"
                            value={data.name}
                            onChange={(name) => set({ name })}
                            error={errors.name}
                            placeholder="Main generator"
                            required
                        />
                        <SelectField
                            label="Category"
                            value={data.category_id}
                            onChange={(category_id) => set({ category_id })}
                            options={categories
                                .filter(
                                    (c) =>
                                        c.active ||
                                        c.value === data.category_id,
                                )
                                .map((c) => ({
                                    value: c.value,
                                    label: c.label,
                                }))}
                            empty="From the type"
                            error={errors.category_id}
                            hint="The broad group: Vehicles, Generators, Cooling…"
                        />
                        <div className="grid gap-1.5">
                            <TextField
                                label="Type"
                                value={data.type}
                                onChange={(type) => set({ type })}
                                error={errors.type}
                                placeholder={category?.types[0] ?? 'Car'}
                                hint="What it is within its category. Log sheets that ask for this type, or for its category, offer it."
                                required
                            />
                            {typeChoices.length > 0 && (
                                <div className="flex flex-wrap gap-1">
                                    {typeChoices.map((t) => (
                                        <button
                                            key={t}
                                            type="button"
                                            onClick={() => set({ type: t })}
                                            aria-pressed={data.type === t}
                                            className={`rounded border px-1.5 py-0.5 text-xs hover:bg-muted ${
                                                data.type === t
                                                    ? 'border-[#0f766e] bg-[#e6f4f2]'
                                                    : ''
                                            }`}
                                        >
                                            {t}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                        <SelectField
                            label="Kind"
                            value={data.kind}
                            onChange={(kind) =>
                                set({ kind: kind as typeof data.kind })
                            }
                            options={KINDS}
                            error={errors.kind}
                        />
                        <SelectField
                            label="Location"
                            value={data.location_id}
                            onChange={(location_id) => set({ location_id })}
                            options={locations}
                            empty={
                                data.kind === 'monitored_location'
                                    ? 'Choose where it is'
                                    : 'None'
                            }
                            error={errors.location_id}
                        />
                        <SelectField
                            label="Responsible person"
                            value={data.responsible_id}
                            onChange={(responsible_id) =>
                                set({ responsible_id })
                            }
                            options={members}
                            empty="Nobody in particular"
                            error={errors.responsible_id}
                        />
                        <SelectField
                            label="Department"
                            value={data.department_id}
                            onChange={(department_id) => set({ department_id })}
                            options={departments}
                            empty="No department"
                            error={errors.department_id}
                            hint="The department that owns it, from the workspace's departments."
                        />
                        {resource === null && (
                            <SelectField
                                label="Stage"
                                value={data.lifecycle_stage}
                                onChange={(lifecycle_stage) =>
                                    set({ lifecycle_stage })
                                }
                                options={[
                                    {
                                        value: 'active',
                                        label: 'Active (in use)',
                                    },
                                    {
                                        value: 'registered',
                                        label: 'Registered (not received yet)',
                                    },
                                    {
                                        value: 'received',
                                        label: 'Received (not in use yet)',
                                    },
                                    {
                                        value: 'commissioned',
                                        label: 'Commissioned',
                                    },
                                ]}
                                error={errors.lifecycle_stage}
                                hint="Later stages (inactive, decommissioned, retired) are set on the asset's page, with a reason."
                            />
                        )}
                        <TextArea
                            label="Description"
                            value={data.description}
                            onChange={(description) => set({ description })}
                            error={errors.description}
                            className="sm:col-span-2"
                            rows={2}
                        />
                    </PanelBody>
                </Panel>

                {data.kind === 'asset' && (
                    <Panel>
                        <PanelHeader
                            title="Ownership and acquisition"
                            description="For the asset register and cost reports. The cost stays in its own currency."
                        />
                        <PanelBody className="grid gap-4 sm:grid-cols-3">
                            <SelectField
                                label="Ownership"
                                value={data.ownership_type}
                                onChange={(ownership_type) =>
                                    set({ ownership_type })
                                }
                                options={ownership}
                                empty="Not recorded"
                                error={errors.ownership_type}
                            />
                            <TextField
                                label="Purchase cost"
                                inputMode="decimal"
                                value={data.purchase_cost}
                                onChange={(purchase_cost) =>
                                    set({ purchase_cost })
                                }
                                error={errors.purchase_cost}
                            />
                            <TextField
                                label="Currency"
                                value={data.purchase_currency}
                                onChange={(purchase_currency) =>
                                    set({
                                        purchase_currency:
                                            purchase_currency.toUpperCase(),
                                    })
                                }
                                error={errors.purchase_currency}
                                placeholder="USD"
                            />
                            <TextField
                                label="Supplier"
                                value={data.supplier}
                                onChange={(supplier) => set({ supplier })}
                                error={errors.supplier}
                            />
                            <TextField
                                label="Purchase reference"
                                value={data.purchase_reference}
                                onChange={(purchase_reference) =>
                                    set({ purchase_reference })
                                }
                                error={errors.purchase_reference}
                                placeholder="Invoice or order number"
                            />
                            <TextField
                                label="Warranty until"
                                type="date"
                                value={data.warranty_expires_on}
                                onChange={(warranty_expires_on) =>
                                    set({ warranty_expires_on })
                                }
                                error={errors.warranty_expires_on}
                            />
                            <TextField
                                label="Expected useful life (months)"
                                inputMode="numeric"
                                value={data.useful_life_months}
                                onChange={(useful_life_months) =>
                                    set({ useful_life_months })
                                }
                                error={errors.useful_life_months}
                            />
                            <TextField
                                label="Commissioned on"
                                type="date"
                                value={data.commissioned_on}
                                onChange={(commissioned_on) =>
                                    set({ commissioned_on })
                                }
                                error={errors.commissioned_on}
                            />
                            <SelectField
                                label="Physical condition"
                                value={data.condition}
                                onChange={(condition) => set({ condition })}
                                options={conditions}
                                empty="Not recorded"
                                error={errors.condition}
                            />
                            <TextField
                                label="Barcode or label number"
                                value={data.barcode}
                                onChange={(barcode) => set({ barcode })}
                                error={errors.barcode}
                                hint="An existing barcode, if it has one."
                            />
                        </PanelBody>
                    </Panel>
                )}

                {isVehicle && (
                    <Panel>
                        <PanelHeader
                            title="Vehicle"
                            description="Registration numbers and VINs are unique in the workspace."
                        />
                        <PanelBody className="grid gap-4 sm:grid-cols-3">
                            <TextField
                                label="Registration number"
                                value={vehicle.registration_number}
                                onChange={(registration_number) =>
                                    setV({ registration_number })
                                }
                                error={errors['vehicle.registration_number']}
                            />
                            <TextField
                                label="VIN"
                                value={vehicle.vin}
                                onChange={(vin) => setV({ vin })}
                                error={errors['vehicle.vin']}
                            />
                            <TextField
                                label="Engine number"
                                value={vehicle.engine_number}
                                onChange={(engine_number) =>
                                    setV({ engine_number })
                                }
                                error={errors['vehicle.engine_number']}
                            />
                            <TextField
                                label="Year"
                                inputMode="numeric"
                                value={vehicle.year}
                                onChange={(year) => setV({ year })}
                                error={errors['vehicle.year']}
                            />
                            <SelectField
                                label="Fuel"
                                value={vehicle.fuel_type}
                                onChange={(fuel_type) => setV({ fuel_type })}
                                options={fuels}
                                empty="Not recorded"
                                error={errors['vehicle.fuel_type']}
                            />
                            <TextField
                                label="Tank capacity (L)"
                                inputMode="decimal"
                                value={vehicle.tank_capacity_l}
                                onChange={(tank_capacity_l) =>
                                    setV({ tank_capacity_l })
                                }
                                error={errors['vehicle.tank_capacity_l']}
                            />
                            <SelectField
                                label="Transmission"
                                value={vehicle.transmission}
                                onChange={(transmission) =>
                                    setV({ transmission })
                                }
                                options={[
                                    { value: 'manual', label: 'Manual' },
                                    { value: 'automatic', label: 'Automatic' },
                                ]}
                                empty="Not recorded"
                                error={errors['vehicle.transmission']}
                            />
                            <TextField
                                label="Odometer at registration (km)"
                                inputMode="numeric"
                                value={vehicle.odometer_at_registration}
                                onChange={(odometer_at_registration) =>
                                    setV({ odometer_at_registration })
                                }
                                error={
                                    errors['vehicle.odometer_at_registration']
                                }
                            />
                            <TextField
                                label="Licence class needed"
                                value={vehicle.licence_class}
                                onChange={(licence_class) =>
                                    setV({ licence_class })
                                }
                                error={errors['vehicle.licence_class']}
                                placeholder="B, C, D…"
                            />
                        </PanelBody>
                    </Panel>
                )}

                {data.kind === 'asset' && (
                    <Panel>
                        <PanelHeader title="Make and model" />
                        <PanelBody className="grid gap-4 sm:grid-cols-3">
                            <TextField
                                label="Manufacturer"
                                value={data.manufacturer}
                                onChange={(manufacturer) =>
                                    set({ manufacturer })
                                }
                                error={errors.manufacturer}
                            />
                            <TextField
                                label="Model"
                                value={data.model}
                                onChange={(model) => set({ model })}
                                error={errors.model}
                            />
                            <TextField
                                label="Serial number"
                                value={data.serial_number}
                                onChange={(serial_number) =>
                                    set({ serial_number })
                                }
                                error={errors.serial_number}
                            />
                            <TextField
                                label="Acquired on"
                                type="date"
                                value={data.acquired_on}
                                onChange={(acquired_on) => set({ acquired_on })}
                                error={errors.acquired_on}
                            />
                        </PanelBody>
                    </Panel>
                )}

                <Panel>
                    <PanelHeader
                        title="Details"
                        description="Facts about this asset, such as its capacity or rated power. Empty details are not kept."
                    />
                    <PanelBody className="grid gap-3">
                        {details.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                No details yet.
                            </p>
                        )}
                        {details.map((d, i) => (
                            <div
                                key={i}
                                className="grid items-end gap-2 sm:grid-cols-[1fr_1fr_8rem_auto]"
                            >
                                <TextField
                                    label="Detail"
                                    value={d.label}
                                    onChange={(label) =>
                                        setDetails(
                                            details.map((x, j) =>
                                                j === i ? { ...x, label } : x,
                                            ),
                                        )
                                    }
                                    error={errors[`metadata.${i}.label`]}
                                />
                                <TextField
                                    label="Value"
                                    value={d.value}
                                    onChange={(value) =>
                                        setDetails(
                                            details.map((x, j) =>
                                                j === i ? { ...x, value } : x,
                                            ),
                                        )
                                    }
                                    error={errors[`metadata.${i}.value`]}
                                />
                                <TextField
                                    label="Unit"
                                    value={d.unit}
                                    onChange={(unit) =>
                                        setDetails(
                                            details.map((x, j) =>
                                                j === i ? { ...x, unit } : x,
                                            ),
                                        )
                                    }
                                />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label={`Remove ${d.label || 'detail'}`}
                                    onClick={() =>
                                        setDetails(
                                            details.filter((_, j) => j !== i),
                                        )
                                    }
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        ))}
                        {errors.metadata && (
                            <p className="text-sm text-destructive">
                                {errors.metadata}
                            </p>
                        )}
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    setDetails([
                                        ...details,
                                        { label: '', value: '', unit: '' },
                                    ])
                                }
                            >
                                <Plus className="size-4" /> Add a detail
                            </Button>
                        </div>
                    </PanelBody>
                </Panel>

                {showFuel && (
                    <Panel>
                        <PanelHeader
                            title="Fuel rate (optional)"
                            description="Used to estimate fuel on its activities. You can add or change it later on the asset's page."
                        />
                        <PanelBody className="grid gap-4 sm:grid-cols-3">
                            <SelectField
                                label="Calculated"
                                value={fuel.method}
                                onChange={(method) =>
                                    setFuel({
                                        ...fuel,
                                        method: method as typeof fuel.method,
                                    })
                                }
                                options={[
                                    {
                                        value: 'distance',
                                        label: 'By distance (L/100 km)',
                                    },
                                    {
                                        value: 'hours',
                                        label: 'By running hours (L/h)',
                                    },
                                ]}
                            />
                            <SelectField
                                label="Fuel"
                                value={fuel.fuel_type}
                                onChange={(fuel_type) =>
                                    setFuel({ ...fuel, fuel_type })
                                }
                                options={[
                                    { value: 'diesel', label: 'Diesel' },
                                    { value: 'petrol', label: 'Petrol' },
                                    { value: 'other', label: 'Other' },
                                ]}
                            />
                            <TextField
                                label={
                                    fuel.method === 'distance'
                                        ? 'Litres per 100 km'
                                        : 'Litres per hour'
                                }
                                value={fuel.rate}
                                onChange={(rate) => setFuel({ ...fuel, rate })}
                                inputMode="decimal"
                                error={errors.rate}
                            />
                        </PanelBody>
                    </Panel>
                )}

                {template && template.suggested_sheets.length > 0 && (
                    <p className="text-sm text-muted-foreground">
                        After saving, the asset page suggests log sheets for a{' '}
                        {template.name.toLowerCase()}: create one from a starter
                        or link an existing one.
                    </p>
                )}

                <div className="flex gap-2">
                    <Button type="submit">
                        {resource ? 'Save changes' : 'Register'}
                    </Button>
                    <Button asChild variant="ghost">
                        <Link
                            href={
                                resource ? show(resource.id) : resourcesIndex()
                            }
                        >
                            Cancel
                        </Link>
                    </Button>
                </div>
            </form>
        </>
    );
}
