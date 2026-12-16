import { CalendarRange, Download, Printer } from 'lucide-react';
import type { ReactNode } from 'react';
import { Head, router } from '@inertiajs/react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { SelectField, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { Option } from '@/lib/logbook';
import { bookings as bookingsReport } from '@/routes/reports';
import { exportMethod } from '@/routes/reports/bookings';

export type BookingTiles = {
    now: {
        out: number;
        overdue: number;
        awaitingConfirmation: number;
        awaitingDecision: number;
        awaitingAllocation: number;
    };
    coming: { today: number; week: number; flagged: number };
};

type Filters = {
    from: string;
    to: string;
    category: string;
    department: string;
};
type Section =
    'requests' | 'reservations' | 'usage' | 'returns' | 'availability';
type Row = Record<string, string | number | boolean | null>;

type Props = {
    filters: Filters;
    canExport: boolean;
    categories: Option[];
    departments: Option[];
    report: {
        period: { from: string; to: string; hours: number };
        wide: boolean;
        requests: {
            total: number;
            approvalRate: number | null;
            medianDecisionHours: number | null;
            byStatus: { status: string; label: string; count: number }[];
            byDepartment: {
                department: string;
                requests: number;
                approved: number;
                rejected: number;
            }[];
            rows: Row[];
        };
        reservations: {
            total: number;
            future: number;
            flagged: number;
            byKind: {
                kind: string;
                count: number;
                hours: number;
                cancelled: number;
                expired: number;
            }[];
            rows: Row[];
        } | null;
        usage: {
            reserved: number;
            actual: number;
            ratio: number | null;
            noShows: number;
            rows: Row[];
        } | null;
        returns: {
            total: number;
            returned: number;
            onTime: number;
            lateReturned: number;
            stillOut: number;
            overdueNow: number;
            lost: number;
            medianLateHours: number | null;
            outcomes: { outcome: string; label: string; count: number }[];
            byHolder: {
                holder: string;
                checkouts: number;
                late: number;
                issues: number;
            }[];
            rows: Row[];
        } | null;
        availability: {
            assets: number;
            restrictedNow: number;
            heldShare: number | null;
            rows: Row[];
        } | null;
    };
};

const th = 'px-4 py-2 font-medium';
const td = 'px-4 py-2';

