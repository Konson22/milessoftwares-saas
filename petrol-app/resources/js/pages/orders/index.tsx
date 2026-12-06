import { Form, Head, Link } from '@inertiajs/react';
import {
    Ban,
    Banknote,
    CalendarClock,
    CheckCheck,
    Fuel,
    MapPin,
    Phone,
    Plus,
    Truck,
    User,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { AppDialog } from '@/components/dialogs';
import { Field } from '@/components/field';
import { RowActions, type RowAction } from '@/components/row-actions';
import { formatMoney, toMajor } from '@/lib/money';

type Order = {
    id: string;
    number: string;
    status: string;
    customer: { id: string; name: string; phone: string | null };
    product: string | null;
    productId: string;
    litres: string;
    loadedLitres: string | null;
    address: string;
    contactPhone: string | null;
    wantedAt: string | null;
    scheduledFor: string | null;
    payment: 'account' | 'on_delivery';
    vehicle: { id: string; name: string; plate: string } | null;
    driver: { id: string; name: string } | null;
    sale: { id: string; number: string; status: string } | null;
    totalMinor: number | null;
    currency: string;
    paidMinor: number;
    dueMinor: number;
    deliveredAt: string | null;
    receivedBy: string | null;
    deliveryNote: string | null;
    notes: string | null;
    cancelReason: string | null;
    createdAt: string | null;
};

type Props = {
    status: string;
    counts: Record<string, number>;
    orders: Order[];
    customers: { id: string; name: string; phone: string | null }[];
    products: {
        id: string;
        name: string;
        price: { minor: number; currency: string } | null;
    }[];
    vehicles: {
        id: string;
        name: string;
        plate: string;
        capacity: string | null;
        driverId: string | null;
    }[];
    drivers: { id: string; name: string; driver: boolean }[];
    nozzles: {
        id: string;
        code: string;
        productId: string;
        attendant: string | null;
    }[];
    shiftOpen: boolean;
    canCreate: boolean;
    canDispatch: boolean;
    canCollect: boolean;
    canFleet: boolean;
};

type Dialog =
    | { kind: 'new' }
    | {
          kind: 'schedule' | 'load' | 'deliver' | 'collect' | 'cancel';
          order: Order;
      };

const SELECT =
    'h-9 w-full rounded-md border border-input bg-white px-3 text-sm';

const TONES = {
    success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    info: 'bg-blue-50 text-blue-700 ring-blue-200',
    warning: 'bg-amber-50 text-amber-800 ring-amber-200',
    violet: 'bg-violet-50 text-violet-700 ring-violet-200',
    neutral: 'bg-slate-100 text-slate-600 ring-slate-200',
} as const;
const DOTS = {
    success: 'bg-emerald-500',
    info: 'bg-blue-500',
    warning: 'bg-amber-500',
    violet: 'bg-violet-500',
    neutral: 'bg-slate-400',
} as const;
type Tone = keyof typeof TONES;

function Pill({ tone, children }: { tone: Tone; children: ReactNode }) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
                TONES[tone],
            )}
        >
            <span
                aria-hidden
                className={cn('size-1.5 rounded-full', DOTS[tone])}
            />
            {children}
        </span>
    );
}

const STATUS: Record<string, { label: string; tone: Tone; bar: string }> = {
    requested: { label: 'New', tone: 'warning', bar: 'bg-amber-500' },
    scheduled: { label: 'Scheduled', tone: 'info', bar: 'bg-blue-600' },
    loaded: { label: 'On the road', tone: 'violet', bar: 'bg-violet-600' },
    delivered: { label: 'Delivered', tone: 'success', bar: 'bg-emerald-600' },
    cancelled: { label: 'Cancelled', tone: 'neutral', bar: 'bg-slate-400' },
};

const TABS: { key: string; label: string }[] = [
    { key: 'open', label: 'Open' },
    { key: 'requested', label: 'New' },
    { key: 'scheduled', label: 'Scheduled' },
    { key: 'loaded', label: 'On the road' },
    { key: 'delivered', label: 'Delivered' },
    { key: 'cancelled', label: 'Cancelled' },
    { key: 'all', label: 'All' },
];

const when = (iso: string | null) =>
    iso
        ? new Date(iso).toLocaleString([], {
              day: '2-digit',
              month: 'short',
              hour: '2-digit',
              minute: '2-digit',
          })
        : null;

