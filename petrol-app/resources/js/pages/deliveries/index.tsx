import { Form, Head, usePage } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Field } from '@/components/field';

type Receipt = {
    id: string;
    number: string;
    supplier: string;
    tank: string;
    status: string;
    declared: string;
    accepted: string | null;
    before: string | null;
    after: string | null;
    dispensed: string | null;
    expected: string | null;
    variance: string | null;
    reconciliation: string | null;
    received: string | null;
    deliveryNote: string | null;
    overrideReason: string | null;
    unmeasuredReason: string | null;
    approvalNote: string | null;
    rejectionReason: string | null;
    open: boolean;
    ready: boolean;
};

export default function Deliveries({
    receipts,
    tanks,
    suppliers,
    canRecord,
    canApprove,
}: {
    receipts: Receipt[];
    tanks: { id: string; code: string; name: string }[];
    suppliers: { id: string; name: string }[];
    canRecord: boolean;
    canApprove: boolean;
}) {
    const { errors } = usePage().props;

    return (
        <>
            <Head title="Deliveries" />
            <PageHeader
                title="Fuel deliveries"
                description="Dip before, dip after, then a second person approves. The supplier quantity is kept for comparison; stock increases only by the approved quantity. Sales during unloading are taken into account. The person who received or measured cannot approve."
            />
            {canRecord && (
                <Panel className="mb-4">
                    <PanelHeader title="Start unloading" />
                    <PanelBody>
                        <Form
                            action="/petrol/deliveries"
                            method="post"
                            className="grid gap-3 md:grid-cols-2"
                        >
                            <Field
                                id="supplier_id"
                                label="Supplier"
                                error={errors.supplier_id}
                            >
                                <select
                                    id="supplier_id"
                                    name="supplier_id"
                                    className="w-full rounded-md border px-3 py-2 text-sm"
                                    required
                                >
                                    {suppliers.map((row) => (
                                        <option key={row.id} value={row.id}>
                                            {row.name}
                                        </option>
                                    ))}
                                </select>
                            </Field>
                            <Field
                                id="tank_id"
                                label="Tank"
                                error={errors.tank_id}
                            >
                                <select
                                    id="tank_id"
                                    name="tank_id"
                                    className="w-full rounded-md border px-3 py-2 text-sm"
                                    required
                                >
                                    {tanks.map((row) => (
                                        <option key={row.id} value={row.id}>
                                            {row.code} {row.name}
                                        </option>
                                    ))}
                                </select>
                            </Field>
                            <Field
                                id="declared"
                                label="Declared litres"
                                error={errors.declared}
                            >
                                <Input
                                    id="declared"
                                    name="declared"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                            <Field
                                id="before"
                                label="Tank before (litres)"
                                error={errors.before}
                            >
                                <Input
                                    id="before"
                                    name="before"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                            <Field
                                id="unit_cost"
                                label="Cost per litre"
                                error={errors.unit_cost}
                            >
                                <Input
                                    id="unit_cost"
                                    name="unit_cost"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                            <Field
                                id="supplier_reference"
                                label="Delivery reference"
                            >
                                <Input
                                    id="supplier_reference"
                                    name="supplier_reference"
                                />
                            </Field>
                            <Button type="submit">Start</Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                <PanelHeader title="Deliveries" />
                <PanelBody className="grid gap-4 text-sm">
                    {receipts.map((row) => (
                        <div key={row.id} className="border-b pb-3">
                            <p>
                                {row.number} · {row.supplier} · {row.tank} ·{' '}
                                {row.status}
                                {row.reconciliation
                                    ? ` · ${row.reconciliation}`
                                    : ''}
                            </p>
                            <p>
                                Declared {row.declared} L
                                {row.accepted
                                    ? ` · accepted ${row.accepted} L`
                                    : ''}
                                {row.dispensed
                                    ? ` · dispensed during unloading ${row.dispensed} L`
                                    : ''}
                                {row.expected
                                    ? ` · expected ${row.expected} L`
                                    : ''}
                                {row.variance
                                    ? ` · difference ${row.variance} L`
                                    : ''}
                            </p>
                            {row.received && (
                                <p>Measured into the tank {row.received} L</p>
                            )}
                            {row.deliveryNote && (
                                <p className="text-muted-foreground">
                                    Delivery note: {row.deliveryNote}
                                </p>
                            )}
                            {row.overrideReason && (
                                <p>Quantity overridden: {row.overrideReason}</p>
                            )}
                            {row.unmeasuredReason && (
                                <p>Not measured: {row.unmeasuredReason}</p>
                            )}
                            {row.approvalNote && (
                                <p className="text-muted-foreground">
                                    Approval note: {row.approvalNote}
                                </p>
                            )}
                            {row.rejectionReason && (
                                <p>Rejected: {row.rejectionReason}</p>
                            )}
                            {row.open && canRecord && (
                                <Form
                                    action={`/petrol/deliveries/${row.id}/complete`}
                                    method="post"
                                    className="mt-2 grid gap-2 md:grid-cols-2"
                                >
                                    <Input
                                        name="after"
                                        placeholder="Tank after unloading, litres"
                                        aria-label="Tank litres after unloading"
                                        inputMode="decimal"
                                    />
                                    <Input
                                        name="accepted"
                                        placeholder="Accepted litres (blank = measured)"
                                        aria-label="Accepted litres"
                                        inputMode="decimal"
                                    />
                                    <Input
                                        name="override_reason"
                                        placeholder="Why the accepted quantity differs from the measured one"
                                        aria-label="Override reason"
                                    />
                                    <Input
                                        name="unmeasured_reason"
                                        placeholder="If the tank could not be dipped: why"
                                        aria-label="Reason the tank was not measured"
                                    />
                                    <p className="text-muted-foreground md:col-span-2">
                                        Leave accepted blank to take what the
                                        dips show. A delivery without an
                                        after-dip is flagged as critical.
                                    </p>
                                    {errors.accepted && (
                                        <p className="text-red-700 md:col-span-2">
                                            {errors.accepted}
                                        </p>
                                    )}
                                    <div>
                                        <Button type="submit" variant="outline">
                                            Save measurements
                                        </Button>
                                    </div>
                                </Form>
                            )}
                            {(row.open || row.ready) && canApprove && (
                                <div className="mt-2 flex flex-wrap gap-2">
                                    {row.ready && (
                                        <Form
                                            action={`/petrol/deliveries/${row.id}/approve`}
                                            method="post"
                                            className="flex gap-2"
                                        >
                                            <Input
                                                name="approval_note"
                                                placeholder="Note (needed if flagged)"
                                                aria-label="Approval note"
                                            />
                                            <Button type="submit">
                                                Approve into stock
                                            </Button>
                                        </Form>
                                    )}
                                    <Form
                                        action={`/petrol/deliveries/${row.id}/reject`}
                                        method="post"
                                        className="flex gap-2"
                                    >
                                        <Input
                                            name="reason"
                                            placeholder="Why it is rejected"
                                            aria-label="Rejection reason"
                                            required
                                        />
                                        <Button type="submit" variant="outline">
                                            Reject
                                        </Button>
                                    </Form>
                                </div>
                            )}
                        </div>
                    ))}
                    {receipts.length === 0 && (
                        <p className="text-muted-foreground">
                            No deliveries yet.
                        </p>
                    )}
                </PanelBody>
            </Panel>
        </>
    );
}
