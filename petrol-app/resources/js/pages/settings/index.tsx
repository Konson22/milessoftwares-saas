import { Form, Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { CurrencySelect } from '@/components/currency-select';
import { Field, Select } from '@/components/field';
import { useMoney } from '@/lib/use-money';
import {
    branding as saveBranding,
    index,
    station,
    tolerances as saveTolerances,
} from '@/routes/settings';
import { update as updatePayment } from '@/routes/settings/payments';
import { store as storePrice } from '@/routes/settings/prices';
import { store as storeSchedule } from '@/routes/settings/schedules';

type Props = {
    section: string;
    station: {
        code: string;
        collectionMode: string;
        salesEntry: 'every_sale' | 'bills_only';
        lowStockPercent: number;
        hours: string | null;
        notes: string | null;
        active: boolean;
        main: boolean;
        sharedPumps?: boolean;
        dispenseDuringReceiving?: boolean;
        waterAlertMm?: number | null;
        calibrationIntervalDays?: number | null;
        operations?: { fuel: boolean; service: boolean; store: boolean };
    } | null;
    schedules: {
        id: string;
        name: string;
        startsAt: string;
        endsAt: string;
        crossesMidnight: boolean;
        active: boolean;
    }[];
    products: { id: string; name: string; code: string }[];
    prices: { product: string; priceMinor: number; currency?: string | null }[];
    shiftNozzles?: {
        id: string;
        code: string;
        productId: string;
        lastLitres: string;
    }[];
    methods: { id: string; name: string; kind: string; active: boolean }[];
    accessUrl: string;
    currencies?: { code: string; name: string }[];
    tolerances?: {
        fuel_litres: string;
        fuel_percent: string;
        meter_gap_litres: string;
        dip_litres: string;
        dip_percent: string;
        delivery_litres: string;
        delivery_percent: string;
        reversals_per_shift: number;
        cash: Record<string, string>;
        bag?: Record<string, string>;
    } | null;
    canTolerances?: boolean;
    branding?: {
        name: string | null;
        logoUrl: string | null;
        businessLogoUrl: string | null;
        address: string | null;
        phone: string | null;
        email: string | null;
        taxId: string | null;
        footer: string | null;
    };
    canBrand?: boolean;
};

const SECTION_LABELS: Record<string, string> = {
    station: 'Station',
    schedules: 'Shift schedules',
    prices: 'Prices',
    payments: 'Payment methods',
    tolerances: 'Tolerances',
    documents: 'Logo & letterhead',
    access: 'People and roles',
};

const sections = [
    'station',
    'schedules',
    'prices',
    'payments',
    'tolerances',
    'documents',
    'access',
];

export default function Settings({
    section,
    station: current,
    schedules,
    products,
    prices,
    shiftNozzles = [],
    methods,
    accessUrl,
    currencies = [],
    tolerances = null,
    canTolerances = false,
    branding,
    canBrand = false,
}: Props) {
    const money = useMoney();
    const { errors, currency } = usePage().props;
    const [priceProduct, setPriceProduct] = useState(products[0]?.id ?? '');
    const readNozzles = shiftNozzles.filter(
        (nozzle) => nozzle.productId === priceProduct,
    );

    return (
        <>
            <Head title="Settings" />
            <PageHeader
                title="Station settings"
                description="The branch, its hours, prices and how cash is collected. People and roles stay in the workspace."
            />
            <nav className="mb-4 flex flex-wrap gap-2">
                {sections.map((name) => (
                    <Button
                        key={name}
                        asChild
                        variant={section === name ? 'default' : 'outline'}
                        size="sm"
                    >
                        <a href={index.url({ query: { section: name } })}>
                            {SECTION_LABELS[name] ?? name}
                        </a>
                    </Button>
                ))}
            </nav>

            {section === 'schedules' && (
                <Panel>
                    <PanelHeader title="Shift schedules" />
                    <PanelBody className="grid gap-4">
                        <ul className="text-sm">
                            {schedules.map((row) => (
                                <li key={row.id}>
                                    {row.name}: {row.startsAt}–{row.endsAt}
                                    {row.crossesMidnight ? ' (overnight)' : ''}
                                </li>
                            ))}
                        </ul>
                        <Form
                            {...storeSchedule.form()}
                            className="grid gap-3 md:grid-cols-3"
                        >
                            <Field id="name" label="Name" error={errors.name}>
                                <Input id="name" name="name" required />
                            </Field>
                            <Field
                                id="starts_at"
                                label="Starts"
                                error={errors.starts_at}
                            >
                                <Input
                                    id="starts_at"
                                    name="starts_at"
                                    placeholder="06:00"
                                    required
                                />
                            </Field>
                            <Field
                                id="ends_at"
                                label="Ends"
                                error={errors.ends_at}
                            >
                                <Input
                                    id="ends_at"
                                    name="ends_at"
                                    placeholder="14:00"
                                    required
                                />
                            </Field>
                            <Button type="submit">Add schedule</Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}

            {section === 'prices' && (
                <Panel>
                    <PanelHeader title="Selling prices" />
                    <PanelBody className="grid gap-4">
                        <ul className="text-sm">
                            {prices.map((price) => (
                                <li key={price.product}>
                                    {price.product}: {money(price.priceMinor)}
                                    {price.currency ? ` ${price.currency}` : ''}
                                </li>
                            ))}
                        </ul>
                        <Form
                            {...storePrice.form()}
                            className="grid gap-3 md:grid-cols-2"
                        >
                            <Field id="fuel_product_id" label="Grade">
                                <Select
                                    id="fuel_product_id"
                                    name="fuel_product_id"
                                    options={products.map((product) => ({
                                        value: product.id,
                                        label: product.name,
                                    }))}
                                    value={priceProduct}
                                    onChange={(event) =>
                                        setPriceProduct(event.target.value)
                                    }
                                    required
                                />
                            </Field>
                            <Field
                                id="selling_price"
                                label="Price per litre"
                                error={errors.selling_price}
                            >
                                <Input
                                    id="selling_price"
                                    name="selling_price"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                            <Field
                                id="currency"
                                label="Currency"
                                error={errors.currency}
                                hint="This station only. Other stations keep their own prices."
                            >
                                <CurrencySelect
                                    id="currency"
                                    currencies={currencies}
                                    defaultValue={currency}
                                />
                            </Field>
                            {readNozzles.length > 0 && (
                                <div className="grid gap-2 md:col-span-2">
                                    <p className="text-sm text-muted-foreground">
                                        A shift is open. Read each pump of this
                                        grade now, so the litres sold before the
                                        change keep the old price. A pump left
                                        blank is estimated and flagged for the
                                        manager.
                                    </p>
                                    {readNozzles.map((nozzle, i) => (
                                        <Field
                                            key={nozzle.id}
                                            id={`reading_${nozzle.id}`}
                                            label={`${nozzle.code} meter now (last ${nozzle.lastLitres} L)`}
                                            error={
                                                i === 0
                                                    ? errors.readings
                                                    : undefined
                                            }
                                        >
                                            <input
                                                type="hidden"
                                                name={`readings[${i}][nozzle_id]`}
                                                value={nozzle.id}
                                            />
                                            <Input
                                                id={`reading_${nozzle.id}`}
                                                name={`readings[${i}][reading]`}
                                                inputMode="decimal"
                                            />
                                        </Field>
                                    ))}
                                </div>
                            )}
                            <Button type="submit">Save price</Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}

            {section === 'payments' && (
                <Panel>
                    <PanelHeader title="Payment methods" />
                    <PanelBody className="grid gap-3">
                        {methods.map((method) => (
                            <Form
                                key={method.id}
                                {...updatePayment.form(method.id)}
                                className="flex items-center gap-3"
                            >
                                <input
                                    type="hidden"
                                    name="active"
                                    value={method.active ? '0' : '1'}
                                />
                                <span className="flex-1 text-sm">
                                    {method.name} ({method.kind}) —{' '}
                                    {method.active ? 'on' : 'off'}
                                </span>
                                <Button
                                    type="submit"
                                    variant="outline"
                                    size="sm"
                                >
                                    {method.active ? 'Disable' : 'Enable'}
                                </Button>
                            </Form>
                        ))}
                    </PanelBody>
                </Panel>
            )}

            {section === 'tolerances' && tolerances && (
                <Panel>
                    <PanelHeader title="Tolerances" />
                    <PanelBody>
                        <p className="mb-3 text-sm text-muted-foreground">
                            A difference larger than both the litres and the
                            percentage becomes an exception someone has to
                            resolve. Smaller differences are still recorded and
                            shown. Only the owner or an organisation-wide
                            manager can change these; every change is kept in
                            the audit log.
                        </p>
                        <Form
                            {...saveTolerances.form()}
                            className="grid gap-3 md:grid-cols-2"
                        >
                            {(
                                [
                                    ['fuel_litres', 'Metered vs sold, litres'],
                                    ['fuel_percent', 'Metered vs sold, %'],
                                    [
                                        'meter_gap_litres',
                                        'Meter gap between shifts, litres',
                                    ],
                                    ['dip_litres', 'Tank dip, litres'],
                                    ['dip_percent', 'Tank dip, %'],
                                    ['delivery_litres', 'Delivery, litres'],
                                    ['delivery_percent', 'Delivery, %'],
                                    [
                                        'reversals_per_shift',
                                        'Sale cancellations per shift before flagging',
                                    ],
                                ] as const
                            ).map(([name, text]) => (
                                <Field
                                    key={name}
                                    id={name}
                                    label={text}
                                    error={errors[name]}
                                >
                                    <Input
                                        id={name}
                                        name={name}
                                        inputMode="decimal"
                                        defaultValue={String(tolerances[name])}
                                        disabled={!canTolerances}
                                        required
                                    />
                                </Field>
                            ))}
                            {currencies.map((row) => (
                                <Field
                                    key={row.code}
                                    id={`cash_${row.code}`}
                                    label={`Drawer difference allowed, ${row.code}`}
                                    error={errors[`cash.${row.code}`]}
                                >
                                    <Input
                                        id={`cash_${row.code}`}
                                        name={`cash[${row.code}]`}
                                        inputMode="decimal"
                                        placeholder="0"
                                        defaultValue={
                                            tolerances.cash[row.code] ?? ''
                                        }
                                        disabled={!canTolerances}
                                    />
                                </Field>
                            ))}
                            {currencies.map((row) => (
                                <Field
                                    key={row.code}
                                    id={`bag_${row.code}`}
                                    label={`Cash an attendant carries before handing in, ${row.code} (blank = no limit)`}
                                    error={errors[`bag.${row.code}`]}
                                >
                                    <Input
                                        id={`bag_${row.code}`}
                                        name={`bag[${row.code}]`}
                                        inputMode="decimal"
                                        placeholder="0"
                                        defaultValue={
                                            tolerances.bag?.[row.code] ?? ''
                                        }
                                        disabled={!canTolerances}
                                    />
                                </Field>
                            ))}
                            {canTolerances && (
                                <div>
                                    <Button type="submit">
                                        Save tolerances
                                    </Button>
                                </div>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}

            {section === 'documents' && branding && (
                <Panel>
                    <PanelHeader
                        title="Logo and details on documents"
                        description="Printed on every quotation, invoice and receipt, for all stations."
                    />
                    <PanelBody>
                        {!canBrand && (
                            <p className="mb-3 text-sm text-muted-foreground">
                                Only the owner or a company-wide manager changes
                                these.
                            </p>
                        )}
                        <Form
                            {...saveBranding.form()}
                            options={{ preserveScroll: true }}
                            className="grid gap-4 md:grid-cols-2"
                        >
                            {({ processing, errors: formErrors }) => (
                                <>
                                    <div className="grid gap-2 md:col-span-2">
                                        <span className="text-sm font-medium">
                                            Logo
                                        </span>
                                        <div className="flex flex-wrap items-center gap-4">
                                            <div className="flex h-24 w-56 items-center justify-center border bg-white p-2">
                                                {branding.logoUrl ||
                                                branding.businessLogoUrl ? (
                                                    <img
                                                        src={
                                                            branding.logoUrl ??
                                                            branding.businessLogoUrl ??
                                                            ''
                                                        }
                                                        alt="Current logo"
                                                        className="max-h-full max-w-full object-contain"
                                                    />
                                                ) : (
                                                    <span className="text-xs text-muted-foreground">
                                                        No logo yet
                                                    </span>
                                                )}
                                            </div>
                                            <div className="grid gap-1">
                                                <Input
                                                    id="logo"
                                                    name="logo"
                                                    type="file"
                                                    accept="image/png,image/jpeg,image/webp"
                                                    disabled={!canBrand}
                                                />
                                                <p className="text-xs text-muted-foreground">
                                                    PNG, JPG or WebP, up to 1
                                                    MB. A wide logo on a white
                                                    background prints best.
                                                </p>
                                                {!branding.logoUrl && (
                                                    <p className="max-w-sm text-xs text-muted-foreground">
                                                        {branding.businessLogoUrl
                                                            ? 'Showing your business logo from the workspace’s general settings. Upload one here only if petrol documents need a different logo.'
                                                            : 'No logo here: documents use your business logo once the owner sets it in the workspace’s general settings.'}
                                                    </p>
                                                )}
                                                {branding.logoUrl &&
                                                    canBrand && (
                                                        <label className="flex items-center gap-2 text-sm">
                                                            <input
                                                                type="checkbox"
                                                                name="remove_logo"
                                                                value="1"
                                                            />
                                                            Remove the logo
                                                        </label>
                                                    )}
                                                {formErrors.logo && (
                                                    <p className="text-sm text-destructive">
                                                        {formErrors.logo}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                    <Field
                                        id="address"
                                        label="Address"
                                        error={formErrors.address}
                                    >
                                        <textarea
                                            id="address"
                                            name="address"
                                            rows={3}
                                            disabled={!canBrand}
                                            defaultValue={
                                                branding.address ?? ''
                                            }
                                            className="w-full border border-input bg-card px-2 py-1 text-sm outline-none focus-visible:border-ring"
                                        />
                                    </Field>
                                    <div className="grid gap-3">
                                        <Field
                                            id="phone"
                                            label="Phone"
                                            error={formErrors.phone}
                                        >
                                            <Input
                                                id="phone"
                                                name="phone"
                                                disabled={!canBrand}
                                                defaultValue={
                                                    branding.phone ?? ''
                                                }
                                            />
                                        </Field>
                                        <Field
                                            id="email"
                                            label="Email"
                                            error={formErrors.email}
                                        >
                                            <Input
                                                id="email"
                                                name="email"
                                                type="email"
                                                disabled={!canBrand}
                                                defaultValue={
                                                    branding.email ?? ''
                                                }
                                            />
                                        </Field>
                                    </div>
                                    <Field
                                        id="tax_id"
                                        label="Tax ID (TIN)"
                                        error={formErrors.tax_id}
                                    >
                                        <Input
                                            id="tax_id"
                                            name="tax_id"
                                            disabled={!canBrand}
                                            defaultValue={branding.taxId ?? ''}
                                        />
                                    </Field>
                                    <Field
                                        id="document_footer"
                                        label="Footer"
                                        hint="E.g. bank details or “Thank you for your business”."
                                        error={formErrors.document_footer}
                                    >
                                        <textarea
                                            id="document_footer"
                                            name="document_footer"
                                            rows={2}
                                            disabled={!canBrand}
                                            defaultValue={branding.footer ?? ''}
                                            className="w-full border border-input bg-card px-2 py-1 text-sm outline-none focus-visible:border-ring"
                                        />
                                    </Field>
                                    {canBrand && (
                                        <div className="md:col-span-2">
                                            <Button
                                                type="submit"
                                                disabled={processing}
                                            >
                                                Save
                                            </Button>
                                        </div>
                                    )}
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}

            {section === 'access' && (
                <Panel>
                    <PanelHeader title="People and roles" />
                    <PanelBody>
                        <p className="text-sm">
                            Users, roles and who may work at this station are
                            managed in the workspace.
                        </p>
                        <Button asChild className="mt-3">
                            <a href={accessUrl}>Open members</a>
                        </Button>
                    </PanelBody>
                </Panel>
            )}

            {(section === 'station' || !sections.includes(section)) && (
                <Panel>
                    <PanelHeader title="Station" />
                    <PanelBody>
                        {current?.main && (
                            <p className="mb-3 text-sm text-muted-foreground">
                                This is the company’s main branch. It still runs
                                its own tanks, shifts and sales. Company
                                administrators change the designation from
                                Company overview.
                            </p>
                        )}
                        <Form
                            {...station.form()}
                            className="grid gap-3 md:grid-cols-2"
                        >
                            <Field id="code" label="Code" error={errors.code}>
                                <Input
                                    id="code"
                                    name="code"
                                    defaultValue={current?.code ?? ''}
                                    required
                                />
                            </Field>
                            <Field
                                id="collection_mode"
                                label="Who collects cash"
                            >
                                <Select
                                    id="collection_mode"
                                    name="collection_mode"
                                    defaultValue={
                                        current?.collectionMode ?? 'both'
                                    }
                                    options={[
                                        {
                                            value: 'attendant',
                                            label: 'Attendant',
                                        },
                                        { value: 'cashier', label: 'Cashier' },
                                        { value: 'both', label: 'Either' },
                                    ]}
                                />
                            </Field>
                            <Field
                                id="sales_entry"
                                label="Sales recorded"
                                hint="Bills only: attendants record only fuel billed to a customer. The meters give the rest, and it is counted as cash the attendant on the nozzle collected."
                                error={errors.sales_entry}
                            >
                                <Select
                                    id="sales_entry"
                                    name="sales_entry"
                                    defaultValue={
                                        current?.salesEntry ?? 'bills_only'
                                    }
                                    options={[
                                        {
                                            value: 'every_sale',
                                            label: 'Every sale',
                                        },
                                        {
                                            value: 'bills_only',
                                            label: 'Bills only (cash from the meters)',
                                        },
                                    ]}
                                />
                            </Field>
                            <Field
                                id="dispense_during_receiving"
                                label="Dispense during unloading"
                                hint="Leave this on only where the station procedure allows sales while a tanker is unloading. Sales during that interval are counted in the delivery check."
                            >
                                <input
                                    type="hidden"
                                    name="dispense_during_receiving"
                                    value="0"
                                />
                                <input
                                    id="dispense_during_receiving"
                                    name="dispense_during_receiving"
                                    type="checkbox"
                                    value="1"
                                    defaultChecked={
                                        current?.dispenseDuringReceiving ?? true
                                    }
                                    className="mt-2 size-4"
                                />
                            </Field>
                            <Field
                                id="water_alert_mm"
                                label="Water alert (mm)"
                                hint="A dip at or above this water depth holds dispensing until a supervisor clears the tank. Leave empty for no alert."
                                error={errors.water_alert_mm}
                            >
                                <Input
                                    id="water_alert_mm"
                                    name="water_alert_mm"
                                    type="number"
                                    min={1}
                                    max={5000}
                                    step={1}
                                    defaultValue={current?.waterAlertMm ?? ''}
                                />
                            </Field>
                            <Field
                                id="calibration_interval_days"
                                label="Calibration interval (days)"
                                hint="When a calibration has no next date, the next one is due this many days later. Leave empty to set it each time."
                                error={errors.calibration_interval_days}
                            >
                                <Input
                                    id="calibration_interval_days"
                                    name="calibration_interval_days"
                                    type="number"
                                    min={1}
                                    max={3650}
                                    step={1}
                                    defaultValue={
                                        current?.calibrationIntervalDays ?? ''
                                    }
                                />
                            </Field>
                            <Field
                                id="shared_pumps"
                                label="Shared pumps"
                                hint="More than one attendant can use a nozzle. Each sale names who dispensed it."
                            >
                                <input
                                    type="hidden"
                                    name="shared_pumps"
                                    value="0"
                                />
                                <input
                                    id="shared_pumps"
                                    name="shared_pumps"
                                    type="checkbox"
                                    value="1"
                                    defaultChecked={
                                        current?.sharedPumps ?? false
                                    }
                                    className="mt-2 size-4"
                                />
                            </Field>
                            <Field
                                id="low_stock_percent"
                                label="Low stock percent"
                            >
                                <Input
                                    id="low_stock_percent"
                                    name="low_stock_percent"
                                    type="number"
                                    defaultValue={
                                        current?.lowStockPercent ?? 15
                                    }
                                    required
                                />
                            </Field>
                            <Field id="hours" label="Hours">
                                <Input
                                    id="hours"
                                    name="hours"
                                    defaultValue={current?.hours ?? ''}
                                />
                            </Field>
                            <Field
                                id="notes"
                                label="Notes"
                                className="md:col-span-2"
                            >
                                <Input
                                    id="notes"
                                    name="notes"
                                    defaultValue={current?.notes ?? ''}
                                />
                            </Field>
                            <input
                                type="hidden"
                                name="operations_form"
                                value="1"
                            />
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    name="op_fuel"
                                    value="1"
                                    defaultChecked={
                                        current?.operations?.fuel ?? true
                                    }
                                />
                                Fuel
                            </label>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    name="op_service"
                                    value="1"
                                    defaultChecked={
                                        current?.operations?.service ?? true
                                    }
                                />
                                Service bay
                            </label>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    name="op_store"
                                    value="1"
                                    defaultChecked={
                                        current?.operations?.store ?? true
                                    }
                                />
                                Store
                            </label>
                            <label className="flex items-center gap-2 text-sm">
                                <input type="hidden" name="active" value="0" />
                                <input
                                    type="checkbox"
                                    name="active"
                                    value="1"
                                    defaultChecked={current?.active ?? true}
                                />
                                Active
                            </label>
                            <div className="md:col-span-2">
                                <Button type="submit">Save station</Button>
                            </div>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
        </>
    );
}
