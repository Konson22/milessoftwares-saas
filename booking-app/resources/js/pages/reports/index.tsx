import { Head } from '@inertiajs/react';
import { FileSpreadsheet, FileText, Printer } from 'lucide-react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    Legend,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { FilterBar, FilterField } from '@/components/filters';
import { DataTable, Select, TextInput } from '@/components/ui';
import { query } from '@/lib/format';
import type { Option } from '@/types';
import { appUrl } from '@/lib/url';

type Column = { key: string; label: string; align?: 'right' };
type Row = Record<string, string | number | null>;
type Table = { title?: string; columns: Column[]; rows: Row[] };

type Report = Table & {
    type: string;
    title: string;
    totals: Row | null;
    cards: { label: string; value: string }[];
    chart: {
        kind: 'bar';
        x: string;
        series: { key: string; label: string }[];
        stacked: boolean;
    } | null;
    notes: string[];
    extra?: Table;
};

type Filters = {
    from: string;
    to: string;
    resource: number | null;
    resource_type: number | null;
    department: number | null;
    user: string | null;
    status: string | null;
    group: string;
};

type Props = {
    report: Report;
    types: { value: string; label: string }[];
    filters: Filters;
    scope: 'all' | 'resources' | 'own';
    filterText: string;
    resources: Option[];
    resourceTypes: Option[];
    departments: Option[];
    users: Option[];
};

const COLORS: Record<string, string> = {
    approved: '#0058f5',
    completed: '#1d8a4d',
    pending: '#d99a00',
    cancelled: '#9aa5b4',
    rejected: '#c62828',
    expired: '#6b7280',
};
const FALLBACK = ['#0058f5', '#0a2260', '#d99a00', '#1d8a4d', '#6a4bb3'];

