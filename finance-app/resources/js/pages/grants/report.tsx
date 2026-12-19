import { Head, Link } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import {
    Panel,
    PanelBody,
    PanelHeader,
    PanelToolbar,
} from '@miles/ui/components/panel';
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
import { report, show } from '@/routes/grants';
import type { GrantRow } from './index';

type Props = {
    grant: Pick<GrantRow, 'id' | 'code' | 'title' | 'donor'>;
    from: string;
    to: string;
    books: string;
    rows: {
        code: string;
        name: string;
        periodMinor: number;
        toDateMinor: number;
        periodInGrantMinor: number | null;
        toDateInGrantMinor: number | null;
    }[];
    position: Pick<
        GrantRow,
        'currency' | 'rate' | 'agreementMinor' | 'remainingMinor' | 'inGrant'
    >;
    periodMinor: number;
    toDateMinor: number;
    periodInGrantMinor: number | null;
    toDateInGrantMinor: number | null;
    receivedInPeriodMinor: number;
    receivedInPeriodInGrantMinor: number | null;
    /** Spending charged to the grant with no document attached. */
    unsupported: {
        journalId: string;
        number: string;
        date: string;
        memo: string;
        account: string;
        amountMinor: number;
    }[];
};

/**
 * The donor's financial report: spending tagged with the grant by expense
 * account, for the period and to its end, in the books' currency and (for a
 * grant in another currency) in the grant's at its rate.
 */
export default function GrantReport({
    grant,
    from,
    to,
    books,
    rows,
    position,
    periodMinor,
    toDateMinor,
    periodInGrantMinor,
    toDateInGrantMinor,
    receivedInPeriodMinor,
    receivedInPeriodInGrantMinor,
    unsupported,
}: Props) {
    const currency = position.currency;
    const inGrant = currency !== null && position.rate !== null;
    const columns = inGrant ? 5 : 3;

    return (
        <>
            <Head title={`Donor report ${grant.code}`} />
            <PageHeader
                title={`Donor report · ${grant.code}`}
                description={`${grant.title} · ${grant.donor} · ${from} to ${to}`}
                actions={
                    <Link
                        href={show(grant.id)}
                        className="text-sm text-primary hover:underline print:hidden"
                    >
                        Back to the grant
                    </Link>
                }
            />
            <Panel className="mb-3">
                <PanelToolbar>
                    <PeriodFilter
                        form={report.form(grant.id)}
                        from={from}
                        to={to}
                    />
                    <ReportActions
                        route={(options) => report(grant.id, options)}
                        query={{ from, to }}
                        exports={[{ key: '1', title: 'Spending' }]}
                    />
                </PanelToolbar>
                <PanelHeader
                    title="Spending by account"
                    description={
                        inGrant
                            ? `In ${books} as booked, and in ${currency} at the grant's rate ${position.rate} on ${to}.`
                            : `In ${books}.`
                    }
                />
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Account</TableHead>
                                <TableHead className="text-right">
                                    Period
                                </TableHead>
                                <TableHead className="text-right">
                                    To date
                                </TableHead>
                                {inGrant && (
                                    <>
                                        <TableHead className="text-right">
                                            Period ({currency})
                                        </TableHead>
                                        <TableHead className="text-right">
                                            To date ({currency})
                                        </TableHead>
                                    </>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.length === 0 ? (
                                <TableEmpty colSpan={columns}>
                                    No spending tagged with this grant.
                                </TableEmpty>
                            ) : (
                                rows.map((row) => (
                                    <TableRow key={row.code}>
                                        <TableCell>
                                            <span className="font-mono text-xs">
                                                {row.code}
                                            </span>{' '}
                                            {row.name}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={row.periodMinor}
                                                blankZero
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={row.toDateMinor} />
                                        </TableCell>
                                        {inGrant && (
                                            <>
                                                <TableCell className="text-right">
                                                    <Amount
                                                        minor={
                                                            row.periodInGrantMinor ??
                                                            0
                                                        }
                                                        currency={currency}
                                                        blankZero
                                                    />
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    <Amount
                                                        minor={
                                                            row.toDateInGrantMinor ??
                                                            0
                                                        }
                                                        currency={currency}
                                                    />
                                                </TableCell>
                                            </>
                                        )}
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                        <TableFooter>
                            <TableRow>
                                <TableCell className="font-semibold">
                                    Total spent
                                </TableCell>
                                <TableCell className="text-right font-semibold">
                                    <Amount minor={periodMinor} />
                                </TableCell>
                                <TableCell className="text-right font-semibold">
                                    <Amount minor={toDateMinor} />
                                </TableCell>
                                {inGrant && (
                                    <>
                                        <TableCell className="text-right font-semibold">
                                            <Amount
                                                minor={periodInGrantMinor ?? 0}
                                                currency={currency}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right font-semibold">
                                            <Amount
                                                minor={toDateInGrantMinor ?? 0}
                                                currency={currency}
                                            />
                                        </TableCell>
                                    </>
                                )}
                            </TableRow>
                        </TableFooter>
                    </Table>
                </div>
                <PanelBody className="grid gap-1 border-t text-sm sm:grid-cols-3">
                    <div>
                        <span className="text-muted-foreground">
                            Received in the period:{' '}
                        </span>
                        <Amount minor={receivedInPeriodMinor} />
                        {currency && receivedInPeriodInGrantMinor !== null && (
                            <>
                                {' '}
                                (
                                <Amount
                                    minor={receivedInPeriodInGrantMinor}
                                    currency={currency}
                                />
                                )
                            </>
                        )}
                    </div>
                    <div>
                        <span className="text-muted-foreground">Agreed: </span>
                        {position.inGrant && currency ? (
                            <Amount
                                minor={position.inGrant.agreementMinor}
                                currency={currency}
                            />
                        ) : (
                            <Amount minor={position.agreementMinor ?? 0} />
                        )}
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            Left to spend:{' '}
                        </span>
                        {position.inGrant && currency ? (
                            position.inGrant.remainingMinor === null ? (
                                'needs a rate'
                            ) : (
                                <Amount
                                    minor={position.inGrant.remainingMinor}
                                    currency={currency}
                                />
                            )
                        ) : (
                            <Amount minor={position.remainingMinor ?? 0} />
                        )}
                    </div>
                </PanelBody>
            </Panel>
            <Panel className="mt-3">
                <PanelHeader
                    title="Spending without a supporting document"
                    description="Lines charged to this grant whose entry, bill or payment request has no document attached. Check them before the report goes to the donor."
                />
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Entry</TableHead>
                            <TableHead>Date</TableHead>
                            <TableHead>Account</TableHead>
                            <TableHead>Description</TableHead>
                            <TableHead className="text-right">Amount</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {unsupported.length === 0 ? (
                            <TableEmpty colSpan={5}>
                                Every line in the period has a document.
                            </TableEmpty>
                        ) : (
                            unsupported.map((line) => (
                                <TableRow
                                    key={`${line.journalId}-${line.account}-${line.amountMinor}`}
                                >
                                    <TableCell className="font-mono text-xs">
                                        {line.number}
                                    </TableCell>
                                    <TableCell>{line.date}</TableCell>
                                    <TableCell>{line.account}</TableCell>
                                    <TableCell>{line.memo}</TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={line.amountMinor} />
                                    </TableCell>
                                </TableRow>
                            ))
                        )}
                    </TableBody>
                </Table>
            </Panel>
        </>
    );
}
