import { Handshake } from 'lucide-react';
import { Head, Link, router } from '@inertiajs/react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { SelectField, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { Option } from '@/lib/logbook';
import { show as rentalShow } from '@/routes/rentals';
import { rentals as rentalsReport } from '@/routes/reports';
import { show as resourceShow } from '@/routes/resources';

export type RentalTiles = {
    hiredOut: number;
    hiredIn: number;
    dueSoon: number;
    overdue: number;
    startingThisWeek: number;
    toVerify: number;
};

type Filters = {
    from: string;
    to: string;
    direction: string;
    category: string;
};

type Props = {
    filters: Filters;
    tiles: RentalTiles | null;
    directions: Record<string, string>;
    categories: Option[];
    report: {
        register: {
            id: string;
            reference: string;
            direction: string;
            status: string;
            party: string;
            startsAt: string;
            endsAt: string;
            assets: number;
            daysOut: number;
            daysLate: number | null;
            usage: number | null;
            issues: number;
            maintenance: number;
        }[];
        utilisation: {
            id: string;
            label: string;
            category: string | null;
            days: number;
            agreements: number;
            share: number;
        }[];
        byCategory: {
            category: string;
            assets: number;
            days: number;
            share: number;
        }[];
        directions: { outbound: number; inbound: number };
        parties: {
            name: string;
            agreements: number;
            late: number;
            daysLate: number;
            issues: number;
        }[];
        periodDays: number;
    };
};

const th = 'px-4 py-2 font-medium';
const thr = 'px-4 py-2 text-right font-medium';
const td = 'px-4 py-2';
const tdr = 'px-4 py-2 text-right tabular-nums';

