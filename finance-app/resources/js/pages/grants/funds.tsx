import { Head, Link } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelHeader, PanelToolbar } from '@miles/ui/components/panel';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Amount } from '@/components/amount';
import { PeriodFilter } from '@/components/period-filter';
import { ReportActions } from '@/components/report-actions';
import { funds, index } from '@/routes/grants';

type Label = { code: string; title: string; donor: string };

type Props = {
    from: string;
    to: string;
    deferred: (Label & {
        openingMinor: number;
        receivedMinor: number;
        refundedMinor: number;
        recognisedMinor: number;
        closingMinor: number;
    })[];
    restricted: (Label & {
        openingMinor: number;
        contributionsMinor: number;
        releasedMinor: number;
        closingMinor: number;
    })[];
};

/**
 * Grant funds over a period, in the books' currency: deferred grant income
 * (grants earned as spent) and restricted funds released from restriction
 * by spending (grants earned when received).
 */
export default function GrantFunds({ from, to, deferred, restricted }: Props) {
    return (
        <>
            <Head title="Grant funds" />
            <PageHeader
                title="Grant funds"
                description={`${from} to ${to}. Opening, movements and closing balance of every grant.`}
                actions={
                    <Link
                        href={index()}
                        className="text-sm text-primary hover:underline print:hidden"
                    >
                        Back to grants
                    </Link>
                }
            />
            <Panel className="mb-3">
                <PanelToolbar>
                    <PeriodFilter form={funds.form()} from={from} to={to} />
                    <ReportActions
                        route={funds}
                        query={{ from, to }}
                        exports={[
                            { key: 'deferred', title: 'Deferred income' },
                            { key: 'restricted', title: 'Restricted funds' },
                        ]}
                    />
                </PanelToolbar>
                <PanelHeader
                    title="Deferred grant income"
                    description="Grants earned as spent. A negative balance is income earned ahead of the donor's payments (due from the donor)."
                />
                <FundTable
                    rows={deferred}
                    columns={[
                        ['Opening', 'openingMinor'],
                        ['Received', 'receivedMinor'],
                        ['Refunded', 'refundedMinor'],
                        ['Earned', 'recognisedMinor'],
                        ['Closing', 'closingMinor'],
                    ]}
                    empty="No grants earned as spent moved in the period."
                />
            </Panel>
            <Panel>
                <PanelHeader
                    title="Restricted funds (net assets released from restriction)"
                    description="Grants earned when received: money received and not yet spent stays restricted, and is released as it is spent."
                />
                <FundTable
                    rows={restricted}
                    columns={[
                        ['Opening', 'openingMinor'],
                        ['Contributions', 'contributionsMinor'],
                        ['Released', 'releasedMinor'],
                        ['Closing', 'closingMinor'],
                    ]}
                    empty="No unconditional grants moved in the period."
                />
            </Panel>
        </>
    );
}

function FundTable<Row extends Label>({
    rows,
    columns,
    empty,
}: {
    rows: Row[];
    columns: [string, keyof Row & string][];
    empty: string;
}) {
    const total = (key: keyof Row) =>
        rows.reduce((sum, row) => sum + Number(row[key]), 0);

    return (
        <div className="overflow-x-auto">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Grant</TableHead>
                        <TableHead>Donor</TableHead>
                        {columns.map(([title]) => (
                            <TableHead key={title} className="text-right">
                                {title}
                            </TableHead>
                        ))}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.length === 0 ? (
                        <TableEmpty colSpan={columns.length + 2}>
                            {empty}
                        </TableEmpty>
                    ) : (
                        rows.map((row) => (
                            <TableRow key={row.code}>
                                <TableCell>
                                    <span className="font-medium">
                                        {row.code}
                                    </span>
                                    <div className="text-xs text-muted-foreground">
                                        {row.title}
                                    </div>
                                </TableCell>
                                <TableCell>{row.donor}</TableCell>
                                {columns.map(([title, key]) => (
                                    <TableCell
                                        key={title}
                                        className="text-right"
                                    >
                                        <Amount
                                            minor={Number(row[key])}
                                            blankZero
                                        />
                                    </TableCell>
                                ))}
                            </TableRow>
                        ))
                    )}
                </TableBody>
                {rows.length > 0 && (
                    <TableFooter>
                        <TableRow>
                            <TableCell colSpan={2} className="font-semibold">
                                Total
                            </TableCell>
                            {columns.map(([title, key]) => (
                                <TableCell
                                    key={title}
                                    className="text-right font-semibold"
                                >
                                    <Amount minor={total(key)} />
                                </TableCell>
                            ))}
                        </TableRow>
                    </TableFooter>
                )}
            </Table>
        </div>
    );
}
