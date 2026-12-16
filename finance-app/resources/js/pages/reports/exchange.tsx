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
import { show as journalRoute } from '@/routes/journals';
import { exchange } from '@/routes/reports';

type Props = {
    from: string;
    to: string;
    realised: {
        journalId: string;
        number: string;
        date: string;
        source: string;
        description: string;
        gainMinor: number;
    }[];
    realisedMinor: number;
    revaluedMinor: number;
    totalMinor: number;
    unrealised: {
        kind: string;
        label: string;
        currency: string;
        currencyMinor: number;
        carriedMinor: number;
        valueMinor: number;
        rate: string;
        gainMinor: number;
    }[];
    unrealisedMinor: number;
    unrealisedError: string | null;
};

/**
 * Exchange gains and losses: realised in the period (payments, receipts and
 * transfers at other rates than their documents'), revaluations posted in
 * it, and what is unrealised at the last day's rates. Gains are positive.
 */
export default function Exchange({
    from,
    to,
    realised,
    realisedMinor,
    revaluedMinor,
    totalMinor,
    unrealised,
    unrealisedMinor,
    unrealisedError,
}: Props) {
    return (
        <>
            <Head title="Exchange gains and losses" />
            <PageHeader
                title="Exchange gains and losses"
                description={`${from} to ${to}. Gains are positive, losses negative.`}
            />
            <Panel className="mb-3">
                <PanelToolbar>
                    <PeriodFilter form={exchange.form()} from={from} to={to} />
                    <ReportActions
                        route={exchange}
                        query={{ from, to }}
                        exports={[
                            { key: 'realised', title: 'Realised' },
                            { key: 'unrealised', title: 'Unrealised' },
                        ]}
                    />
                </PanelToolbar>
                <PanelHeader
                    title="Realised in the period"
                    description="Differences posted when money was paid, received or moved at another rate than its document's."
                />
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Date</TableHead>
                            <TableHead>Journal</TableHead>
                            <TableHead>Description</TableHead>
                            <TableHead className="text-right">
                                Gain (loss)
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {realised.length === 0 ? (
                            <TableEmpty colSpan={4}>
                                No realised differences in the period.
                            </TableEmpty>
                        ) : (
                            realised.map((row, index) => (
                                <TableRow key={`${row.journalId}-${index}`}>
                                    <TableCell className="whitespace-nowrap">
                                        {row.date}
                                    </TableCell>
                                    <TableCell>
                                        <Link
                                            href={journalRoute(row.journalId)}
                                            className="font-mono text-xs hover:underline"
                                        >
                                            {row.number}
                                        </Link>
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {row.description}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.gainMinor} />
                                    </TableCell>
                                </TableRow>
                            ))
                        )}
                    </TableBody>
                    <TableFooter>
                        <TableRow>
                            <TableCell colSpan={3}>Realised</TableCell>
                            <TableCell className="text-right">
                                <Amount minor={realisedMinor} />
                            </TableCell>
                        </TableRow>
                        <TableRow>
                            <TableCell colSpan={3}>
                                Revaluations posted in the period, less their
                                reversals
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={revaluedMinor} />
                            </TableCell>
                        </TableRow>
                        <TableRow>
                            <TableCell colSpan={3} className="font-semibold">
                                Exchange gains and losses account, movement in
                                the period
                            </TableCell>
                            <TableCell className="text-right font-semibold">
                                <Amount minor={totalMinor} />
                            </TableCell>
                        </TableRow>
                    </TableFooter>
                </Table>
            </Panel>

            <Panel>
                <PanelHeader
                    title={`Unrealised at ${to}`}
                    description="Money and open documents in other currencies: what the books carry against their value at that day's rates. A revaluation run for that day (Currencies) brings it into the books, and then nothing is left here."
                />
                {unrealisedError ? (
                    <p
                        role="alert"
                        className="px-4 py-3 text-sm text-destructive"
                    >
                        {unrealisedError}
                    </p>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Item</TableHead>
                                <TableHead className="text-right">
                                    In its currency
                                </TableHead>
                                <TableHead className="text-right">
                                    Rate
                                </TableHead>
                                <TableHead className="text-right">
                                    Carried
                                </TableHead>
                                <TableHead className="text-right">
                                    Value at rate
                                </TableHead>
                                <TableHead className="text-right">
                                    Gain (loss)
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {unrealised.length === 0 ? (
                                <TableEmpty colSpan={6}>
                                    Nothing held in other currencies.
                                </TableEmpty>
                            ) : (
                                unrealised.map((row) => (
                                    <TableRow key={row.label}>
                                        <TableCell>{row.label}</TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={row.currencyMinor}
                                                currency={row.currency}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {row.rate}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={row.carriedMinor} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={row.valueMinor} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={row.gainMinor} />
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                        <TableFooter>
                            <TableRow>
                                <TableCell
                                    colSpan={5}
                                    className="font-semibold"
                                >
                                    Unrealised
                                </TableCell>
                                <TableCell className="text-right font-semibold">
                                    <Amount minor={unrealisedMinor} />
                                </TableCell>
                            </TableRow>
                        </TableFooter>
                    </Table>
                )}
            </Panel>
        </>
    );
}
