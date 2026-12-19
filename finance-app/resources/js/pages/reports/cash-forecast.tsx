import { Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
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
import { Select } from '@/components/field';
import { ReportActions } from '@/components/report-actions';
import { cashForecast } from '@/routes/reports';

type Week = {
    from: string;
    to: string;
    invoicesMinor: number;
    grantsMinor: number;
    billsMinor: number;
    requestsMinor: number;
    netMinor: number;
    closingMinor: number;
};

type Props = {
    weeksAhead: number;
    openingMinor: number;
    excludedAccounts: string[];
    weeks: Week[];
    totals: Omit<Week, 'from' | 'to' | 'closingMinor'>;
    closingMinor: number;
};

/**
 * Expected cash, week by week, from what is already recorded. A forecast: it is
 * never posted and does not change any balance.
 */
export default function CashForecast({
    weeksAhead,
    openingMinor,
    excludedAccounts,
    weeks,
    totals,
    closingMinor,
}: Props) {
    return (
        <>
            <Head title="Cash forecast" />
            <PageHeader
                title="Cash forecast"
                description="Expected, not actual. Starts from today's bank and cash balances and adds what is due: unpaid invoices and bills by due date (overdue ones in the first week), grant instalments not yet received, and expense and advance requests waiting to be paid."
                badges={<StatusBadge tone="warning">Forecast</StatusBadge>}
            />
            {excludedAccounts.length > 0 && (
                <p className="mb-3 text-sm text-amber-800 print:hidden">
                    Left out of the opening balance (held in another currency):{' '}
                    {excludedAccounts.join(', ')}.
                </p>
            )}
            <Panel>
                <PanelToolbar>
                    <form method="get" className="flex items-end gap-2">
                        <label className="grid gap-1 text-xs font-medium text-muted-foreground">
                            Weeks ahead
                            <Select
                                name="weeks"
                                defaultValue={String(weeksAhead)}
                                onChange={(event) =>
                                    event.currentTarget.form?.submit()
                                }
                                className="w-28"
                            >
                                {[4, 8, 13, 26].map((n) => (
                                    <option key={n} value={n}>
                                        {n}
                                    </option>
                                ))}
                            </Select>
                        </label>
                    </form>
                    <ReportActions
                        route={cashForecast}
                        query={{ weeks: String(weeksAhead) }}
                        exports={[{ key: 'forecast', title: 'Forecast' }]}
                    />
                </PanelToolbar>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Week</TableHead>
                            <TableHead className="text-right">
                                Invoices due
                            </TableHead>
                            <TableHead className="text-right">
                                Grant instalments
                            </TableHead>
                            <TableHead className="text-right">
                                Bills due
                            </TableHead>
                            <TableHead className="text-right">
                                Payments waiting
                            </TableHead>
                            <TableHead className="text-right">Net</TableHead>
                            <TableHead className="text-right">
                                Forecast balance
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow>
                            <TableCell
                                colSpan={6}
                                className="text-muted-foreground"
                            >
                                Bank and cash today
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={openingMinor} />
                            </TableCell>
                        </TableRow>
                        {weeks.map((week) => (
                            <TableRow key={week.from}>
                                <TableCell className="tabular-nums">
                                    {week.from} – {week.to}
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount
                                        minor={week.invoicesMinor}
                                        blankZero
                                    />
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount
                                        minor={week.grantsMinor}
                                        blankZero
                                    />
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount minor={week.billsMinor} blankZero />
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount
                                        minor={week.requestsMinor}
                                        blankZero
                                    />
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount minor={week.netMinor} />
                                </TableCell>
                                <TableCell className="text-right font-medium">
                                    <Amount minor={week.closingMinor} />
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                    <TableFooter>
                        <TableRow className="hover:bg-transparent">
                            <TableCell>Total</TableCell>
                            <TableCell className="text-right">
                                <Amount minor={totals.invoicesMinor} />
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={totals.grantsMinor} />
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={totals.billsMinor} />
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={totals.requestsMinor} />
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={totals.netMinor} />
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={closingMinor} />
                            </TableCell>
                        </TableRow>
                    </TableFooter>
                </Table>
            </Panel>
        </>
    );
}