/** A plain table: columns as [key, label, right-aligned?]. */
function Table({
    columns,
    rows,
    empty,
}: {
    columns: [string, string, boolean?][];
    rows: Row[];
    empty: string;
}) {
    if (rows.length === 0) {
        return (
            <PanelBody>
                <p className="text-sm text-muted-foreground">{empty}</p>
            </PanelBody>
        );
    }

    return (
        <div className="max-h-[480px] overflow-auto">
            <table className="w-full text-sm">
                <thead className="sticky top-0 border-b bg-card text-left text-xs text-muted-foreground">
                    <tr>
                        {columns.map(([key, label, right]) => (
                            <th
                                key={key}
                                className={`${th} ${right ? 'text-right' : ''}`}
                            >
                                {label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r, i) => (
                        <tr key={i} className="border-b last:border-0">
                            {columns.map(([key, , right]) => {
                                const v = r[key];
                                return (
                                    <td
                                        key={key}
                                        className={`${td} ${right ? 'text-right tabular-nums' : ''}`}
                                    >
                                        {v === null || v === ''
                                            ? '—'
                                            : typeof v === 'boolean'
                                              ? v
                                                  ? 'Yes'
                                                  : 'No'
                                              : v}
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function Exports({
    section,
    filters,
    show,
}: {
    section: Section;
    filters: Filters;
    show: boolean;
}) {
    if (!show) return null;
    const query = {
        from: filters.from,
        to: filters.to,
        category: filters.category || undefined,
        department: filters.department || undefined,
    };

    return (
        <span className="flex gap-3 text-sm">
            <a
                href={exportMethod({ section, format: 'csv' }, { query }).url}
                className="inline-flex items-center gap-1 text-primary hover:underline"
            >
                <Download className="size-4" /> CSV
            </a>
            <a
                href={exportMethod({ section, format: 'pdf' }, { query }).url}
                className="inline-flex items-center gap-1 text-primary hover:underline"
            >
                <Printer className="size-4" /> PDF
            </a>
        </span>
    );
}

function Facts({ items }: { items: [string, ReactNode][] }) {
    return (
        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {items.map(([label, value]) => (
                <div key={label}>
                    <dt className="text-xs text-muted-foreground">{label}</dt>
                    <dd className="text-lg font-semibold tabular-nums">
                        {value ?? '—'}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

/**
 * Bookings over a period (ADR-0036 phase 5): requests, reservations,
 * usage against what was reserved, custody and returns, availability.
 * Hours and counts only, no amounts. Bookings still ahead are counted
 * apart, never as use.
 */
export default function BookingReport({
    filters,
    canExport,
    categories,
    departments,
    report,
}: Props) {
    const go = (patch: Partial<Filters>) => {
        const next = { ...filters, ...patch };
        router.get(
            bookingsReport().url,
            {
                from: next.from || undefined,
                to: next.to || undefined,
                category: next.category || undefined,
                department: next.department || undefined,
            },
            { preserveState: true, replace: true },
        );
    };
    const { requests, reservations, usage, returns, availability } = report;

    return (
        <>
            <Head title="Booking report" />
            <PageHeader
                title="Booking report"
                description="Requests, reservations, actual use against what was reserved, returns and availability. Hours and counts only."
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
                    label="Category"
                    value={filters.category}
                    onChange={(category) => go({ category })}
                    options={categories}
                    empty="Every category"
                    className="w-56"
                />
                <SelectField
                    label="Department"
                    value={filters.department}
                    onChange={(department) => go({ department })}
                    options={departments}
                    empty="Every department"
                    className="w-56"
                />
            </div>

            <div className="grid gap-6">
                {usage && returns && reservations && (
                    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <StatCard
                            label="Actual of reserved"
                            value={
                                usage.ratio === null ? '—' : `${usage.ratio}%`
                            }
                            hint={`${usage.actual} of ${usage.reserved} hours · ${usage.noShows} not collected`}
                            icon={CalendarRange}
                            accent="blue"
                        />
                        <StatCard
                            label="Returned on time"
                            value={returns.onTime}
                            hint={`${returns.lateReturned} late · ${returns.lost} lost`}
                            icon={CalendarRange}
                            accent={
                                returns.lateReturned > 0 ? 'amber' : 'emerald'
                            }
                        />
                        <StatCard
                            label="Out now"
                            value={returns.stillOut}
                            hint={`${returns.overdueNow} overdue`}
                            icon={CalendarRange}
                            accent={returns.overdueNow > 0 ? 'red' : 'slate'}
                        />
                        <StatCard
                            label="Bookings still ahead"
                            value={reservations.future}
                            hint={`${reservations.flagged} affected by a restriction or maintenance`}
                            icon={CalendarRange}
                            accent={reservations.flagged > 0 ? 'red' : 'slate'}
                        />
                    </div>
                )}

                <Panel>
                    <PanelHeader
                        title={`Requests (${requests.total})`}
                        actions={
                            <Exports
                                section="requests"
                                filters={filters}
                                show={canExport}
                            />
                        }
                    />
                    <PanelBody className="grid gap-4">
                        <Facts
                            items={[
                                [
                                    'Approval rate',
                                    requests.approvalRate === null
                                        ? null
                                        : `${requests.approvalRate}%`,
                                ],
                                [
                                    'Median hours to decide',
                                    requests.medianDecisionHours,
                                ],
                                ...requests.byStatus
                                    .slice(0, 2)
                                    .map((s): [string, ReactNode] => [
                                        s.label,
                                        s.count,
                                    ]),
                            ]}
                        />
                        {requests.byDepartment.length > 0 && (
                            <p className="text-sm text-muted-foreground">
                                {requests.byDepartment
                                    .map(
                                        (d) =>
                                            `${d.department}: ${d.requests} (${d.approved} approved, ${d.rejected} rejected)`,
                                    )
                                    .join(' · ')}
                            </p>
                        )}
                    </PanelBody>
                    <Table
                        empty="No requests over this period."
                        columns={[
                            ['reference', 'Request'],
                            ['requester', 'Requested by'],
                            ['department', 'Department'],
                            ['purpose', 'Purpose'],
                            ['project', 'Project'],
                            ['from', 'From'],
                            ['to', 'To'],
                            ['statusLabel', 'Status'],
                            ['assets', 'Assets', true],
                            ['decisionHours', 'Hours to decide', true],
                        ]}
                        rows={requests.rows}
                    />
                </Panel>

                {!report.wide && (
                    <EmptyState
                        icon={CalendarRange}
                        title="Only your requests are shown"
                    >
                        Reservations, usage, returns and availability are for
                        members who allocate bookings or manage check-outs.
                    </EmptyState>
                )}

                {reservations && (
                    <Panel>
                        <PanelHeader
                            title={`Reservations (${reservations.total})`}
                            actions={
                                <Exports
                                    section="reservations"
                                    filters={filters}
                                    show={canExport}
                                />
                            }
                        />
                        <PanelBody>
                            <Facts
                                items={reservations.byKind.map(
                                    (k): [string, ReactNode] => [
                                        k.kind,
                                        `${k.count} · ${k.hours} h`,
                                    ],
                                )}
                            />
                        </PanelBody>
                        <Table
                            empty="No reservations over this period."
                            columns={[
                                ['asset', 'Asset'],
                                ['kind', 'Kind'],
                                ['statusLabel', 'Status'],
                                ['from', 'From'],
                                ['to', 'To'],
                                ['hours', 'Hours in period', true],
                                ['for', 'For'],
                                ['project', 'Project'],
                                ['flag', 'Affected'],
                            ]}
                            rows={reservations.rows}
                        />
                    </Panel>
                )}

                {usage && (
                    <Panel>
                        <PanelHeader
                            title="Usage: actual against reserved"
                            actions={
                                <Exports
                                    section="usage"
                                    filters={filters}
                                    show={canExport}
                                />
                            }
                        />
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                Bookings that need a check-out, up to now.
                                Checked-out hours run from confirmation to
                                return.
                            </p>
                        </PanelBody>
                        <Table
                            empty="No booked use over this period."
                            columns={[
                                ['asset', 'Asset'],
                                ['category', 'Category'],
                                ['reserved', 'Reserved h', true],
                                ['actual', 'Checked out h', true],
                                ['ratio', 'Actual %', true],
                                ['bookings', 'Bookings', true],
                                ['noShows', 'Not collected', true],
                            ]}
                            rows={usage.rows}
                        />
                    </Panel>
                )}

                {returns && (
                    <Panel>
                        <PanelHeader
                            title={`Custody and returns (${returns.total})`}
                            actions={
                                <Exports
                                    section="returns"
                                    filters={filters}
                                    show={canExport}
                                />
                            }
                        />
                        <PanelBody className="grid gap-4">
                            <Facts
                                items={[
                                    ['Returned', returns.returned],
                                    ['On time', returns.onTime],
                                    [
                                        'Median hours late',
                                        returns.medianLateHours,
                                    ],
                                    ['Lost', returns.lost],
                                ]}
                            />
                            {returns.outcomes.length > 0 && (
                                <p className="text-sm text-muted-foreground">
                                    {returns.outcomes
                                        .map((o) => `${o.label}: ${o.count}`)
                                        .join(' · ')}
                                </p>
                            )}
                        </PanelBody>
                        <Table
                            empty="No check-outs over this period."
                            columns={[
                                ['reference', 'Check-out'],
                                ['asset', 'Asset'],
                                ['holder', 'Holder'],
                                ['releasedAt', 'Out'],
                                ['dueAt', 'Due'],
                                ['returnedAt', 'Returned'],
                                ['statusLabel', 'Status'],
                                ['lateHours', 'Hours late', true],
                                ['outcome', 'Outcome'],
                            ]}
                            rows={returns.rows}
                        />
                    </Panel>
                )}

                {availability && (
                    <Panel>
                        <PanelHeader
                            title={`Availability (${availability.assets} assets)`}
                            actions={
                                <Exports
                                    section="availability"
                                    filters={filters}
                                    show={canExport}
                                />
                            }
                        />
                        <PanelBody>
                            <Facts
                                items={[
                                    [
                                        'Average held',
                                        availability.heldShare === null
                                            ? null
                                            : `${availability.heldShare}%`,
                                    ],
                                    [
                                        'Restricted now',
                                        availability.restrictedNow,
                                    ],
                                ]}
                            />
                        </PanelBody>
                        <Table
                            empty="No assets."
                            columns={[
                                ['asset', 'Asset'],
                                ['category', 'Category'],
                                ['status', 'Status now'],
                                ['held', 'Held h', true],
                                ['heldShare', 'Held %', true],
                                ['maintenance', 'Blocking maintenance h', true],
                                ['restricted', 'Restricted now'],
                            ]}
                            rows={availability.rows}
                        />
                    </Panel>
                )}
            </div>
        </>
    );
}
