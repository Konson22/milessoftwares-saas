import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    Landmark,
    NotebookPen,
    TrendingUp,
} from 'lucide-react';
import { AccountingDashboard } from '@/components/accounting-dashboard';
import type { AccountingDashboardData } from '@/components/accounting-dashboard';
import { AdminDashboard } from '@/components/admin-dashboard';
import type { AdminDashboardData } from '@/components/admin-dashboard';
import { Amount } from '@/components/amount';
import { FinanceDashboard } from '@/components/finance-dashboard';
import type { FinanceDashboardData } from '@/components/finance-dashboard';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelHeader } from '@miles/ui/components/panel';
import { Figure } from '@/components/figure';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { useCan } from '@/lib/access';
import { sourceLabel, useMoney } from '@/lib/format';
import { home } from '@/routes';
import { index as banking } from '@/routes/banking';
import { index as bills } from '@/routes/bills';
import { index as invoices } from '@/routes/invoices';
import {
    create as newJournal,
    index as journals,
    show as showJournal,
} from '@/routes/journals';
import { profitAndLoss } from '@/routes/reports';

type DashboardView = 'finance' | 'accounting' | 'admin';

const VIEW_LABELS: Record<DashboardView, string> = {
    finance: 'Finance',
    accounting: 'Accounting',
    admin: 'Administration',
};

type Props = {
    views: DashboardView[];
    view: DashboardView | null;
    finance: FinanceDashboardData | null;
    accounting: AccountingDashboardData | null;
    admin: AdminDashboardData | null;
    cash: { id: string; name: string; balanceMinor: number }[] | null;
    receivable: { outstandingMinor: number; overdue: number } | null;
    payable: {
        outstandingMinor: number;
        overdue: number;
        dueSoon: number;
    } | null;
    month: {
        revenueMinor: number;
        expensesMinor: number;
        profitMinor: number;
    } | null;
    recent:
        | {
              id: string;
              number: string;
              date: string;
              memo: string;
              source: string;
              totalMinor: number;
          }[]
        | null;
};

/**
 * The books at a glance.
 */
export default function Home({
    views,
    view,
    finance,
    accounting,
    admin,
    cash,
    receivable,
    payable,
    month,
    recent,
}: Props) {
    const { workspace, user } = usePage().props;
    const can = useCan();
    const money = useMoney();
    const cashTotal =
        cash?.reduce((sum, bank) => sum + bank.balanceMinor, 0) ?? 0;

    return (
        <>
            <Head title="Dashboard" />
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-semibold">Dashboard</h1>
                    <p className="text-sm text-muted-foreground">
                        Welcome back, {user?.name ?? 'there'}. The books of{' '}
                        {workspace?.name ?? 'your workspace'}.
                    </p>
                </div>
                {(can('finance.journals.post') ||
                    can('finance.journals.prepare')) && (
                    <Button asChild>
                        <Link href={newJournal()}>
                            <NotebookPen className="size-4" aria-hidden />
                            New journal
                        </Link>
                    </Button>
                )}
            </div>

            {views.length > 1 && (
                <div
                    className="mb-5 inline-flex gap-1 rounded-xl border bg-card p-1"
                    role="tablist"
                >
                    {views.map((option) => (
                        <Link
                            key={option}
                            href={home({ query: { view: option } })}
                            role="tab"
                            aria-selected={option === view}
                            className={`rounded-lg px-4 py-1.5 text-sm font-medium transition-colors ${option === view ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted hover:text-foreground'}`}
                        >
                            {VIEW_LABELS[option]}
                        </Link>
                    ))}
                </div>
            )}

            {view === 'finance' && finance && (
                <FinanceDashboard
                    data={finance}
                    cash={cash}
                    payable={payable}
                />
            )}
            {view === 'accounting' && accounting && (
                <AccountingDashboard
                    data={accounting}
                    receivable={receivable}
                    payable={payable}
                />
            )}
            {view === 'admin' && admin && <AdminDashboard data={admin} />}

            {view === null && (
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    {cash && (
                        <Figure
                            label="Cash and bank"
                            value={money(cashTotal)}
                            hint={`${cash.length} accounts`}
                            icon={Landmark}
                            accent="blue"
                            href={banking()}
                        />
                    )}
                    {receivable && (
                        <Figure
                            label="Customers owe"
                            value={money(receivable.outstandingMinor)}
                            hint={
                                receivable.overdue > 0
                                    ? `${receivable.overdue} invoices overdue`
                                    : 'Nothing overdue'
                            }
                            icon={ArrowDownToLine}
                            accent={
                                receivable.overdue > 0 ? 'amber' : 'emerald'
                            }
                            href={invoices()}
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
                    {month && (
                        <Figure
                            label="Profit this month"
                            value={money(month.profitMinor)}
                            hint={`${money(month.revenueMinor)} in, ${money(month.expensesMinor)} out`}
                            icon={TrendingUp}
                            accent={month.profitMinor >= 0 ? 'emerald' : 'red'}
                            href={profitAndLoss()}
                        />
                    )}
                </div>
            )}

            {view !== 'finance' && (
                <div className="mt-4 grid gap-3 xl:grid-cols-3">
                    {recent && (
                        <Panel className="xl:col-span-2">
                            <PanelHeader
                                title="Latest entries"
                                actions={
                                    <Button variant="ghost" size="sm" asChild>
                                        <Link href={journals()}>
                                            All journals
                                        </Link>
                                    </Button>
                                }
                            />
                            {recent.length === 0 ? (
                                <EmptyState
                                    icon={NotebookPen}
                                    title="Nothing posted yet"
                                >
                                    Sales, payments and supplier bills from your
                                    products appear here as they are booked.
                                </EmptyState>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Journal</TableHead>
                                            <TableHead>Date</TableHead>
                                            <TableHead>Memo</TableHead>
                                            <TableHead>From</TableHead>
                                            <TableHead className="text-right">
                                                Amount
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {recent.map((journal) => (
                                            <TableRow key={journal.id}>
                                                <TableCell className="font-mono text-xs">
                                                    <Link
                                                        href={showJournal(
                                                            journal.id,
                                                        )}
                                                        className="text-primary hover:underline"
                                                    >
                                                        {journal.number}
                                                    </Link>
                                                </TableCell>
                                                <TableCell className="tabular-nums">
                                                    {journal.date}
                                                </TableCell>
                                                <TableCell className="max-w-80 truncate">
                                                    {journal.memo}
                                                </TableCell>
                                                <TableCell>
                                                    <StatusBadge
                                                        tone={
                                                            journal.source ===
                                                            'finance'
                                                                ? 'neutral'
                                                                : 'info'
                                                        }
                                                    >
                                                        {sourceLabel(
                                                            journal.source,
                                                        )}
                                                    </StatusBadge>
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    <Amount
                                                        minor={
                                                            journal.totalMinor
                                                        }
                                                    />
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </Panel>
                    )}

                    {cash && view === null && (
                        <Panel>
                            <PanelHeader title="Bank and cash" />
                            <ul className="divide-y text-sm">
                                {cash.map((bank) => (
                                    <li
                                        key={bank.id}
                                        className="flex items-center justify-between gap-3 px-4 py-2.5"
                                    >
                                        <span>{bank.name}</span>
                                        <Amount
                                            minor={bank.balanceMinor}
                                            className="font-medium"
                                        />
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                </div>
            )}
        </>
    );
}
