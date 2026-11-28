import { Coins } from 'lucide-react';
import { Head, Link, router } from '@inertiajs/react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import type { AssetAccountability } from '@/components/accountability';
import { CostTotals } from '@/components/accountability';
import { SelectField, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { Option } from '@/lib/logbook';
import { costs } from '@/routes/reports';
import { show } from '@/routes/resources';

type Totals = AssetAccountability['costTotals'];

type Props = {
    filters: { category: string; from: string; to: string };
    rows: {
        id: string;
        label: string;
        category: string | null;
        stage: string;
        totals: Totals;
    }[];
    totals: Totals;
    categories: Option[];
};

const money = (value: number) =>
    value.toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

/** What assets cost, per currency (ADR-0034 phase 3). No conversion, no accounting. */
export default function CostReport({
    filters,
    rows,
    totals,
    categories,
}: Props) {
    const go = (patch: Partial<Props['filters']>) => {
        const next = { ...filters, ...patch };
        router.get(
            costs().url,
            {
                category: next.category || undefined,
                from: next.from || undefined,
                to: next.to || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Asset costs" />
            <PageHeader
                title="Asset costs"
                description="Purchase, completed maintenance and other expenses, in the currency each was paid in. Currencies are never added together."
            />
            <div className="mb-5 flex flex-wrap items-end gap-3">
                <SelectField
                    label="Category"
                    value={filters.category}
                    onChange={(category) => go({ category })}
                    options={categories}
                    empty="Every category"
                    className="w-56"
                />
                <TextField
                    label="From"
                    type="date"
                    value={filters.from}
                    onChange={(from) => go({ from })}
                />
                <TextField
                    label="To"
                    type="date"
                    value={filters.to}
                    onChange={(to) => go({ to })}
                />
            </div>
            <div className="grid gap-6">
                <Panel>
                    <PanelHeader title="All assets" />
                    <CostTotals totals={totals} />
                </Panel>
                <Panel>
                    <PanelHeader title={`By asset (${rows.length})`} />
                    {rows.length === 0 ? (
                        <PanelBody>
                            <EmptyState
                                icon={Coins}
                                title="No costs in this period"
                            >
                                Purchase costs, completed maintenance and
                                expenses show here.
                            </EmptyState>
                        </PanelBody>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="border-b text-left text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-2 font-medium">
                                            Asset
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            Currency
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            Purchase
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            Maintenance
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            Other
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            Total
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.flatMap((r) =>
                                        Object.entries(r.totals).map(
                                            ([currency, t], i) => (
                                                <tr
                                                    key={`${r.id}-${currency}`}
                                                    className="border-b last:border-0"
                                                >
                                                    <td className="px-4 py-2">
                                                        {i === 0 && (
                                                            <>
                                                                <Link
                                                                    href={show(
                                                                        r.id,
                                                                    )}
                                                                    className="font-medium hover:underline"
                                                                >
                                                                    {r.label}
                                                                </Link>
                                                                <div className="text-xs text-muted-foreground">
                                                                    {r.category}
                                                                </div>
                                                            </>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-2">
                                                        {currency}
                                                    </td>
                                                    <td className="px-4 py-2 text-right">
                                                        {money(t.purchase)}
                                                    </td>
                                                    <td className="px-4 py-2 text-right">
                                                        {money(t.maintenance)}
                                                    </td>
                                                    <td className="px-4 py-2 text-right">
                                                        {money(t.expenses)}
                                                    </td>
                                                    <td className="px-4 py-2 text-right font-medium">
                                                        {money(t.total)}
                                                    </td>
                                                </tr>
                                            ),
                                        ),
                                    )}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Panel>
            </div>
        </>
    );
}
