import { Head, useForm } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Detail, Status, TextArea } from '@/components/fields';
import { formatDateTime, quantity } from '@/lib/procurement';
import { acknowledge } from '@/routes/supplier/orders';

type Props = {
    order: {
        id: string;
        number: string;
        status: string;
        currency: string;
        deliveryDate: string | null;
        deliveryAddress: string | null;
        paymentTerms: string | null;
        notes: string | null;
        total: string;
        acknowledgedAt: string | null;
        acknowledgementNote: string | null;
    };
    lines: {
        lineNo: number;
        description: string;
        quantity: string;
        unit: string | null;
        unitPrice: string;
        amount: string;
    }[];
};

/** A purchase order to the supplier, and its acknowledgement (ADR-0044). */
export default function SupplierOrder({ order, lines }: Props) {
    const form = useForm({ note: '' });

    return (
        <>
            <Head title={order.number} />
            <PageHeader title={`Purchase order ${order.number}`} />
            <div className="grid gap-6">
                <Panel>
                    <PanelBody>
                        <dl className="grid gap-4 sm:grid-cols-4">
                            <Detail label="Status">
                                <Status value={order.status} />
                            </Detail>
                            <Detail label="Deliver by">
                                {order.deliveryDate}
                            </Detail>
                            <Detail label="Deliver to">
                                {order.deliveryAddress}
                            </Detail>
                            <Detail label="Payment terms">
                                {order.paymentTerms}
                            </Detail>
                        </dl>
                        {order.notes && (
                            <p className="mt-4 text-sm whitespace-pre-line">
                                {order.notes}
                            </p>
                        )}
                    </PanelBody>
                </Panel>
                <Panel>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>#</TableHead>
                                <TableHead>Item</TableHead>
                                <TableHead className="text-right">
                                    Quantity
                                </TableHead>
                                <TableHead className="text-right">
                                    Unit price
                                </TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {lines.map((l) => (
                                <TableRow key={l.lineNo}>
                                    <TableCell>{l.lineNo}</TableCell>
                                    <TableCell>{l.description}</TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {quantity(l.quantity)} {l.unit}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {l.unitPrice}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {l.amount}
                                    </TableCell>
                                </TableRow>
                            ))}
                            <TableRow>
                                <TableCell
                                    colSpan={4}
                                    className="text-right font-medium"
                                >
                                    Total
                                </TableCell>
                                <TableCell className="text-right font-medium tabular-nums">
                                    {order.total}
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </Panel>
                <Panel>
                    <PanelHeader title="Acknowledgement" />
                    <PanelBody>
                        {order.acknowledgedAt ? (
                            <p className="text-sm">
                                Acknowledged{' '}
                                {formatDateTime(order.acknowledgedAt)}
                                {order.acknowledgementNote
                                    ? `: ${order.acknowledgementNote}`
                                    : '.'}
                            </p>
                        ) : (
                            <form
                                className="grid gap-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    form.post(acknowledge(order.id).url, {
                                        preserveScroll: true,
                                    });
                                }}
                            >
                                <TextArea
                                    label="Note (optional): delivery date, questions"
                                    value={form.data.note}
                                    onChange={(v) => form.setData('note', v)}
                                    error={form.errors.note}
                                    rows={2}
                                />
                                <div>
                                    <Button
                                        type="submit"
                                        disabled={form.processing}
                                    >
                                        Acknowledge order
                                    </Button>
                                </div>
                            </form>
                        )}
                    </PanelBody>
                </Panel>
            </div>
        </>
    );
}
