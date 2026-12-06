import { Form, Head, Link } from '@inertiajs/react';
import { Pencil, Plus, Truck, User } from 'lucide-react';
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

type Vehicle = {
    id: string;
    name: string;
    plate: string;
    capacity: string | null;
    driver: { id: string; name: string } | null;
    active: boolean;
    notes: string | null;
    onTheRoad: number;
    scheduled: number;
    delivered: number;
    deliveredLitres: string;
};

type Props = {
    vehicles: Vehicle[];
    drivers: { id: string; name: string; driver: boolean }[];
};

const SELECT =
    'h-9 w-full rounded-md border border-input bg-white px-3 text-sm';

/** The station's tankers and trucks that take fuel to customers. */
export default function Fleet({ vehicles, drivers }: Props) {
    const [editing, setEditing] = useState<Vehicle | 'new' | null>(null);
    const active = vehicles.filter((v) => v.active);
    const vehicle = editing === 'new' ? null : editing;

    return (
        <>
            <Head title="Delivery vehicles" />
            <PageHeader
                title="Delivery vehicles"
                description="Tankers and trucks that deliver customers' fuel orders, with the driver who usually takes them."
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" asChild>
                            <Link href="/petrol/orders">Fuel orders</Link>
                        </Button>
                        <Button onClick={() => setEditing('new')}>
                            <Plus className="size-4" aria-hidden />
                            Add vehicle
                        </Button>
                    </div>
                }
            />

            <div className="grid gap-3 sm:grid-cols-3">
                <StatCard
                    label="In service"
                    value={active.length}
                    hint={`${vehicles.length - active.length} out of service`}
                    icon={Truck}
                    accent="blue"
                />
                <StatCard
                    label="On the road"
                    value={vehicles.reduce((n, v) => n + v.onTheRoad, 0)}
                    hint="Loaded, delivering"
                    icon={Truck}
                    accent="violet"
                />
                <StatCard
                    label="Delivered"
                    value={vehicles.reduce((n, v) => n + v.delivered, 0)}
                    hint="Orders, all time"
                    icon={Truck}
                    accent="emerald"
                />
            </div>

            <Panel className="mt-4">
                {vehicles.length === 0 ? (
                    <div className="p-4">
                        <EmptyState
                            icon={Truck}
                            title="No delivery vehicle yet"
                        >
                            <p className="text-sm text-muted-foreground">
                                Add the station's tanker or truck to schedule
                                deliveries.
                            </p>
                        </EmptyState>
                    </div>
                ) : (
                    <div className="grid gap-3 p-4 md:grid-cols-2 xl:grid-cols-3">
                        {vehicles.map((v) => (
                            <article
                                key={v.id}
                                className={cn(
                                    'flex flex-col rounded-xl border bg-card p-4 shadow-sm',
                                    !v.active && 'bg-slate-50',
                                )}
                            >
                                <div className="flex items-start gap-3">
                                    <span
                                        aria-hidden
                                        className={cn(
                                            'flex size-10 items-center justify-center rounded-lg',
                                            v.active
                                                ? 'bg-blue-50 text-blue-700'
                                                : 'bg-slate-200 text-slate-500',
                                        )}
                                    >
                                        <Truck className="size-5" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate font-semibold">
                                            {v.name}
                                        </p>
                                        <p className="text-sm text-muted-foreground">
                                            {v.plate}
                                            {v.capacity
                                                ? ` · ${v.capacity} L`
                                                : ''}
                                        </p>
                                    </div>
                                    {!v.active && (
                                        <span className="rounded-full bg-slate-200 px-2 py-0.5 text-xs text-slate-600">
                                            Out of service
                                        </span>
                                    )}
                                </div>
                                <p className="mt-3 flex items-center gap-2 text-sm text-slate-700">
                                    <User
                                        className="size-4 text-slate-400"
                                        aria-hidden
                                    />
                                    {v.driver?.name ?? 'No usual driver'}
                                </p>
                                <dl className="mt-3 grid grid-cols-3 gap-2 text-center">
                                    {[
                                        ['Scheduled', v.scheduled],
                                        ['On road', v.onTheRoad],
                                        ['Delivered', v.delivered],
                                    ].map(([label, n]) => (
                                        <div
                                            key={label}
                                            className="rounded-lg bg-slate-50 px-2 py-1.5"
                                        >
                                            <dt className="text-[11px] text-slate-500">
                                                {label}
                                            </dt>
                                            <dd className="font-semibold tabular-nums">
                                                {n}
                                            </dd>
                                        </div>
                                    ))}
                                </dl>
                                <p className="mt-2 text-xs text-muted-foreground">
                                    {v.deliveredLitres} L delivered
                                    {v.notes ? ` · ${v.notes}` : ''}
                                </p>
                                <div className="mt-3 border-t pt-3">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => setEditing(v)}
                                    >
                                        <Pencil
                                            className="size-4"
                                            aria-hidden
                                        />
                                        Edit
                                    </Button>
                                </div>
                            </article>
                        ))}
                    </div>
                )}
            </Panel>

            <AppDialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
                icon={Truck}
                title={vehicle ? `Edit ${vehicle.name}` : 'Add a vehicle'}
                description="Drivers come from the station's staff. Add a staff member with the Driver position to see them first."
                maxWidth="xl"
            >
                {editing !== null && (
                    <Form
                        action={
                            vehicle
                                ? `/petrol/fleet/${vehicle.id}`
                                : '/petrol/fleet'
                        }
                        method={vehicle ? 'put' : 'post'}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setEditing(null)}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="vehicle_name"
                                    label="Name"
                                    error={errors.name}
                                >
                                    <Input
                                        id="vehicle_name"
                                        name="name"
                                        defaultValue={vehicle?.name}
                                        placeholder="Tanker 1"
                                        required
                                    />
                                </Field>
                                <Field
                                    id="vehicle_plate"
                                    label="Plate"
                                    error={errors.plate}
                                >
                                    <Input
                                        id="vehicle_plate"
                                        name="plate"
                                        defaultValue={vehicle?.plate}
                                        required
                                    />
                                </Field>
                                <Field
                                    id="vehicle_capacity"
                                    label="Carries (litres)"
                                    hint="Orders above this are refused."
                                    error={errors.capacity}
                                >
                                    <Input
                                        id="vehicle_capacity"
                                        name="capacity"
                                        inputMode="decimal"
                                        defaultValue={vehicle?.capacity ?? ''}
                                    />
                                </Field>
                                <Field
                                    id="vehicle_driver"
                                    label="Usual driver"
                                    error={errors.driver_id}
                                >
                                    <select
                                        id="vehicle_driver"
                                        name="driver_id"
                                        defaultValue={vehicle?.driver?.id ?? ''}
                                        className={SELECT}
                                    >
                                        <option value="">None</option>
                                        {drivers.map((d) => (
                                            <option key={d.id} value={d.id}>
                                                {d.name}
                                                {d.driver ? ' (driver)' : ''}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <Field
                                    id="vehicle_notes"
                                    label="Notes"
                                    error={errors.notes}
                                    className="sm:col-span-2"
                                >
                                    <Input
                                        id="vehicle_notes"
                                        name="notes"
                                        defaultValue={vehicle?.notes ?? ''}
                                    />
                                </Field>
                                <label className="flex items-center gap-2 text-sm sm:col-span-2">
                                    <input
                                        type="hidden"
                                        name="active"
                                        value="0"
                                    />
                                    <input
                                        type="checkbox"
                                        name="active"
                                        value="1"
                                        defaultChecked={vehicle?.active ?? true}
                                        className="size-4"
                                    />
                                    In service
                                </label>
                                <div className="flex justify-end gap-2 border-t pt-4 sm:col-span-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setEditing(null)}
                                    >
                                        Back
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {vehicle ? 'Save' : 'Add vehicle'}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>
        </>
    );
}
