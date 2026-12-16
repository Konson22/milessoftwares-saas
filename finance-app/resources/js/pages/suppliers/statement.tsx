import { Head, Link } from '@inertiajs/react';
import { Amount } from '@/components/amount';
import { PeriodFilter } from '@/components/period-filter';
import { ReportActions } from '@/components/report-actions';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { show, statement } from '@/routes/suppliers';

type Props = {
    supplier: {
        id: string;
        name: string;
        email: string | null;
        phone: string | null;
    };
    from: string;
    to: string;
    openingMinor: number;
    closingMinor: number;
    rows: {
        date: string;
        type: string;
        number: string;
        description: string | null;
        chargeMinor: number;
        paymentMinor: number;
        balanceMinor: number;
    }[];
};

/**
 * A supplier's statement: bills, payments and credits over a period with
 * the running balance owed (negative: paid ahead).
 */
export default function SupplierStatement({
    supplier,
    from,
    to,
    openingMinor,
    closingMinor,
    rows,
}: Props) {
    const route = (options?: Parameters<typeof statement>[1]) =>
        statement(supplier.id, options);

    return (
        <>
            <Head title={`Statement: ${supplier.name}`} />
            <PageHeader
                title={`Statement: ${supplier.name}`}
                description={`${from} to ${to}${supplier.email ? ` · ${supplier.email}` : ''}${supplier.phone ? ` · ${supplier.phone}` : ''}. A negative balance is paid ahead (on account).`}
                actions={
                    <Button variant="outline" asChild>
                        <Link href={show(supplier.id)}>Back to supplier</Link>
                    </Button>
                }
            />
            <Panel>
                <PanelToolbar>
                    <PeriodFilter
                        form={statement.form(supplier.id)}
                        from={from}
                        to={to}
                    />
                    <ReportActions
                        route={route}
                        query={{ from, to }}
                        exports={[{ key: '1', title: 'Statement' }]}
                    />
                </PanelToolbar>
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Date</TableHead>
                                <TableHead>Type</TableHead>
                                <TableHead>Number</TableHead>
                                <TableHead>Details</TableHead>
                                <TableHead className="text-right">
                                    Charged
                                </TableHead>
                                <TableHead className="text-right">
                                    Paid or credited
                                </TableHead>
                                <TableHead className="text-right">
                                    Balance
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow>
                                <TableCell className="tabular-nums">
                                    {from}
                                </TableCell>
                                <TableCell colSpan={5} className="font-medium">
                                    Opening balance
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount minor={openingMinor} />
                                </TableCell>
                            </TableRow>
                            {rows.length === 0 && (
                                <TableEmpty colSpan={7}>
                                    Nothing in this period.
                                </TableEmpty>
                            )}
                            {rows.map((row, index) => (
                                <TableRow key={`${row.number}-${index}`}>
                                    <TableCell className="tabular-nums">
                                        {row.date}
                                    </TableCell>
                                    <TableCell>{row.type}</TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {row.number}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {row.description ?? ''}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount
                                            minor={row.chargeMinor}
                                            blankZero
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount
                                            minor={row.paymentMinor}
                                            blankZero
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.balanceMinor} />
                                    </TableCell>
                                </TableRow>
                            ))}
                            <TableRow>
                                <TableCell className="tabular-nums">
                                    {to}
                                </TableCell>
                                <TableCell colSpan={5} className="font-medium">
                                    Closing balance
                                </TableCell>
                                <TableCell className="text-right font-medium">
                                    <Amount minor={closingMinor} />
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>
            </Panel>
        </>
    );
}
