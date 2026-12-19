import { Link } from '@inertiajs/react';
import {
    ArrowUpFromLine,
    Banknote,
    Hourglass,
    Landmark,
    Receipt,
    TrendingUp,
    Waves,
} from 'lucide-react';
import { Amount } from '@/components/amount';
import { CashTrend } from '@/components/cash-trend';
import { UsageBar } from '@/components/usage-bar';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Figure } from '@/components/figure';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { useMoney } from '@/lib/format';
import { index as banking } from '@/routes/banking';
import { index as bills } from '@/routes/bills';
import { index as paymentRequests } from '@/routes/payment-requests';
import {
    budgetVsActual,
    cashFlow as cashFlowReport,
    profitAndLoss,
    profitAndLossByDimension,
} from '@/routes/reports';

type Tally = { count: number; minor: number };

export type FinanceDashboardData = {
    queue: { review: Tally; approval: Tally; disbursement: Tally } | null;
    expenses: Tally | null;
    budget: {
        id: string;
        name: string;
        budgetMinor: number;
        actualMinor: number;
        percent: number | null;
        accounts: {
            id: string;
            name: string;
            budgetMinor: number;
            actualMinor: number;
            percent: number | null;
        }[];
    } | null;
    cashFlow: {
        operatingMinor: number;
        investingMinor: number;
        financingMinor: number;
        netChangeMinor: number;
        openingCashMinor: number;
        closingCashMinor: number;
    } | null;
    performance: {
        revenueMinor: number;
        expensesMinor: number;
        profitMinor: number;
        previousProfitMinor: number;
        marginPercent: number | null;
    } | null;
    departments: { id: string; label: string; minor: number }[] | null;
    cashTrend: { month: string; label: string; closingMinor: number }[] | null;
};

type Props = {
    data: FinanceDashboardData;
    cash: { id: string; name: string; balanceMinor: number }[] | null;
    payable: {
        outstandingMinor: number;
        overdue: number;
        dueSoon: number;
    } | null;
};

const SLICES = [
    '#1d5fe0',
    '#15803d',
    '#c2410c',
    '#6d28d9',
    '#0e7490',
    '#b91c1c',
];

