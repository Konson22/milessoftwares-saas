import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
import { AttachmentList } from '@/components/attachments';
import type { Attachment } from '@/components/attachments';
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
    print,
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
    lines: {
        id: string;
        description: string;
        quantityMilli: number;
        unitMinor: number;
        amountMinor: number;
        receivedMilli: number;
    }[];
    status: 'pending' | 'approved' | 'cancelled';
    cancelledReason: string | null;
    mine: boolean;
    bills: { id: string; number: string; totalMinor: number }[];
    receipts: {
        id: string;
        reference: string | null;
        receivedOn: string;
        amountMinor: number;
        receivedBy: string;
        attachments: Attachment[];
    }[];
};

const quantity = (milli: number) => String(milli / 1000);

/** The lines of a new order: description, quantity and unit price on each. */
function LinesEditor({ errors }: { errors: Record<string, string> }) {
    const [keys, setKeys] = useState([0]);
    const [next, setNext] = useState(1);

    return (
        <div className="grid gap-2">
            {keys.map((key, index) => (
                <div
                    key={key}
                    className="grid grid-cols-[1fr_6rem_8rem_auto] items-end gap-2"
                >
                    <Field
                        id={`line-d-${key}`}
                        label={index === 0 ? 'Item' : ''}
                        error={errors[`lines.${index}.description`]}
                    >
                        <Input
                            id={`line-d-${key}`}
                            name={`lines[${index}][description]`}
                            required
                        />
                    </Field>
                    <Field
                        id={`line-q-${key}`}
                        label={index === 0 ? 'Quantity' : ''}
                        error={errors[`lines.${index}.quantity`]}
                    >
                        <Input
                            id={`line-q-${key}`}
                            name={`lines[${index}][quantity]`}
                            inputMode="decimal"
                            className="text-right tabular-nums"
                            required
                        />
                    </Field>
                    <Field
                        id={`line-p-${key}`}
                        label={index === 0 ? 'Unit price' : ''}
                        error={errors[`lines.${index}.unit_price`]}
                    >
                        <Input
                            id={`line-p-${key}`}
                            name={`lines[${index}][unit_price]`}
                            inputMode="decimal"
                            className="text-right tabular-nums"
                            required
                        />
                    </Field>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={keys.length === 1}
                        onClick={() => setKeys(keys.filter((k) => k !== key))}
                    >
                        Remove
                    </Button>
                </div>
            ))}
            <div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => {
                        setKeys([...keys, next]);
                        setNext(next + 1);
                    }}
                >
                    Add a line
                </Button>
            </div>
        </div>
    );
}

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
    const [byLines, setByLines] = useState(true);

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
                                        {!byLines && (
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
                                        )}
                                    </div>
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={byLines}
                                            onChange={(event) =>
                                                setByLines(event.target.checked)
                                            }
                                        />
                                        Price by lines (quantity and unit price)
                                    </label>
                                    {byLines && <LinesEditor errors={errors} />}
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
                        {order.lines.length > 0 && (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left text-xs text-muted-foreground">
                                        <th>Item</th>
                                        <th className="text-right">Quantity</th>
                                        <th className="text-right">
                                            Unit price
                                        </th>
                                        <th className="text-right">Amount</th>
                                        <th className="text-right">Received</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {order.lines.map((line) => (
                                        <tr key={line.id}>
                                            <td>{line.description}</td>
                                            <td className="text-right tabular-nums">
                                                {quantity(line.quantityMilli)}
                                            </td>
                                            <td className="text-right">
                                                <Amount
                                                    minor={line.unitMinor}
                                                />
                                            </td>
                                            <td className="text-right">
                                                <Amount
                                                    minor={line.amountMinor}
                                                />
                                            </td>
                                            <td className="text-right tabular-nums">
                                                {quantity(line.receivedMilli)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                        {order.receipts.length > 0 && (
                            <div className="grid gap-2">
                                <p className="text-xs font-medium text-muted-foreground">
                                    Delivery notes
                                </p>
                                <ul className="grid gap-3 text-sm">
                                    {order.receipts.map((receipt) => (
                                        <li
                                            key={receipt.id}
                                            className="grid gap-1"
                                        >
                                            <span>
                                                {receipt.receivedOn}
                                                {receipt.reference &&
                                                    ` · ${receipt.reference}`}
                                                {' · '}
                                                <Amount
                                                    minor={receipt.amountMinor}
                                                />
                                                {` · ${receipt.receivedBy}`}
                                            </span>
                                            <AttachmentList
                                                subjects="delivery-notes"
                                                id={receipt.id}
                                                attachments={
                                                    receipt.attachments
                                                }
                                                canAttach={manage}
                                            />
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        <div>
                            <Button asChild variant="outline" size="sm">
                                <a href={print.url(order.id)}>
                                    Print order (PDF)
                                </a>
                            </Button>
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
                                    {({ errors }) =>
                                        order.lines.length > 0 ? (
                                            <>
                                                <div className="grid gap-1">
                                                    {order.lines.map((line) => (
                                                        <Field
                                                            key={line.id}
                                                            id={`recv-${line.id}`}
                                                            label={`Received now: ${line.description}`}
                                                            error={
                                                                errors.quantities
                                                            }
                                                        >
                                                            <Input
                                                                id={`recv-${line.id}`}
                                                                name={`quantities[${line.id}]`}
                                                                inputMode="decimal"
                                                                className="text-right tabular-nums"
                                                            />
                                                        </Field>
                                                    ))}
                                                </div>
                                                <Field
                                                    id={`ref-${order.id}`}
                                                    label="Delivery note no."
                                                    error={errors.reference}
                                                >
                                                    <Input
                                                        id={`ref-${order.id}`}
                                                        name="reference"
                                                        maxLength={100}
                                                    />
                                                </Field>
                                                <Field
                                                    id={`on-${order.id}`}
                                                    label="Received on"
                                                    error={errors.received_on}
                                                >
                                                    <Input
                                                        id={`on-${order.id}`}
                                                        name="received_on"
                                                        type="date"
                                                        defaultValue={today}
                                                    />
                                                </Field>
                                                <Button
                                                    type="submit"
                                                    variant="outline"
                                                >
                                                    Record receipt
                                                </Button>
                                            </>
                                        ) : (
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
                                                <Field
                                                    id={`ref-${order.id}`}
                                                    label="Delivery note no."
                                                    error={errors.reference}
                                                >
                                                    <Input
                                                        id={`ref-${order.id}`}
                                                        name="reference"
                                                        maxLength={100}
                                                    />
                                                </Field>
                                                <Field
                                                    id={`on-${order.id}`}
                                                    label="Received on"
                                                    error={errors.received_on}
                                                >
                                                    <Input
                                                        id={`on-${order.id}`}
                                                        name="received_on"
                                                        type="date"
                                                        defaultValue={today}
                                                    />
                                                </Field>
                                                <Button
                                                    type="submit"
                                                    variant="outline"
                                                >
                                                    Record receipt
                                                </Button>
                                            </>
                                        )
                                    }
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
