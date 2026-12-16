import { Form, Head, Link } from '@inertiajs/react';
import { Amount } from '@/components/amount';
import { Field, Select } from '@/components/field';
import { ReportActions } from '@/components/report-actions';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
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
import { customerStatement } from '@/routes';
import { show } from '@/routes/invoices';

type Props = {
    customers: string[];
    customer: string | null;
    asOf: string;
    rows: {
        id: string;
        number: string;
        issuedOn: string;
        dueOn: string | null;
        daysOverdue: number;
        totalMinor: number;
        settledMinor: number;
        outstandingMinor: number;
    }[];
    totalMinor: number;
};

/**
 * A customer's open-item statement: what they owe today, invoice by invoice.
 */
export default function CustomerStatement({
    customers,
    customer,
    asOf,
    rows,
    totalMinor,
}: Props) {
    return (
        <>
            <Head title="Customer statement" />
            <PageHeader
                title={
                    customer ? `Statement: ${customer}` : 'Customer statement'
                }
                description={`Unpaid invoices as of ${asOf}.`}
            />
            <Panel>
                <PanelToolbar>
                    <Form
                        {...customerStatement.form()}
                        className="flex flex-wrap items-end gap-2 print:hidden"
                    >
                        <Field id="customer" label="Customer">
                            <Select
                                id="customer"
                                name="customer"
                                defaultValue={customer ?? ''}
                                required
                            >
                                <option value="">Choose…</option>
                                {customers.map((name) => (
                                    <option key={name} value={name}>
                                        {name}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <Button type="submit" variant="outline">
                            Show
                        </Button>
                    </Form>
                    {customer && (
                        <ReportActions
                            route={customerStatement}
                            query={{ customer }}
                            exports={[{ key: '1', title: 'Statement' }]}
                        />
                    )}
                </PanelToolbar>
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Invoice</TableHead>
                                <TableHead>Issued</TableHead>
                                <TableHead>Due</TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                                <TableHead className="text-right">
                                    Paid or credited
                                </TableHead>
                                <TableHead className="text-right">
                                    Outstanding
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.length === 0 && (
                                <TableEmpty colSpan={6}>
                                    {customer
                                        ? 'Nothing outstanding.'
                                        : 'Choose a customer.'}
                                </TableEmpty>
                            )}
                            {rows.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell className="font-mono text-xs">
                                        <Link
                                            href={show(row.id)}
                                            className="text-primary hover:underline"
                                        >
                                            {row.number}
                                        </Link>
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {row.issuedOn}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {row.dueOn ?? '—'}{' '}
                                        {row.daysOverdue > 0 && (
                                            <StatusBadge tone="warning">
                                                {row.daysOverdue} days overdue
                                            </StatusBadge>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.totalMinor} />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount
                                            minor={row.settledMinor}
                                            blankZero
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.outstandingMinor} />
                                    </TableCell>
                                </TableRow>
                            ))}
                            {rows.length > 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="font-medium"
                                    >
                                        Total owed
                                    </TableCell>
                                    <TableCell className="text-right font-medium">
                                        <Amount minor={totalMinor} />
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </Panel>
        </>
    );
}
