import { Head, Link } from '@inertiajs/react';
import { ClipboardList } from 'lucide-react';
import { Amount } from '@/components/amount';
import { StatusTabs } from '@/components/documents-table';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { useMoney } from '@/lib/format';
import { show as showBill } from '@/routes/bills';
import { index } from '@/routes/purchase-orders';

type Props = {
    status: 'open' | 'released';
    orders: {
        id: string;
        number: string;
        source: string;
        supplier: string | null;
        account: string | null;
        issuedOn: string;
        totalMinor: number;
        billedMinor: number;
        remainingMinor: number;
        releasedReason: string | null;
        releasedOn: string | null;
        bills: { id: string; number: string }[];
    }[];
    remainingMinor: number;
};

const STATUSES = [
    { value: 'open', label: 'Open' },
    { value: 'released', label: 'Closed or cancelled' },
];

const REASONS: Record<string, string> = {
    amended: 'Being amended',
    cancelled: 'Cancelled',
    closed: 'Closed',
};

/**
 * Purchase orders issued in Procurement, held as commitments against
 * budgets until they are billed. Orders are managed in Procurement.
 */
export default function PurchaseOrders({
    status,
    orders,
    remainingMinor,
}: Props) {
    const money = useMoney();

    return (
        <>
            <Head title="Purchase orders" />
            <PageHeader
                title="Purchase orders"
                description={`Issued in Procurement and committed until billed: ${money(remainingMinor)} still to bill. Orders without an expense account are not counted against budgets.`}
            />
            <Panel>
                <PanelToolbar>
                    <StatusTabs
                        statuses={STATUSES}
                        current={status}
                        href={(value) => index({ query: { status: value } })}
                    />
                </PanelToolbar>
                {orders.length === 0 ? (
                    <EmptyState icon={ClipboardList} title="No orders">
                        Orders appear here when Procurement is connected to
                        Finance and issues them.
                    </EmptyState>
                ) : (
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Order</TableHead>
                                    <TableHead>Supplier</TableHead>
                                    <TableHead>Account</TableHead>
                                    <TableHead>Issued</TableHead>
                                    <TableHead className="text-right">
                                        Total
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Billed
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Still to bill
                                    </TableHead>
                                    <TableHead>Bills</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {orders.map((order) => (
                                    <TableRow key={order.id}>
                                        <TableCell className="font-mono text-xs">
                                            {order.number}
                                            {order.releasedReason && (
                                                <div className="font-sans text-muted-foreground">
                                                    {REASONS[
                                                        order.releasedReason
                                                    ] ??
                                                        order.releasedReason}{' '}
                                                    {order.releasedOn}
                                                </div>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            {order.supplier ?? '—'}
                                        </TableCell>
                                        <TableCell className="text-muted-foreground">
                                            {order.account ?? 'None'}
                                        </TableCell>
                                        <TableCell className="tabular-nums">
                                            {order.issuedOn}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={order.totalMinor} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={order.billedMinor}
                                                blankZero
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={order.remainingMinor}
                                                blankZero
                                            />
                                        </TableCell>
                                        <TableCell className="font-mono text-xs">
                                            {order.bills.map((bill) => (
                                                <Link
                                                    key={bill.id}
                                                    href={showBill(bill.id)}
                                                    className="mr-2 text-primary hover:underline"
                                                >
                                                    {bill.number}
                                                </Link>
                                            ))}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
            </Panel>
        </>
    );
}