/** For a datetime-local input: "2026-12-08T09:30". */
const local = (iso: string | null) => {
    const date = iso ? new Date(iso) : new Date();
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
};

/**
 * Fuel delivered to customers: take the order, send a vehicle and a
 * driver, load it at a pump (the sale, billed to the customer), deliver,
 * and take the cash on delivery into the drawer.
 */
export default function Orders(props: Props) {
    const { orders, counts, status, canCreate, canDispatch, canCollect } =
        props;
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const close = () => setDialog(null);

    const due = orders.reduce<Record<string, number>>((acc, o) => {
        if (o.dueMinor > 0) {
            acc[o.currency] = (acc[o.currency] ?? 0) + o.dueMinor;
        }
        return acc;
    }, {});
    const dueText =
        Object.entries(due)
            .map(([code, minor]) => formatMoney(minor, code))
            .join(' · ') || '—';

    const actionsFor = (o: Order): RowAction[] => [
        ...(canDispatch &&
        (o.status === 'requested' || o.status === 'scheduled')
            ? [
                  {
                      label:
                          o.status === 'requested'
                              ? 'Schedule'
                              : 'Change vehicle',
                      icon: CalendarClock,
                      onSelect: () => setDialog({ kind: 'schedule', order: o }),
                  },
              ]
            : []),
        ...(canDispatch && o.status === 'scheduled'
            ? [
                  {
                      label: 'Load at pump',
                      icon: Fuel,
                      onSelect: () => setDialog({ kind: 'load', order: o }),
                  },
              ]
            : []),
        ...((canDispatch || canCollect) && o.status === 'loaded'
            ? [
                  {
                      label: 'Delivered',
                      icon: CheckCheck,
                      onSelect: () => setDialog({ kind: 'deliver', order: o }),
                  },
              ]
            : []),
        ...(canCollect && o.dueMinor > 0
            ? [
                  {
                      label: 'Receive cash',
                      icon: Banknote,
                      onSelect: () => setDialog({ kind: 'collect', order: o }),
                  },
              ]
            : []),
        ...(canCreate && (o.status === 'requested' || o.status === 'scheduled')
            ? [
                  {
                      label: 'Cancel order',
                      icon: Ban,
                      tone: 'danger' as const,
                      onSelect: () => setDialog({ kind: 'cancel', order: o }),
                  },
              ]
            : []),
    ];

    return (
        <>
            <Head title="Fuel orders" />
            <PageHeader
                title="Fuel orders"
                description="Fuel delivered to customers. Loading at a pump is the sale, billed to the customer; cash paid on delivery goes into the drawer."
                actions={
                    <div className="flex flex-wrap gap-2">
                        {props.canFleet && (
                            <Button variant="outline" asChild>
                                <Link href="/petrol/fleet">
                                    <Truck className="size-4" aria-hidden />
                                    Vehicles
                                </Link>
                            </Button>
                        )}
                        {canCreate && (
                            <Button onClick={() => setDialog({ kind: 'new' })}>
                                <Plus className="size-4" aria-hidden />
                                New order
                            </Button>
                        )}
                    </div>
                }
            />

            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="New"
                    value={counts.requested ?? 0}
                    hint="Waiting for a vehicle"
                    icon={CalendarClock}
                    accent={(counts.requested ?? 0) > 0 ? 'amber' : 'slate'}
                />
                <StatCard
                    label="Scheduled"
                    value={counts.scheduled ?? 0}
                    hint="To load at a pump"
                    icon={Fuel}
                    accent="blue"
                />
                <StatCard
                    label="On the road"
                    value={counts.loaded ?? 0}
                    hint="Loaded, not yet delivered"
                    icon={Truck}
                    accent="violet"
                />
                <StatCard
                    label="Cash due on delivery"
                    value={dueText}
                    hint="Shown orders, still to hand in"
                    icon={Banknote}
                    accent={Object.keys(due).length > 0 ? 'amber' : 'slate'}
                />
            </div>

            <Panel className="mt-4">
                <div className="overflow-x-auto border-b">
                    <nav
                        className="flex min-w-max gap-1 px-3"
                        aria-label="Orders"
                    >
                        {TABS.map((tab) => (
                            <Link
                                key={tab.key}
                                href={`/petrol/orders?status=${tab.key}`}
                                preserveScroll
                                className={cn(
                                    '-mb-px flex items-center gap-2 border-b-2 px-3 py-3 text-sm font-medium whitespace-nowrap',
                                    status === tab.key
                                        ? 'border-primary text-primary'
                                        : 'border-transparent text-slate-600 hover:text-slate-900',
                                )}
                            >
                                {tab.label}
                                {(counts[tab.key] ?? 0) > 0 && (
                                    <span className="rounded-full bg-slate-100 px-1.5 text-xs text-slate-600">
                                        {counts[tab.key]}
                                    </span>
                                )}
                            </Link>
                        ))}
                    </nav>
                </div>

                {orders.length === 0 ? (
                    <div className="p-4">
                        <EmptyState icon={Truck} title="No orders here">
                            <p className="text-sm text-muted-foreground">
                                {canCreate
                                    ? 'Take an order when a customer asks for fuel to be delivered.'
                                    : 'Orders show here once they are taken.'}
                            </p>
                        </EmptyState>
                    </div>
                ) : (
                    <div className="grid gap-3 p-4 lg:grid-cols-2">
                        {orders.map((o) => {
                            const s = STATUS[o.status] ?? STATUS.cancelled;
                            const actions = actionsFor(o);
                            return (
                                <article
                                    key={o.id}
                                    className="flex flex-col overflow-hidden rounded-xl border bg-card shadow-sm"
                                >
                                    <div
                                        aria-hidden
                                        className={cn('h-1', s.bar)}
                                    />
                                    <div className="flex items-start gap-3 px-4 pt-4">
                                        <div className="min-w-0 flex-1">
                                            <p className="text-xs text-muted-foreground">
                                                {o.number}
                                                {o.createdAt
                                                    ? ` · ${when(o.createdAt)}`
                                                    : ''}
                                            </p>
                                            <p className="mt-0.5 truncate text-base font-semibold">
                                                {o.customer.name}
                                            </p>
                                        </div>
                                        <Pill tone={s.tone}>{s.label}</Pill>
                                    </div>
                                    <div className="grid grid-cols-2 gap-2 px-4 pt-3">
                                        <div className="rounded-lg bg-slate-50 px-3 py-2">
                                            <p className="text-[11px] font-medium tracking-wide text-slate-500 uppercase">
                                                {o.product ?? 'Fuel'}
                                            </p>
                                            <p className="font-semibold tabular-nums">
                                                {o.loadedLitres ?? o.litres} L
                                                {o.loadedLitres &&
                                                    o.loadedLitres !==
                                                        o.litres && (
                                                        <span className="ml-1 text-xs font-normal text-muted-foreground">
                                                            of {o.litres}
                                                        </span>
                                                    )}
                                            </p>
                                        </div>
                                        <div className="rounded-lg bg-slate-50 px-3 py-2">
                                            <p className="text-[11px] font-medium tracking-wide text-slate-500 uppercase">
                                                {o.payment === 'account'
                                                    ? 'On account'
                                                    : 'Cash on delivery'}
                                            </p>
                                            <p className="font-semibold tabular-nums">
                                                {o.totalMinor === null
                                                    ? '—'
                                                    : formatMoney(
                                                          o.totalMinor,
                                                          o.currency,
                                                      )}
                                            </p>
                                            {o.dueMinor > 0 && (
                                                <p className="text-xs text-amber-700">
                                                    {formatMoney(
                                                        o.dueMinor,
                                                        o.currency,
                                                    )}{' '}
                                                    to collect
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                    <ul className="grid gap-1.5 px-4 py-3 text-sm text-slate-700">
                                        <li className="flex gap-2">
                                            <MapPin
                                                className="mt-0.5 size-4 shrink-0 text-slate-400"
                                                aria-hidden
                                            />
                                            {o.address}
                                        </li>
                                        {(o.contactPhone ??
                                            o.customer.phone) && (
                                            <li className="flex gap-2">
                                                <Phone
                                                    className="mt-0.5 size-4 shrink-0 text-slate-400"
                                                    aria-hidden
                                                />
                                                {o.contactPhone ??
                                                    o.customer.phone}
                                            </li>
                                        )}
                                        <li className="flex gap-2">
                                            <CalendarClock
                                                className="mt-0.5 size-4 shrink-0 text-slate-400"
                                                aria-hidden
                                            />
                                            {o.deliveredAt
                                                ? `Delivered ${when(o.deliveredAt)}${o.receivedBy ? ` to ${o.receivedBy}` : ''}`
                                                : o.scheduledFor
                                                  ? `Planned ${when(o.scheduledFor)}`
                                                  : o.wantedAt
                                                    ? `Wanted ${when(o.wantedAt)}`
                                                    : 'As soon as possible'}
                                        </li>
                                        {(o.vehicle || o.driver) && (
                                            <li className="flex gap-2">
                                                <Truck
                                                    className="mt-0.5 size-4 shrink-0 text-slate-400"
                                                    aria-hidden
                                                />
                                                {o.vehicle
                                                    ? `${o.vehicle.name} (${o.vehicle.plate})`
                                                    : ''}
                                                {o.driver ? (
                                                    <span className="inline-flex items-center gap-1">
                                                        <User
                                                            className="size-3.5 text-slate-400"
                                                            aria-hidden
                                                        />
                                                        {o.driver.name}
                                                    </span>
                                                ) : null}
                                            </li>
                                        )}
                                        {o.sale && (
                                            <li className="text-xs text-muted-foreground">
                                                Sale{' '}
                                                <Link
                                                    href={`/petrol/sales/${o.sale.id}`}
                                                    className="font-medium text-primary hover:underline"
                                                >
                                                    {o.sale.number}
                                                </Link>
                                                {o.sale.status === 'voided'
                                                    ? ' (voided)'
                                                    : ''}
                                            </li>
                                        )}
                                        {o.notes && (
                                            <li className="text-xs text-muted-foreground">
                                                {o.notes}
                                            </li>
                                        )}
                                        {o.cancelReason && (
                                            <li className="text-xs text-red-700">
                                                Cancelled: {o.cancelReason}
                                            </li>
                                        )}
                                    </ul>
                                    {actions.length > 0 && (
                                        <div className="mt-auto border-t bg-slate-50 px-3 py-2.5">
                                            <RowActions
                                                actions={actions}
                                                inline={2}
                                                label={o.number}
                                                stretch
                                            />
                                        </div>
                                    )}
                                </article>
                            );
                        })}
                    </div>
                )}
            </Panel>

            <OrderDialogs dialog={dialog} onClose={close} props={props} />
        </>
    );
}

function OrderDialogs({
    dialog,
    onClose,
    props,
}: {
    dialog: Dialog | null;
    onClose: () => void;
    props: Props;
}) {
    const onOpenChange = (next: boolean) => !next && onClose();
    const order = dialog && 'order' in dialog ? dialog.order : null;
    const [vehicleId, setVehicleId] = useState<string>('');

    const footer = (label: string, processing: boolean, danger = false) => (
        <div className="flex justify-end gap-2 border-t pt-4 sm:col-span-2">
            <Button type="button" variant="outline" onClick={onClose}>
                Back
            </Button>
            <Button
                type="submit"
                disabled={processing}
                variant={danger ? 'destructive' : 'default'}
            >
                {label}
            </Button>
        </div>
    );

    const form = (
        kind: Dialog['kind'],
        action: string,
        title: string,
        icon: typeof Plus,
        description: ReactNode,
        submit: string,
        body: (errors: Record<string, string | undefined>) => ReactNode,
        danger = false,
    ) => (
        <AppDialog
            open={dialog?.kind === kind}
            onOpenChange={onOpenChange}
            icon={icon}
            tone={danger ? 'danger' : 'default'}
            title={title}
            description={description}
            maxWidth="xl"
        >
            {dialog?.kind === kind && (
                <Form
                    action={action}
                    method="post"
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    className="grid gap-4 sm:grid-cols-2"
                >
                    {({ errors, processing }) => (
                        <>
                            {body(errors)}
                            {errors.order && (
                                <p className="text-sm text-destructive sm:col-span-2">
                                    {errors.order}
                                </p>
                            )}
                            {footer(submit, processing, danger)}
                        </>
                    )}
                </Form>
            )}
        </AppDialog>
    );

    const nozzles = order
        ? props.nozzles.filter((n) => n.productId === order.productId)
        : [];
    const scheduledVehicle =
        order && props.vehicles.find((v) => v.id === order.vehicle?.id);

    return (
        <>
            {form(
                'new',
                '/petrol/orders',
                'New fuel order',
                Plus,
                'The customer, the fuel, where to bring it and how they pay.',
                'Take order',
                (errors) => (
                    <>
                        <Field
                            id="customer_id"
                            label="Customer"
                            hint="Not on the list? Add them under Customers first."
                            error={errors.customer_id}
                            className="sm:col-span-2"
                        >
                            <select
                                id="customer_id"
                                name="customer_id"
                                required
                                className={SELECT}
                            >
                                <option value="">Choose a customer</option>
                                {props.customers.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                        {c.phone ? ` · ${c.phone}` : ''}
                                    </option>
                                ))}
                            </select>
                        </Field>
                        <Field
                            id="fuel_product_id"
                            label="Fuel"
                            error={errors.fuel_product_id}
                        >
                            <select
                                id="fuel_product_id"
                                name="fuel_product_id"
                                required
                                className={SELECT}
                            >
                                {props.products.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                        {p.price
                                            ? ` · ${formatMoney(p.price.minor, p.price.currency)} / L`
                                            : ''}
                                    </option>
                                ))}
                            </select>
                        </Field>
                        <Field
                            id="order_litres"
                            label="Litres"
                            error={errors.litres}
                        >
                            <Input
                                id="order_litres"
                                name="litres"
                                inputMode="decimal"
                                required
                            />
                        </Field>
                        <Field
                            id="address"
                            label="Deliver to"
                            error={errors.address}
                            className="sm:col-span-2"
                        >
                            <Input
                                id="address"
                                name="address"
                                placeholder="Site, street, landmark"
                                required
                            />
                        </Field>
                        <Field
                            id="contact_phone"
                            label="Phone on site"
                            error={errors.contact_phone}
                        >
                            <Input
                                id="contact_phone"
                                name="contact_phone"
                                inputMode="tel"
                            />
                        </Field>
                        <Field
                            id="wanted_at"
                            label="Wanted"
                            hint="Blank: as soon as possible."
                            error={errors.wanted_at}
                        >
                            <Input
                                id="wanted_at"
                                name="wanted_at"
                                type="datetime-local"
                            />
                        </Field>
                        <Field
                            id="payment"
                            label="Payment"
                            error={errors.payment}
                        >
                            <select
                                id="payment"
                                name="payment"
                                className={SELECT}
                            >
                                <option value="account">
                                    On the customer's account
                                </option>
                                <option value="on_delivery">
                                    Cash on delivery
                                </option>
                            </select>
                        </Field>
                        <Field id="notes" label="Notes" error={errors.notes}>
                            <Input id="notes" name="notes" />
                        </Field>
                    </>
                ),
            )}

            {order &&
                form(
                    'schedule',
                    `/petrol/orders/${order.id}/schedule`,
                    'Schedule the delivery',
                    CalendarClock,
                    `${order.number} · ${order.customer.name} · ${order.litres} L ${order.product ?? ''}`,
                    'Schedule',
                    (errors) =>
                        props.vehicles.length === 0 ? (
                            <p className="text-sm text-muted-foreground sm:col-span-2">
                                No delivery vehicle yet.{' '}
                                {props.canFleet ? (
                                    <Link
                                        href="/petrol/fleet"
                                        className="font-medium text-primary hover:underline"
                                    >
                                        Add one
                                    </Link>
                                ) : (
                                    'Ask the manager to add one.'
                                )}
                            </p>
                        ) : (
                            <>
                                <Field
                                    id="vehicle_id"
                                    label="Vehicle"
                                    error={errors.vehicle_id}
                                >
                                    <select
                                        id="vehicle_id"
                                        name="vehicle_id"
                                        required
                                        defaultValue={order.vehicle?.id ?? ''}
                                        onChange={(e) =>
                                            setVehicleId(e.target.value)
                                        }
                                        className={SELECT}
                                    >
                                        <option value="">Choose</option>
                                        {props.vehicles.map((v) => (
                                            <option key={v.id} value={v.id}>
                                                {v.name} · {v.plate}
                                                {v.capacity
                                                    ? ` · ${v.capacity} L`
                                                    : ''}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <Field
                                    id="driver_id"
                                    label="Driver"
                                    error={errors.driver_id}
                                >
                                    <select
                                        key={vehicleId}
                                        id="driver_id"
                                        name="driver_id"
                                        required
                                        defaultValue={
                                            order.driver?.id ??
                                            props.vehicles.find(
                                                (v) => v.id === vehicleId,
                                            )?.driverId ??
                                            ''
                                        }
                                        className={SELECT}
                                    >
                                        <option value="">Choose</option>
                                        {props.drivers.map((d) => (
                                            <option key={d.id} value={d.id}>
                                                {d.name}
                                                {d.driver ? ' (driver)' : ''}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <Field
                                    id="scheduled_for"
                                    label="Leaves at"
                                    error={errors.scheduled_for}
                                    className="sm:col-span-2"
                                >
                                    <Input
                                        id="scheduled_for"
                                        name="scheduled_for"
                                        type="datetime-local"
                                        defaultValue={local(
                                            order.scheduledFor ??
                                                order.wantedAt,
                                        )}
                                    />
                                </Field>
                            </>
                        ),
                )}

            {order &&
                form(
                    'load',
                    `/petrol/orders/${order.id}/load`,
                    'Load at the pump',
                    Fuel,
                    `${order.number}: the litres put in ${order.vehicle?.name ?? 'the vehicle'} are recorded as a sale on that nozzle and billed to ${order.customer.name}.`,
                    'Record loading',
                    (errors) =>
                        !props.shiftOpen ? (
                            <p className="text-sm text-amber-800 sm:col-span-2">
                                Open a shift first: loading is a sale on the
                                shift.
                            </p>
                        ) : (
                            <>
                                <Field
                                    id="nozzle_id"
                                    label="Nozzle"
                                    error={errors.nozzle_id}
                                >
                                    <select
                                        id="nozzle_id"
                                        name="nozzle_id"
                                        required
                                        className={SELECT}
                                    >
                                        {nozzles.map((n) => (
                                            <option key={n.id} value={n.id}>
                                                {n.code}
                                                {n.attendant
                                                    ? ` · ${n.attendant}`
                                                    : ' · nobody on it'}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <Field
                                    id="load_litres"
                                    label="Litres loaded"
                                    hint={
                                        scheduledVehicle?.capacity
                                            ? `Ordered ${order.litres} L · vehicle holds ${scheduledVehicle.capacity} L`
                                            : `Ordered ${order.litres} L`
                                    }
                                    error={errors.litres}
                                >
                                    <Input
                                        id="load_litres"
                                        name="litres"
                                        inputMode="decimal"
                                        defaultValue={order.litres}
                                        required
                                    />
                                </Field>
                                {errors.payments && (
                                    <p className="text-sm text-destructive sm:col-span-2">
                                        {errors.payments}
                                    </p>
                                )}
                                {errors.attendant_id && (
                                    <p className="text-sm text-destructive sm:col-span-2">
                                        {errors.attendant_id}
                                    </p>
                                )}
                            </>
                        ),
                )}

            {order &&
                form(
                    'deliver',
                    `/petrol/orders/${order.id}/deliver`,
                    'Delivered',
                    CheckCheck,
                    `${order.number} · ${order.loadedLitres ?? order.litres} L to ${order.customer.name}`,
                    'Mark delivered',
                    (errors) => (
                        <>
                            <Field
                                id="received_by"
                                label="Received by"
                                error={errors.received_by}
                            >
                                <Input id="received_by" name="received_by" />
                            </Field>
                            <Field
                                id="delivery_note"
                                label="Note"
                                error={errors.delivery_note}
                            >
                                <Input
                                    id="delivery_note"
                                    name="delivery_note"
                                />
                            </Field>
                        </>
                    ),
                )}

            {order &&
                form(
                    'collect',
                    `/petrol/orders/${order.id}/collect`,
                    'Receive the cash',
                    Banknote,
                    `${order.number}: the cash the driver brought back from ${order.customer.name}. It goes into the drawer and off the customer's account.`,
                    'Receive cash',
                    (errors) => (
                        <Field
                            id="collect_amount"
                            label={`Amount (${order.currency})`}
                            hint={`Due ${formatMoney(order.dueMinor, order.currency)}`}
                            error={errors.amount}
                            className="sm:col-span-2"
                        >
                            <Input
                                id="collect_amount"
                                name="amount"
                                inputMode="decimal"
                                defaultValue={toMajor(
                                    order.dueMinor,
                                    order.currency,
                                )}
                                required
                            />
                        </Field>
                    ),
                )}

            {order &&
                form(
                    'cancel',
                    `/petrol/orders/${order.id}/cancel`,
                    'Cancel the order',
                    Ban,
                    `${order.number} · ${order.customer.name}. Nothing was loaded, so nothing is billed.`,
                    'Cancel order',
                    (errors) => (
                        <Field
                            id="reason"
                            label="Why"
                            error={errors.reason}
                            className="sm:col-span-2"
                        >
                            <Input id="reason" name="reason" required />
                        </Field>
                    ),
                    true,
                )}
        </>
    );
}
