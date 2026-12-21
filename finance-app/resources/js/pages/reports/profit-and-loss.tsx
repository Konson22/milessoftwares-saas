import { Select } from '@/components/field';
import { Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import {
    DimensionFilter,
    dimensionFilterLabel,
} from '@/components/dimension-filter';
import type { DimensionFilterProps } from '@/components/dimension-filter';
import { PeriodFilter } from '@/components/period-filter';
import { ReportActions } from '@/components/report-actions';
import {
    StatementHeading,
    StatementSection,
    StatementTotal,
} from '@/components/statement';
import type { StatementRow } from '@/components/statement';
import { profitAndLoss } from '@/routes/reports';

type Totals = {
    revenueMinor: number;
    expensesMinor: number;
    profitMinor: number;
};

type Props = Totals &
    DimensionFilterProps & {
        from: string;
        to: string;
        compareWith: string | null;
        basis: 'accrual' | 'cash';
        compareLabel: string | null;
        revenue: StatementRow[];
        expenses: StatementRow[];
        compare?: Totals;
    };

/**
 * What was earned and spent in a period, optionally next to another period.
 */
export default function ProfitAndLoss({
    from,
    to,
    compareWith,
    basis,
    compareLabel,
    revenue,
    expenses,
    revenueMinor,
    expensesMinor,
    profitMinor,
    compare,
    dimensionFilter,
    dimensionOptions,
}: Props) {
    const filter = { dimensionFilter, dimensionOptions };
    const filtered = dimensionFilterLabel(filter);

    return (
        <>
            <Head title="Profit & loss" />
            <PageHeader
                title={
                    basis === 'cash'
                        ? 'Profit & loss (cash basis)'
                        : 'Profit & loss'
                }
                description={`${from} to ${to}${compareLabel ? `, compared with ${compareLabel}` : ''}${filtered ? ` · ${filtered}` : ''}`}
            />
            <Panel className={compare ? 'max-w-4xl' : 'max-w-3xl'}>
                <PanelToolbar>
                    <PeriodFilter
                        form={profitAndLoss.form()}
                        from={from}
                        to={to}
                        compare={{
                            value: compareWith,
                            options: [
                                {
                                    value: 'previous_period',
                                    label: 'Previous period',
                                },
                                {
                                    value: 'previous_year',
                                    label: 'Same period last year',
                                },
                            ],
                        }}
                    >
                        <label className="grid gap-1 text-xs font-medium text-muted-foreground">
                            Basis
                            <Select
                                name="basis"
                                defaultValue={basis}
                                className="w-40"
                            >
                                <option value="accrual">Accrual</option>
                                <option value="cash">Cash</option>
                            </Select>
                        </label>
                        <DimensionFilter {...filter} />
                    </PeriodFilter>
                    <ReportActions
                        route={profitAndLoss}
                        query={{
                            from,
                            to,
                            compare: compareWith,
                            basis,
                            ...dimensionFilter,
                        }}
                        exports={[{ key: 'statement', title: 'Statement' }]}
                    />
                </PanelToolbar>
                <StatementHeading
                    current={`${from} – ${to}`}
                    compared={compareLabel}
                />
                <StatementSection
                    title="Revenue"
                    rows={revenue}
                    totalLabel="Total revenue"
                    totalMinor={revenueMinor}
                    compareTotalMinor={compare?.revenueMinor}
                />
                <StatementSection
                    title="Expenses"
                    rows={expenses}
                    totalLabel="Total expenses"
                    totalMinor={expensesMinor}
                    compareTotalMinor={compare?.expensesMinor}
                />
                <StatementTotal
                    label={profitMinor >= 0 ? 'Net profit' : 'Net loss'}
                    minor={profitMinor}
                    compareMinor={compare?.profitMinor}
                />
            </Panel>
        </>
    );
}
