import { Head, router } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { formatMoney } from '@/lib/money';
import { report as reportRoute } from '@/routes/cash';
import { csv, pdf } from '@/routes/cash/report';

type Row = {
    shift: string;
    cashier: string;
    from: string;
    to: string | null;
    currency: string;
    opening: number;
    handIns: number;
    sales: number;
    expenses: number;
    toSafe: number;
    payouts: number;
    adjustments: number;
    expected: number | null;
    counted: number | null;
    difference: number | null;
};

type ExpenseRow = {
    reference: string | null;
    category: string;
    description: string;
    payee: string | null;
    currency: string;
    paid: number;
    status: string | null;
    selfAuthorised: boolean;
    approvedBy: string | null;
    paidBy: string | null;
};

const COLUMNS: { key: keyof Row; label: string }[] = [
    { key: 'opening', label: 'Opening' },
    { key: 'handIns', label: 'Hand-ins' },
    { key: 'sales', label: 'Sales at desk' },
    { key: 'expenses', label: 'Expenses' },
    { key: 'toSafe', label: 'To safe' },
    { key: 'payouts', label: 'Payouts' },
    { key: 'adjustments', label: 'Adjustments' },
    { key: 'expected', label: 'Should hold' },
    { key: 'counted', label: 'Counted' },
];

export default function CashierReport({
    report,
    date,
}: {
    report: { date: string; rows: Row[]; expenses: ExpenseRow[] };
    date: string;
}) {
    const money = (minor: number | null, currency: string) =>
        minor === null ? '–' : formatMoney(minor, currency);

    return (
        <>
            <Head title="Cashier report" />
            <PageHeader
                title={`Cashier report · ${date}`}
                description="Every cashier's time at the desk on this business date (the date each shift opened), per currency, and the expenses paid from the drawer."
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <Input
                            type="date"
                            defaultValue={date}
                            aria-label="Business date"
                            className="w-40"
                            onChange={(event) =>
                                event.target.value &&
                                router.get(
                                    reportRoute.url({
                                        query: { date: event.target.value },
                                    }),
                                )
                            }
                        />
                        <Button variant="outline" asChild>
                            <a href={pdf.url({ query: { date } })}>PDF</a>
                        </Button>
                        <Button variant="outline" asChild>
                            <a href={csv.url({ query: { date } })}>
                                CSV (Excel)
                            </a>
                        </Button>
                    </div>
                }
            />

            <Panel className="mb-4">
                <PanelHeader title="Cash per cashier" />
                <PanelBody className="overflow-x-auto text-sm">
                    {report.rows.length === 0 ? (
                        <p className="text-muted-foreground">
                            No cashier sessions on this date.
                        </p>
                    ) : (
                        <table className="w-full">
                            <thead className="text-left text-muted-foreground">
                                <tr>
                                    <th className="py-1 pr-3">Shift</th>
                                    <th className="pr-3">Cashier</th>
                                    <th className="pr-3">Time</th>
                                    <th className="pr-3">Currency</th>
                                    {COLUMNS.map((column) => (
                                        <th
                                            key={column.key}
                                            className="pr-3 text-right"
                                        >
                                            {column.label}
                                        </th>
                                    ))}
                                    <th className="text-right">Difference</th>
                                </tr>
                            </thead>
                            <tbody>
                                {report.rows.map((row, i) => (
                                    <tr key={i} className="border-t">
                                        <td className="py-1 pr-3">
                                            {row.shift}
                                        </td>
                                        <td className="pr-3">{row.cashier}</td>
                                        <td className="pr-3">
                                            {row.from}–{row.to ?? 'open'}
                                        </td>
                                        <td className="pr-3">{row.currency}</td>
                                        {COLUMNS.map((column) => (
                                            <td
                                                key={column.key}
                                                className="pr-3 text-right tabular-nums"
                                            >
                                                {money(
                                                    row[column.key] as
                                                        number | null,
                                                    row.currency,
                                                )}
                                            </td>
                                        ))}
                                        <td
                                            className={`text-right tabular-nums ${row.difference !== null && row.difference < 0 ? 'font-semibold text-red-700' : ''}`}
                                        >
                                            {money(
                                                row.difference,
                                                row.currency,
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </PanelBody>
            </Panel>

            <Panel>
                <PanelHeader title="Expenses paid from the drawer" />
                <PanelBody className="grid gap-1 text-sm">
                    {report.expenses.length === 0 && (
                        <p className="text-muted-foreground">None.</p>
                    )}
                    {report.expenses.map((row, i) => (
                        <p key={i}>
                            {row.reference} · {row.category}: {row.description}
                            {row.payee ? ` · ${row.payee}` : ''} ·{' '}
                            {money(row.paid, row.currency)} · {row.status} ·{' '}
                            {row.selfAuthorised
                                ? 'cashier, within limit'
                                : `approved by ${row.approvedBy ?? '–'}`}
                            {row.paidBy ? ` · paid by ${row.paidBy}` : ''}
                        </p>
                    ))}
                </PanelBody>
            </Panel>
        </>
    );
}
