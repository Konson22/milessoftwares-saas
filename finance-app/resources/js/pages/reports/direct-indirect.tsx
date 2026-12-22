import { Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { PeriodFilter } from '@/components/period-filter';
import { ReportActions } from '@/components/report-actions';
import { StatementSection, StatementTotal } from '@/components/statement';
import type { StatementRow } from '@/components/statement';
import { directIndirect } from '@/routes/reports';

type Props = {
    from: string;
    to: string;
    groups: Record<'direct' | 'indirect' | 'unclassified', StatementRow[]>;
    totals: Record<'direct' | 'indirect' | 'unclassified', number>;
    totalMinor: number;
    indirectBp: number;
};

/**
 * Spending in a period split into direct (programme) and indirect (overhead) costs,
 * by how each expense account is classified in the chart of accounts.
 */
export default function DirectIndirect({
    from,
    to,
    groups,
    totals,
    totalMinor,
    indirectBp,
}: Props) {
    return (
        <>
            <Head title="Direct and indirect expenditure" />
            <PageHeader
                title="Direct and indirect expenditure"
                description={`${from} to ${to} · indirect is ${(indirectBp / 100).toFixed(2)}% of spending`}
            />
            <Panel className="max-w-3xl">
                <PanelToolbar>
                    <PeriodFilter
                        form={directIndirect.form()}
                        from={from}
                        to={to}
                    />
                    <ReportActions
                        route={directIndirect}
                        query={{ from, to }}
                        exports={[{ key: 'statement', title: 'Statement' }]}
                    />
                </PanelToolbar>
                <StatementSection
                    title="Direct costs"
                    rows={groups.direct}
                    totalLabel="Total direct"
                    totalMinor={totals.direct}
                />
                <StatementSection
                    title="Indirect costs"
                    rows={groups.indirect}
                    totalLabel="Total indirect"
                    totalMinor={totals.indirect}
                />
                {groups.unclassified.length > 0 && (
                    <StatementSection
                        title="Not classified (set on the chart of accounts)"
                        rows={groups.unclassified}
                        totalLabel="Total not classified"
                        totalMinor={totals.unclassified}
                    />
                )}
                <StatementTotal label="Total expenses" minor={totalMinor} />
            </Panel>
        </>
    );
}
