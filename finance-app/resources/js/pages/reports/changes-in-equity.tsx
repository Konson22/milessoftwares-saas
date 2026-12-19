import { Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Amount } from '@/components/amount';
import { PeriodFilter } from '@/components/period-filter';
import { ReportActions } from '@/components/report-actions';
import { changesInEquity } from '@/routes/reports';

type Props = {
    from: string;
    to: string;
    openingMinor: number;
    surplusMinor: number;
    otherMinor: number;
    closingMinor: number;
    rows: {
        code: string;
        name: string;
        openingMinor: number;
        movementMinor: number;
        closingMinor: number;
    }[];
};

/**
 * How equity (net assets) moved in a period, read from the balance sheet on
 * both days and the period's profit and loss. Restricted funds are on the grant
 * funds statement.
 */
export default function ChangesInEquity({
    from,
    to,
    openingMinor,
    surplusMinor,
    otherMinor,
    closingMinor,
    rows,
}: Props) {
    return (
        <>
            <Head title="Changes in equity" />
            <PageHeader
                title="Statement of changes in equity"
                description={`${from} to ${to}. Equity is net assets. Restricted funds are on the grant funds statement.`}
            />
            <Panel className="max-w-4xl">
                <PanelToolbar>
                    <PeriodFilter
                        form={changesInEquity.form()}
                        from={from}
                        to={to}
                    />
                    <ReportActions
                        route={changesInEquity}
                        query={{ from, to }}
                        exports={[{ key: 'statement', title: 'Statement' }]}
                    />
                </PanelToolbar>
                <Table>
                    <TableBody>
                        <TableRow>
                            <TableCell>Equity at {from}</TableCell>
                            <TableCell className="text-right">
                                <Amount minor={openingMinor} />
                            </TableCell>
                        </TableRow>
                        <TableRow>
                            <TableCell>
                                Surplus (deficit) for the period
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={surplusMinor} />
                            </TableCell>
                        </TableRow>
                        <TableRow>
                            <TableCell>
                                Contributions, distributions and other movements
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={otherMinor} />
                            </TableCell>
                        </TableRow>
                    </TableBody>
                    <TableFooter>
                        <TableRow className="hover:bg-transparent">
                            <TableCell>Equity at {to}</TableCell>
                            <TableCell className="text-right">
                                <Amount minor={closingMinor} />
                            </TableCell>
                        </TableRow>
                    </TableFooter>
                </Table>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Account</TableHead>
                            <TableHead className="text-right">
                                Opening
                            </TableHead>
                            <TableHead className="text-right">
                                Movement
                            </TableHead>
                            <TableHead className="text-right">
                                Closing
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((row) => (
                            <TableRow key={row.code + row.name}>
                                <TableCell>
                                    <span className="mr-2 font-mono text-xs text-muted-foreground">
                                        {row.code}
                                    </span>
                                    {row.name}
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount minor={row.openingMinor} />
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount minor={row.movementMinor} />
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount minor={row.closingMinor} />
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Panel>
        </>
    );
}