/** Spending shares as a ring, with the figures beside it. */
function Donut({
    rows,
    format,
}: {
    rows: { id: string; label: string; minor: number }[];
    format: (minor: number) => string;
}) {
    const total = rows.reduce((sum, row) => sum + row.minor, 0) || 1;
    const r = 52;
    const c = 2 * Math.PI * r;
    let offset = 0;

    return (
        <div className="flex flex-wrap items-center gap-6">
            <svg
                viewBox="0 0 140 140"
                className="size-40 shrink-0 -rotate-90"
                role="img"
                aria-label={rows
                    .map((row) => `${row.label} ${format(row.minor)}`)
                    .join(', ')}
            >
                {rows.map((row, i) => {
                    const length = (row.minor / total) * c;
                    const circle = (
                        <circle
                            key={row.id}
                            cx={70}
                            cy={70}
                            r={r}
                            fill="none"
                            stroke={SLICES[i % SLICES.length]}
                            strokeWidth={20}
                            strokeDasharray={`${length} ${c - length}`}
                            strokeDashoffset={-offset}
                        >
                            <title>{`${row.label}: ${format(row.minor)}`}</title>
                        </circle>
                    );
                    offset += length;

                    return circle;
                })}
            </svg>
            <ul className="grid min-w-48 flex-1 gap-2 text-sm">
                {rows.map((row, i) => (
                    <li
                        key={row.id}
                        className="flex items-center justify-between gap-3"
                    >
                        <span className="flex min-w-0 items-center gap-2">
                            <span
                                className="size-2.5 shrink-0 rounded-full"
                                style={{
                                    background: SLICES[i % SLICES.length],
                                }}
                                aria-hidden
                            />
                            <span className="truncate">{row.label}</span>
                        </span>
                        <span className="font-medium tabular-nums">
                            {format(row.minor)}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function requests(count: number): string {
    return count === 1 ? '1 request' : `${count} requests`;
}

/**
 * Financial management: money available, what is waiting to be paid, and how
 * spending compares with the plan. Drawn from the same ledger as accounting's.
 */
export function FinanceDashboard({ data, cash, payable }: Props) {
    const money = useMoney();
    const {
        queue,
        expenses,
        budget,
        cashFlow,
        performance,
        departments,
        cashTrend,
    } = data;
    const cashTotal = cash?.reduce((sum, bank) => sum + bank.balanceMinor, 0);

    return (
        <div className="grid gap-4">
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                {cash && (
                    <Figure
                        label="Available cash and bank"
                        value={money(cashTotal ?? 0)}
                        hint={`${cash.length} accounts`}
                        icon={Landmark}
                        lead
                        href={banking()}
                    />
                )}
                {queue && (
                    <Figure
                        label="Payments to approve"
                        value={money(queue.approval.minor)}
                        hint={
                            queue.review.count > 0
                                ? `${requests(queue.approval.count)}, ${queue.review.count} more in review`
                                : requests(queue.approval.count)
                        }
                        icon={Hourglass}
                        accent={queue.approval.count > 0 ? 'amber' : 'emerald'}
                        href={paymentRequests()}
                    />
                )}
                {expenses && (
                    <Figure
                        label="Expense requests pending"
                        value={money(expenses.minor)}
                        hint={`${requests(expenses.count)}, with advances`}
                        icon={Receipt}
                        accent={expenses.count > 0 ? 'amber' : 'emerald'}
                        href={paymentRequests()}
                    />
                )}
                {payable && (
                    <Figure
                        label="Owed to suppliers"
                        value={money(payable.outstandingMinor)}
                        hint={
                            payable.overdue > 0
                                ? `${payable.overdue} bills overdue`
                                : `${payable.dueSoon} due in 7 days`
                        }
                        icon={ArrowUpFromLine}
                        accent={payable.overdue > 0 ? 'red' : 'violet'}
                        href={bills()}
                    />
                )}
                {queue && (
                    <Figure
                        label="Approved, waiting to be paid"
                        value={money(queue.disbursement.minor)}
                        hint={requests(queue.disbursement.count)}
                        icon={Banknote}
                        accent="slate"
                        href={paymentRequests()}
                    />
                )}
                {performance && (
                    <Figure
                        label="Profit this month"
                        value={money(performance.profitMinor)}
                        hint={`vs ${money(performance.previousProfitMinor)} last month`}
                        icon={TrendingUp}
                        accent={
                            performance.profitMinor >= 0 ? 'emerald' : 'red'
                        }
                        href={profitAndLoss()}
                    />
                )}
                {cashFlow && (
                    <Figure
                        label="Cash flow this month"
                        value={money(cashFlow.netChangeMinor)}
                        hint={`Closing cash ${money(cashFlow.closingCashMinor)}`}
                        icon={Waves}
                        accent={
                            cashFlow.netChangeMinor >= 0 ? 'emerald' : 'red'
                        }
                        href={cashFlowReport()}
                    />
                )}
            </div>

            {cashTrend && (
                <Panel>
                    <PanelHeader
                        title="Cash at month end"
                        description="Cash and bank balances"
                        actions={
                            <>
                                <span className="rounded-full bg-muted px-3 py-1 text-xs font-medium text-muted-foreground">
                                    Last 6 months
                                </span>
                                <Link
                                    href={cashFlowReport()}
                                    className="text-sm font-medium text-primary hover:underline"
                                >
                                    View cash flow
                                </Link>
                            </>
                        }
                    />
                    <PanelBody>
                        <CashTrend points={cashTrend} />
                    </PanelBody>
                </Panel>
            )}

            <div className="grid gap-4 xl:grid-cols-2">
                {budget && (
                    <Panel>
                        <PanelHeader
                            title="Budget utilization"
                            description={`${budget.name}, spending this year to date`}
                            actions={
                                <Link
                                    href={budgetVsActual()}
                                    className="text-sm text-primary hover:underline"
                                >
                                    Budget vs actual
                                </Link>
                            }
                        />
                        <PanelBody className="grid gap-3">
                            <UsageBar
                                label="All spending"
                                actualMinor={budget.actualMinor}
                                budgetMinor={budget.budgetMinor}
                                percent={budget.percent}
                            />
                            {budget.accounts.map((account) => (
                                <UsageBar
                                    key={account.id}
                                    label={account.name}
                                    actualMinor={account.actualMinor}
                                    budgetMinor={account.budgetMinor}
                                    percent={account.percent}
                                />
                            ))}
                        </PanelBody>
                    </Panel>
                )}

                {departments && (
                    <Panel>
                        <PanelHeader
                            title="Departmental expenditure"
                            description="This month, by cost centre"
                            actions={
                                <Link
                                    href={profitAndLossByDimension()}
                                    className="text-sm text-primary hover:underline"
                                >
                                    By dimension
                                </Link>
                            }
                        />
                        <PanelBody>
                            {departments.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No spending this month.
                                </p>
                            ) : (
                                <Donut rows={departments} format={money} />
                            )}
                        </PanelBody>
                    </Panel>
                )}

                {cashFlow && (
                    <Panel>
                        <PanelHeader
                            title="Cash flow"
                            description="This month"
                        />
                        <dl className="divide-y text-sm">
                            {(
                                [
                                    ['Opening', cashFlow.openingCashMinor],
                                    ['Operating', cashFlow.operatingMinor],
                                    ['Investing', cashFlow.investingMinor],
                                    ['Financing', cashFlow.financingMinor],
                                    ['Closing', cashFlow.closingCashMinor],
                                ] as const
                            ).map(([label, minor]) => (
                                <div
                                    key={label}
                                    className="flex justify-between gap-3 px-4 py-2"
                                >
                                    <dt>{label}</dt>
                                    <dd>
                                        <Amount minor={minor} />
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </Panel>
                )}

                {performance && (
                    <Panel>
                        <PanelHeader
                            title="Financial performance"
                            description="This month"
                            actions={
                                performance.marginPercent !== null && (
                                    <StatusBadge
                                        tone={
                                            performance.marginPercent >= 0
                                                ? 'success'
                                                : 'danger'
                                        }
                                    >
                                        {performance.marginPercent}% margin
                                    </StatusBadge>
                                )
                            }
                        />
                        <dl className="divide-y text-sm">
                            {(
                                [
                                    ['Revenue', performance.revenueMinor],
                                    ['Expenses', performance.expensesMinor],
                                    ['Profit', performance.profitMinor],
                                ] as const
                            ).map(([label, minor]) => (
                                <div
                                    key={label}
                                    className="flex justify-between gap-3 px-4 py-2"
                                >
                                    <dt>{label}</dt>
                                    <dd>
                                        <Amount minor={minor} />
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </Panel>
                )}
            </div>
        </div>
    );
}
