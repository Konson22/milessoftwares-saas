import { Form, Head, Link } from '@inertiajs/react';
import { Amount } from '@/components/amount';
import { Field, Select } from '@/components/field';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { useCan } from '@/lib/access';
import {
    approve,
    cancel,
    index,
    match,
    receive,
    store,
} from '@/routes/purchase-orders';

type Order = {
    id: string;
    number: string;
    supplier: string;
    account: string;
    orderDate: string;
    description: string;
    totalMinor: number;
    receivedMinor: number;
    billedMinor: number;
    threeWay: boolean;
    status: 'pending' | 'approved' | 'cancelled';
    cancelledReason: string | null;
    mine: boolean;
    bills: { id: string; number: string; totalMinor: number }[];
};

const STATUS: Record<Order['status'], { label: string; tone: Tone }> = {
    pending: { label: 'Waiting for approval', tone: 'warning' },
    approved: { label: 'Approved', tone: 'success' },
    cancelled: { label: 'Cancelled', tone: 'neutral' },
};

/**
 * Purchase orders raised here: prepared, approved by someone else, received
 * and matched to bills. Orders from Procurement are on the other page.
 */
export default function RaisedOrders({
    orders,
    suppliers,
    accounts,
    today,
}: {
    orders: Order[];
    suppliers: { id: string; name: string }[];
    accounts: { id: string; label: string }[];
    today: string;
}) {
    const can = useCan();
    const manage = can('finance.purchase_orders.manage');
    const approver = can('finance.purchase_orders.approve');

    return (
        <>
            <Head title="Purchase orders raised here" />
            <PageHeader
                title="Purchase orders raised here"
                description="Prepare an order, have someone else approve it, then match the supplier's bill. An approved order is held against the budget until it is billed."
                actions={
                    <Button asChild variant="outline">
                        <Link href={index()}>Orders from Procurement</Link>
                    </Button>
                }
            />
            {manage && (
                <Panel className="mb-3">
                    <PanelHeader title="New order" />
                    <PanelBody>
                        <Form
                            {...store.form()}
                            resetOnSuccess
                            className="grid gap-3"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <Field
                                            id="po_supplier"
                                            label="Supplier"
                                            error={errors.supplier_id}
                                        >
                                            <Select
                                                id="po_supplier"
                                                name="supplier_id"
                                                required
                                                defaultValue=""
                                            >
                                                <option value="" />
                                                {suppliers.map((s) => (
                                                    <option
                                                        key={s.id}
                                                        value={s.id}
                                                    >
                                                        {s.name}
                                                    </option>
                                                ))}
                                            </Select>
                                        </Field>
                                        <Field
                                            id="po_account"
                                            label="Expense account"
                                            error={errors.account_id}
                                        >
                                            <Select
                                                id="po_account"
                                                name="account_id"
                                                required
                                                defaultValue=""
                                            >
                                                <option value="" />
                                                {accounts.map((a) => (
                                                    <option
                                                        key={a.id}
                                                        value={a.id}
                                                    >
                                                        {a.label}
                                                    </option>
                                                ))}
                                            </Select>
                                        </Field>
                                        <Field
                                            id="po_date"
                                            label="Order date"
                                            error={errors.order_date}
                                        >
                                            <Input
                                                id="po_date"
                                                name="order_date"
                                                type="date"
                                                defaultValue={today}
                                                required
                                            />
                                        </Field>
                                        <Field
                                            id="po_total"
                                            label="Total"
                                            error={errors.total}
                                        >
                                            <Input
                                                id="po_total"
                                                name="total"
                                                inputMode="decimal"
                                                className="text-right tabular-nums"
                                                required
                                            />
                                        </Field>
                                    </div>
                                    <Field
                                        id="po_description"
                                        label="What is ordered"
                                        error={errors.description}
                                    >
                                        <Input
                                            id="po_description"
                                            name="description"
                                            required
                                        />
                                    </Field>
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="hidden"
                                            name="three_way"
                                            value="0"
                                        />
                                        <input
                                            type="checkbox"
                                            name="three_way"
                                            value="1"
                                        />
                                        Three-way match: bill only what has been
                                        received
                                    </label>
                                    <div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Send for approval
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            {orders.map((order) => (
                <Panel key={order.id} className="mb-3">
                    <PanelHeader
                        title={`${order.number} · ${order.supplier}`}
                        description={`${order.orderDate} · ${order.account} · ${order.description}`}
                    />
                    <PanelBody className="grid gap-3">
                        <div className="flex flex-wrap items-center gap-4 text-sm">
                            <StatusBadge tone={STATUS[order.status].tone}>
                                {STATUS[order.status].label}
                            </StatusBadge>
                            <span>
                                Total <Amount minor={order.totalMinor} />
                            </span>
                            <span>
                                Received <Amount minor={order.receivedMinor} />
                            </span>
                            <span>
                                Billed <Amount minor={order.billedMinor} />
                            </span>
                            {order.threeWay && (
                                <span className="text-muted-foreground">
                                    Three-way
                                </span>
                            )}
                            {order.cancelledReason && (
                                <span className="text-muted-foreground">
                                    {order.cancelledReason}
                                </span>
                            )}
                        </div>
                        {order.status === 'pending' &&
                            approver &&
                            !order.mine && (
                                <Form {...approve.form(order.id)}>
                                    <Button type="submit">Approve</Button>
                                </Form>
                            )}
                        {order.status === 'pending' && order.mine && (
                            <p className="text-xs text-muted-foreground">
                                You prepared this order: someone else approves
                                it.
                            </p>
                        )}
                        {order.status === 'approved' && manage && (
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Form
                                    {...receive.form(order.id)}
                                    resetOnSuccess
                                    className="flex items-end gap-2"
                                >
                                    {({ errors }) => (
                                        <>
                                            <Field
                                                id={`recv-${order.id}`}
                                                label="Received now"
                                                error={errors.amount}
                                            >
                                                <Input
                                                    id={`recv-${order.id}`}
                                                    name="amount"
                                                    inputMode="decimal"
                                                    className="text-right tabular-nums"
                                                    required
                                                />
                                            </Field>
                                            <Button
                                                type="submit"
                                                variant="outline"
                                            >
                                                Record receipt
                                            </Button>
                                        </>
                                    )}
                                </Form>
                                <Form
                                    {...match.form(order.id)}
                                    className="flex items-end gap-2"
                                >
                                    {({ errors }) => (
                                        <>
                                            <Field
                                                id={`bill-${order.id}`}
                                                label="Match a bill"
                                                error={errors.bill_id}
                                            >
                                                <Select
                                                    id={`bill-${order.id}`}
                                                    name="bill_id"
                                                    required
                                                    defaultValue=""
                                                >
                                                    <option value="" />
                                                    {order.bills.map((bill) => (
                                                        <option
                                                            key={bill.id}
                                                            value={bill.id}
                                                        >
                                                            {bill.number}
                                                        </option>
                                                    ))}
                                                </Select>
                                            </Field>
                                            <Button
                                                type="submit"
                                                variant="outline"
                                            >
                                                Match
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </div>
                        )}
                        {order.status !== 'cancelled' &&
                            manage &&
                            order.billedMinor === 0 && (
                                <Form
                                    {...cancel.form(order.id)}
                                    className="flex items-end gap-2"
                                >
                                    {({ errors }) => (
                                        <>
                                            <Field
                                                id={`why-${order.id}`}
                                                label="Cancel with a reason"
                                                error={errors.reason}
                                            >
                                                <Input
                                                    id={`why-${order.id}`}
                                                    name="reason"
                                                    required
                                                />
                                            </Field>
                                            <Button
                                                type="submit"
                                                variant="outline"
                                            >
                                                Cancel order
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            )}
                    </PanelBody>
                </Panel>
            ))}
        </>
    );
}
