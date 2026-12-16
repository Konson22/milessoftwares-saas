import { Head, Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, CheckSquare, Users } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { ApproveButton, RejectButton } from '@/components/booking-actions';
import {
    BookingFlags,
    BookingStatusBadge,
    DataTable,
    ErrorList,
    Pagination,
    Select,
} from '@/components/ui';
import type {
    BookingRow,
    LineApproval,
    Option,
    Paginated,
    Problem,
} from '@/types';
import { appUrl } from '@/lib/url';

type Request = BookingRow & {
    purpose: string | null;
    lines: {
        id: number;
        name: string;
        seats: number | null;
        approval: LineApproval;
        approvalLabel: string;
        mine: boolean;
    }[];
    problems: Problem[];
    competing: number;
    decision: {
        status: BookingRow['status'];
        by: string | null;
        at: string | null;
        reason: string | null;
        turnaroundHours: number;
    } | null;
};

type Props = {
    tab: 'pending' | 'decided';
    counts: { pending: number; expired: number };
    resource: number | null;
    resources: Option[];
    requests: Paginated<Request>;
};

export default function Approvals({
    tab,
    counts,
    resource,
    resources,
    requests,
}: Props) {
    const { errors } = usePage().props;

    return (
        <>
            <Head title="Approvals" />
            <PageHeader title="Approvals" />
            {errors.booking && (
                <div className="mb-3">
                    <ErrorList messages={[errors.booking]} />
                </div>
            )}
            <Panel>
                <div className="flex flex-wrap items-center justify-between border-b">
                    <div className="flex" role="tablist">
                        {(['pending', 'decided'] as const).map((t) => (
                            <Link
                                key={t}
                                href={appUrl(
                                    `/approvals?tab=${t}${resource ? `&resource=${resource}` : ''}`,
                                )}
                                role="tab"
                                aria-selected={tab === t}
                                className={`border-b-2 px-3 py-2 text-sm ${tab === t ? 'border-primary font-medium text-primary' : 'border-transparent text-muted-foreground hover:text-foreground'}`}
                            >
                                {t === 'pending'
                                    ? `Pending requests (${counts.pending})`
                                    : 'Previous decisions'}
                            </Link>
                        ))}
                    </div>
                    {counts.expired > 0 && tab === 'pending' && (
                        <span className="px-3 text-xs text-muted-foreground">
                            {counts.expired} request(s) in the last 30 days
                            expired without a decision.
                        </span>
                    )}
                </div>
                <PanelToolbar>
                    <label className="flex items-center gap-2 text-xs text-muted-foreground">
                        Resource
                        <Select
                            className="w-56"
                            value={resource ?? ''}
                            onChange={(e) =>
                                router.get(
                                    appUrl('/approvals'),
                                    {
                                        tab,
                                        resource: e.target.value || undefined,
                                    },
                                    { preserveState: true },
                                )
                            }
                        >
                            <option value="">All my resources</option>
                            {resources.map((h) => (
                                <option key={h.id} value={h.id}>
                                    {h.name}
                                </option>
                            ))}
                        </Select>
                    </label>
                </PanelToolbar>

                {requests.data.length === 0 ? (
                    <EmptyState
                        icon={CheckSquare}
                        title={
                            tab === 'pending'
                                ? 'No requests waiting'
                                : 'No decisions yet'
                        }
                    >
                        {tab === 'pending'
                            ? 'New requests for your resources appear here.'
                            : undefined}
                    </EmptyState>
                ) : tab === 'pending' ? (
                    <ul className="divide-y">
                        {requests.data.map((r) => (
                            <li
                                key={r.id}
                                className="grid gap-2 px-3 py-3 lg:grid-cols-[1fr_auto]"
                            >
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Link
                                            href={appUrl(`/bookings/${r.id}`)}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            {r.reference}
                                        </Link>
                                        <span className="font-medium">
                                            {r.title}
                                        </span>
                                        <BookingFlags booking={r} />
                                    </div>
                                    <p className="text-sm">
                                        <strong>{r.dateLabel}</strong>,{' '}
                                        {r.start}–
                                        {r.multiDay
                                            ? `${r.endDateLabel} ${r.end}`
                                            : r.end}
                                        {r.participants !== null && (
                                            <>
                                                {' '}
                                                ·{' '}
                                                <Users className="inline size-3.5" />{' '}
                                                {r.participants}
                                            </>
                                        )}
                                    </p>
                                    <ul className="mt-1 flex flex-wrap gap-1 text-xs">
                                        {r.lines.map((l) => (
                                            <li
                                                key={l.id}
                                                className="badge"
                                                data-tone={
                                                    l.mine
                                                        ? 'pending'
                                                        : undefined
                                                }
                                            >
                                                {l.name}
                                                {l.seats !== null &&
                                                r.participants !== null &&
                                                r.participants > l.seats ? (
                                                    <span className="text-red-700">
                                                        {' '}
                                                        (seats {l.seats})
                                                    </span>
                                                ) : null}{' '}
                                                ·{' '}
                                                {l.mine
                                                    ? 'Yours to decide'
                                                    : l.approvalLabel}
                                            </li>
                                        ))}
                                    </ul>
                                    <p className="text-xs text-muted-foreground">
                                        {r.organizer?.name}
                                        {r.department &&
                                            ` · ${r.department.name}`}{' '}
                                        · requested {r.createdAt}
                                    </p>
                                    {r.purpose && (
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            {r.purpose}
                                        </p>
                                    )}
                                    {r.problems.length > 0 ? (
                                        <div className="mt-1 text-sm text-red-800">
                                            {r.problems.map((p) => (
                                                <p
                                                    key={p.message}
                                                    className="flex items-start gap-1.5"
                                                >
                                                    <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />{' '}
                                                    {p.message}
                                                </p>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="mt-1 text-xs text-emerald-800">
                                            Available: no confirmed booking or
                                            block overlaps.
                                        </p>
                                    )}
                                    {r.competing > 0 && (
                                        <p className="text-xs text-amber-800">
                                            {r.competing} other pending
                                            request(s) overlap; approving this
                                            one rules them out.
                                        </p>
                                    )}
                                </div>
                                <div className="flex items-start gap-2">
                                    <ApproveButton
                                        id={r.id}
                                        reference={r.reference}
                                    />
                                    <RejectButton
                                        id={r.id}
                                        reference={r.reference}
                                    />
                                </div>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <DataTable>
                        <thead>
                            <tr>
                                <th>Reference</th>
                                <th>Booking</th>
                                <th>Date</th>
                                <th>Resources</th>
                                <th>Decision</th>
                                <th>By</th>
                                <th>When</th>
                                <th className="text-right">Time to decide</th>
                                <th>Reason / note</th>
                            </tr>
                        </thead>
                        <tbody>
                            {requests.data.map((r) => (
                                <tr key={r.id}>
                                    <td>
                                        <Link
                                            href={appUrl(`/bookings/${r.id}`)}
                                            className="text-primary hover:underline"
                                        >
                                            {r.reference}
                                        </Link>
                                    </td>
                                    <td>{r.title}</td>
                                    <td className="whitespace-nowrap">
                                        {r.dateLabel} {r.start}
                                    </td>
                                    <td>{r.resourceLabel}</td>
                                    <td>
                                        <BookingStatusBadge
                                            status={r.decision!.status}
                                        />
                                    </td>
                                    <td>{r.decision!.by}</td>
                                    <td className="whitespace-nowrap">
                                        {r.decision!.at}
                                    </td>
                                    <td className="text-right tabular-nums">
                                        {r.decision!.turnaroundHours} h
                                    </td>
                                    <td className="text-xs">
                                        {r.decision!.reason}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </DataTable>
                )}
                <Pagination page={requests} />
            </Panel>
        </>
    );
}