/** Rentals in a period: days on hire, lateness, usage, damage. No amounts (ADR-0035 §8). */
export default function RentalReport({
    filters,
    tiles,
    directions,
    categories,
    report,
}: Props) {
    const go = (patch: Partial<Filters>) => {
        const next = { ...filters, ...patch };
        router.get(
            rentalsReport().url,
            {
                from: next.from || undefined,
                to: next.to || undefined,
                direction: next.direction || undefined,
                category: next.category || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Rental report" />
            <PageHeader
                title="Rental report"
                description={`Days on hire, late returns, usage and damage over ${report.periodDays} days. Operational only: no charges or payments.`}
            />
            <div className="mb-5 flex flex-wrap items-end gap-3">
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
                <SelectField
                    label="Direction"
                    value={filters.direction}
                    onChange={(direction) => go({ direction })}
                    options={Object.entries(directions).map(
                        ([value, label]) => ({ value, label }),
                    )}
                    empty="Both directions"
                    className="w-48"
                />
                <SelectField
                    label="Category"
                    value={filters.category}
                    onChange={(category) => go({ category })}
                    options={categories}
                    empty="Every category"
                    className="w-56"
                />
            </div>

            <div className="grid gap-6">
                {tiles && (
                    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <StatCard
                            label="Hired out now"
                            value={tiles.hiredOut}
                            hint={`${report.directions.outbound} asset-days in period`}
                            icon={Handshake}
                            accent="blue"
                        />
                        <StatCard
                            label="Hired in now"
                            value={tiles.hiredIn}
                            hint={`${report.directions.inbound} asset-days in period`}
                            icon={Handshake}
                            accent="slate"
                        />
                        <StatCard
                            label="Due in 7 days"
                            value={tiles.dueSoon}
                            hint={`${tiles.startingThisWeek} starting this week`}
                            icon={Handshake}
                            accent="amber"
                        />
                        <StatCard
                            label="Overdue"
                            value={tiles.overdue}
                            hint={`${tiles.toVerify} returns to verify`}
                            icon={Handshake}
                            accent={tiles.overdue > 0 ? 'red' : 'emerald'}
                        />
                    </div>
                )}

                <Panel>
                    <PanelHeader
                        title={`Agreements (${report.register.length})`}
                    />
                    {report.register.length === 0 ? (
                        <PanelBody>
                            <EmptyState
                                icon={Handshake}
                                title="No rentals in this period"
                            >
                                Reserved, active, returned and closed agreements
                                show here.
                            </EmptyState>
                        </PanelBody>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="border-b text-left text-xs text-muted-foreground">
                                    <tr>
                                        <th className={th}>Agreement</th>
                                        <th className={th}>Party</th>
                                        <th className={th}>Agreed period</th>
                                        <th className={thr}>Assets</th>
                                        <th className={thr}>Days out</th>
                                        <th className={thr}>Days late</th>
                                        <th className={thr}>Usage</th>
                                        <th className={thr}>Issues</th>
                                        <th className={thr}>Maintenance</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {report.register.map((r) => (
                                        <tr
                                            key={r.id}
                                            className="border-b last:border-0"
                                        >
                                            <td className={td}>
                                                <Link
                                                    href={rentalShow(r.id)}
                                                    className="font-medium hover:underline"
                                                >
                                                    {r.reference}
                                                </Link>
                                                <div className="text-xs text-muted-foreground">
                                                    {directions[r.direction]} ·{' '}
                                                    {r.status}
                                                </div>
                                            </td>
                                            <td className={td}>{r.party}</td>
                                            <td className={td}>
                                                {r.startsAt} → {r.endsAt}
                                            </td>
                                            <td className={tdr}>{r.assets}</td>
                                            <td className={tdr}>{r.daysOut}</td>
                                            <td className={tdr}>
                                                {r.daysLate ?? '—'}
                                            </td>
                                            <td className={tdr}>
                                                {r.usage ?? '—'}
                                            </td>
                                            <td className={tdr}>{r.issues}</td>
                                            <td className={tdr}>
                                                {r.maintenance}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Panel>

                <div className="grid gap-6 xl:grid-cols-2">
                    <Panel>
                        <PanelHeader
                            title="Utilisation by asset"
                            description="Share of the period each asset was out on hire."
                        />
                        {report.utilisation.length === 0 ? (
                            <PanelBody>
                                <p className="text-sm text-muted-foreground">
                                    Nothing was handed over in this period.
                                </p>
                            </PanelBody>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead className="border-b text-left text-xs text-muted-foreground">
                                        <tr>
                                            <th className={th}>Asset</th>
                                            <th className={thr}>Agreements</th>
                                            <th className={thr}>Days</th>
                                            <th className={thr}>Share</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {report.utilisation.map((a) => (
                                            <tr
                                                key={a.id}
                                                className="border-b last:border-0"
                                            >
                                                <td className={td}>
                                                    <Link
                                                        href={resourceShow(
                                                            a.id,
                                                        )}
                                                        className="hover:underline"
                                                    >
                                                        {a.label}
                                                    </Link>
                                                    <div className="text-xs text-muted-foreground">
                                                        {a.category ?? '—'}
                                                    </div>
                                                </td>
                                                <td className={tdr}>
                                                    {a.agreements}
                                                </td>
                                                <td className={tdr}>
                                                    {a.days}
                                                </td>
                                                <td className={tdr}>
                                                    {a.share}%
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </Panel>

                    <Panel>
                        <PanelHeader title="By category" />
                        {report.byCategory.length === 0 ? (
                            <PanelBody>
                                <p className="text-sm text-muted-foreground">
                                    Nothing was handed over in this period.
                                </p>
                            </PanelBody>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead className="border-b text-left text-xs text-muted-foreground">
                                        <tr>
                                            <th className={th}>Category</th>
                                            <th className={thr}>Assets</th>
                                            <th className={thr}>Days</th>
                                            <th className={thr}>Share</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {report.byCategory.map((c) => (
                                            <tr
                                                key={c.category}
                                                className="border-b last:border-0"
                                            >
                                                <td className={td}>
                                                    {c.category}
                                                </td>
                                                <td className={tdr}>
                                                    {c.assets}
                                                </td>
                                                <td className={tdr}>
                                                    {c.days}
                                                </td>
                                                <td className={tdr}>
                                                    {c.share}%
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </Panel>
                </div>

                <Panel>
                    <PanelHeader
                        title="Customers and providers"
                        description="Late returns and issues raised under their agreements."
                    />
                    {report.parties.length === 0 ? (
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                No agreements in this period.
                            </p>
                        </PanelBody>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="border-b text-left text-xs text-muted-foreground">
                                    <tr>
                                        <th className={th}>Name</th>
                                        <th className={thr}>Agreements</th>
                                        <th className={thr}>Returned late</th>
                                        <th className={thr}>Days late</th>
                                        <th className={thr}>Issues</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {report.parties.map((p) => (
                                        <tr
                                            key={p.name}
                                            className="border-b last:border-0"
                                        >
                                            <td className={td}>{p.name}</td>
                                            <td className={tdr}>
                                                {p.agreements}
                                            </td>
                                            <td className={tdr}>{p.late}</td>
                                            <td className={tdr}>
                                                {p.daysLate}
                                            </td>
                                            <td className={tdr}>{p.issues}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Panel>
            </div>
        </>
    );
}