export default function Reports({
    report,
    types,
    filters,
    scope,
    filterText,
    resources,
    resourceTypes,
    departments,
    users,
}: Props) {
    const params = {
        type: report.type,
        from: filters.from,
        to: filters.to,
        resource: filters.resource,
        resource_type: filters.resource_type,
        department: filters.department,
        user: filters.user,
        status: filters.status,
        group: filters.group,
    };
    const initial = {
        type: report.type,
        from: filters.from,
        to: filters.to,
        resource: filters.resource ? String(filters.resource) : '',
        resource_type: filters.resource_type
            ? String(filters.resource_type)
            : '',
        department: filters.department ? String(filters.department) : '',
        user: filters.user ? String(filters.user) : '',
        status: filters.status ?? '',
        group: filters.group,
    };

    return (
        <>
            <Head title="Reports" />
            <PageHeader
                title="Reports and analytics"
                badges={
                    <span className="text-sm text-muted-foreground">
                        {scope === 'all'
                            ? 'All resources'
                            : scope === 'resources'
                              ? 'Resources you manage'
                              : 'Your own bookings'}
                    </span>
                }
                actions={
                    <div className="no-print flex gap-2">
                        <a
                            href={appUrl(
                                `/reports/export${query({ ...params, format: 'pdf' })}`,
                            )}
                            className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                        >
                            <FileText className="size-4" /> PDF
                        </a>
                        <a
                            href={appUrl(
                                `/reports/export${query({ ...params, format: 'xlsx' })}`,
                            )}
                            className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                        >
                            <FileSpreadsheet className="size-4" /> Excel
                        </a>
                        <Button
                            variant="outline"
                            onClick={() => window.print()}
                        >
                            <Printer className="size-4" /> Print
                        </Button>
                    </div>
                }
            />
            <Panel className="no-print mb-3">
                <FilterBar url={appUrl('/reports')} initial={initial}>
                    {(v, set) => (
                        <>
                            <FilterField label="Report">
                                <Select
                                    value={v.type}
                                    onChange={(e) =>
                                        set('type', e.target.value)
                                    }
                                    className="w-60"
                                >
                                    {types.map((t) => (
                                        <option key={t.value} value={t.value}>
                                            {t.label}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="From">
                                <TextInput
                                    type="date"
                                    value={v.from}
                                    onChange={(e) =>
                                        set('from', e.target.value)
                                    }
                                />
                            </FilterField>
                            <FilterField label="To">
                                <TextInput
                                    type="date"
                                    value={v.to}
                                    onChange={(e) => set('to', e.target.value)}
                                />
                            </FilterField>
                            <FilterField label="Resource type">
                                <Select
                                    value={v.resource_type}
                                    onChange={(e) =>
                                        set('resource_type', e.target.value)
                                    }
                                >
                                    <option value="">All</option>
                                    {resourceTypes.map((t) => (
                                        <option key={t.id} value={t.id}>
                                            {t.name}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="Resource">
                                <Select
                                    value={v.resource}
                                    onChange={(e) =>
                                        set('resource', e.target.value)
                                    }
                                >
                                    <option value="">All</option>
                                    {resources.map((r) => (
                                        <option key={r.id} value={r.id}>
                                            {r.name}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            {departments.length > 0 && (
                                <FilterField label="Department">
                                    <Select
                                        value={v.department}
                                        onChange={(e) =>
                                            set('department', e.target.value)
                                        }
                                    >
                                        <option value="">All</option>
                                        {departments.map((d) => (
                                            <option key={d.id} value={d.id}>
                                                {d.name}
                                            </option>
                                        ))}
                                    </Select>
                                </FilterField>
                            )}
                            {users.length > 0 && (
                                <FilterField label="Organizer">
                                    <Select
                                        value={v.user}
                                        onChange={(e) =>
                                            set('user', e.target.value)
                                        }
                                        className="w-44"
                                    >
                                        <option value="">All</option>
                                        {users.map((u) => (
                                            <option key={u.id} value={u.id}>
                                                {u.name}
                                            </option>
                                        ))}
                                    </Select>
                                </FilterField>
                            )}
                            <FilterField label="Status">
                                <Select
                                    value={v.status}
                                    onChange={(e) =>
                                        set('status', e.target.value)
                                    }
                                >
                                    <option value="">Any</option>
                                    {[
                                        'pending',
                                        'approved',
                                        'completed',
                                        'rejected',
                                        'expired',
                                        'cancelled',
                                    ].map((s) => (
                                        <option key={s} value={s}>
                                            {s[0].toUpperCase() + s.slice(1)}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            {report.type === 'summary' && (
                                <FilterField label="Group by">
                                    <Select
                                        value={v.group}
                                        onChange={(e) =>
                                            set('group', e.target.value)
                                        }
                                    >
                                        <option value="day">Day</option>
                                        <option value="week">Week</option>
                                        <option value="month">Month</option>
                                        <option value="year">Year</option>
                                    </Select>
                                </FilterField>
                            )}
                        </>
                    )}
                </FilterBar>
            </Panel>

            <div className="mb-3">
                <h2 className="text-lg font-semibold">{report.title}</h2>
                <p className="text-sm text-muted-foreground">{filterText}</p>
            </div>

            {report.cards.length > 0 && (
                <div className="mb-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {report.cards.map((c) => (
                        <div key={c.label} className="border bg-card px-3 py-2">
                            <p className="text-xs text-muted-foreground">
                                {c.label}
                            </p>
                            <p className="text-xl font-semibold tabular-nums">
                                {c.value}
                            </p>
                        </div>
                    ))}
                </div>
            )}

            {report.chart && report.rows.length > 0 && (
                <Panel className="mb-3">
                    <PanelBody>
                        <div className="h-72">
                            <ResponsiveContainer width="100%" height="100%">
                                <BarChart
                                    data={report.rows}
                                    margin={{
                                        top: 4,
                                        right: 8,
                                        left: -8,
                                        bottom: 0,
                                    }}
                                >
                                    <CartesianGrid
                                        stroke="#e5e9f0"
                                        vertical={false}
                                    />
                                    <XAxis
                                        dataKey={report.chart.x}
                                        tick={{ fontSize: 11 }}
                                    />
                                    <YAxis tick={{ fontSize: 11 }} />
                                    <Tooltip />
                                    <Legend wrapperStyle={{ fontSize: 12 }} />
                                    {report.chart.series.map((s, i) => (
                                        <Bar
                                            key={s.key}
                                            dataKey={s.key}
                                            name={s.label}
                                            stackId={
                                                report.chart!.stacked
                                                    ? 'a'
                                                    : undefined
                                            }
                                            fill={
                                                COLORS[s.key] ??
                                                FALLBACK[i % FALLBACK.length]
                                            }
                                        />
                                    ))}
                                </BarChart>
                            </ResponsiveContainer>
                        </div>
                    </PanelBody>
                </Panel>
            )}

            <Panel className="mb-3">
                <ReportTable table={report} totals={report.totals} />
            </Panel>

            {report.extra && (
                <Panel className="mb-3">
                    <PanelHeader title={report.extra.title ?? ''} />
                    <ReportTable table={report.extra} totals={null} />
                </Panel>
            )}

            {report.notes.length > 0 && (
                <ul className="list-disc pl-5 text-xs text-muted-foreground">
                    {report.notes.map((n) => (
                        <li key={n}>{n}</li>
                    ))}
                </ul>
            )}
        </>
    );
}

function ReportTable({ table, totals }: { table: Table; totals: Row | null }) {
    if (table.rows.length === 0) {
        return (
            <p className="px-3 py-8 text-center text-sm text-muted-foreground">
                No data for these filters.
            </p>
        );
    }
    return (
        <DataTable>
            <thead>
                <tr>
                    {table.columns.map((c) => (
                        <th
                            key={c.key}
                            className={c.align === 'right' ? 'text-right' : ''}
                        >
                            {c.label}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody>
                {table.rows.map((r, i) => (
                    <tr key={i}>
                        {table.columns.map((c) => (
                            <td
                                key={c.key}
                                className={
                                    c.align === 'right'
                                        ? 'text-right tabular-nums'
                                        : ''
                                }
                            >
                                {r[c.key] ?? '—'}
                            </td>
                        ))}
                    </tr>
                ))}
            </tbody>
            {totals && (
                <tfoot>
                    <tr className="bg-muted font-semibold">
                        {table.columns.map((c) => (
                            <td
                                key={c.key}
                                className={`border-t px-3 py-2 ${c.align === 'right' ? 'text-right tabular-nums' : ''}`}
                            >
                                {totals[c.key] ?? ''}
                            </td>
                        ))}
                    </tr>
                </tfoot>
            )}
        </DataTable>
    );
}
