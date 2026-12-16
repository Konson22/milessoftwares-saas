import { Head, Link } from '@inertiajs/react';
import {
    Building2,
    CalendarCheck,
    CalendarClock,
    CheckCircle2,
    DoorOpen,
    Gauge,
    Hourglass,
    Users,
} from 'lucide-react';
import { useState } from 'react';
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
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import {
    AvailabilityBadge,
    BookingFlags,
    BookingStatusBadge,
    ButtonLink,
    DataTable,
} from '@/components/ui';
import { humanAction } from '@/lib/format';
import type { Availability, BookingRow, ResourceSummary } from '@/types';
import { appUrl } from '@/lib/url';

type Stat = { key: string; label: string; value: number | string };
type Trend = {
    label: string;
    confirmed: number;
    pending: number;
    cancelled: number;
};

type Props = {
    mode: 'operations' | 'staff';
    resources: (ResourceSummary & { availability: Availability })[];
    today: string;
    canBook: boolean;
    stats: Stat[];
    // staff
    upcoming?: BookingRow[];
    notifications?: {
        id: string;
        title: string;
        message: string;
        read: boolean;
        ago: string;
        bookingId: number | null;
    }[];
    // operations
    schedule?: BookingRow[];
    pending?: BookingRow[];
    blocks?: {
        id: number;
        resource: string;
        resourceId: number;
        title: string;
        reason: string;
        from: string;
        to: string;
    }[];
    weekly?: Trend[];
    monthly?: Trend[];
    utilization?: {
        resource: string;
        utilization: number;
        reserved: number;
        available: number;
    }[];
    activity?: {
        id: number;
        action: string;
        label: string;
        bookingId: number;
        by: string;
        at: string;
        ago: string;
    }[];
};

const ICONS: Record<string, typeof Building2> = {
    resources: Building2,
    available: DoorOpen,
    occupied: Users,
    today: CalendarCheck,
    pending: Hourglass,
    upcoming: CalendarClock,
    completed: CheckCircle2,
    utilization: Gauge,
};

const LINKS: Record<string, string> = {
    resources: appUrl('/resources'),
    available: appUrl('/resources'),
    occupied: appUrl('/resources'),
    today: appUrl('/calendar?view=timeGridDay'),
    pending: appUrl('/approvals'),
    upcoming: appUrl('/calendar'),
    completed: appUrl('/bookings?status=completed'),
    utilization: appUrl('/reports?type=utilization'),
};

export default function Dashboard(props: Props) {
    const isOps = props.mode === 'operations';

    return (
        <>
            <Head title="Dashboard" />
            <PageHeader
                title="Dashboard"
                badges={
                    <span className="text-sm text-muted-foreground">
                        {props.today}
                    </span>
                }
            />

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {props.stats.map((s) => (
                    <StatCard
                        key={s.key}
                        label={s.label}
                        value={s.value}
                        icon={ICONS[s.key] ?? CalendarCheck}
                        accent={
                            s.key === 'pending' && Number(s.value) > 0
                                ? 'amber'
                                : s.key === 'completed'
                                  ? 'emerald'
                                  : 'blue'
                        }
                        href={
                            isOps
                                ? LINKS[s.key]
                                : s.key === 'pending'
                                  ? appUrl('/my-bookings?tab=pending')
                                  : s.key === 'available'
                                    ? appUrl('/resources')
                                    : appUrl('/my-bookings')
                        }
                    />
                ))}
            </div>

            {isOps ? <Operations {...props} /> : <Staff {...props} />}
        </>
    );
}

function AvailabilityPanel({
    resources,
    canBook,
}: {
    resources: Props['resources'];
    canBook: boolean;
}) {
    return (
        <Panel>
            <PanelHeader title="Availability now" />
            {resources.length === 0 ? (
                <EmptyState icon={Building2} title="No resources yet" />
            ) : (
                <ul className="max-h-[26rem] divide-y overflow-y-auto">
                    {resources.map((h) => (
                        <li
                            key={h.id}
                            className="flex items-center justify-between gap-2 px-3 py-2"
                        >
                            <div className="min-w-0">
                                <Link
                                    href={appUrl(`/resources/${h.id}`)}
                                    className="font-medium hover:text-primary hover:underline"
                                >
                                    {h.name}
                                </Link>
                                <p className="truncate text-xs text-muted-foreground">
                                    {h.type}
                                    {h.pooled
                                        ? ` · ${h.availability.free ?? h.quantity} of ${h.quantity} free`
                                        : h.seats
                                          ? ` · ${h.seats} seats`
                                          : ''}{' '}
                                    · {h.availability.detail}
                                </p>
                            </div>
                            <div className="flex shrink-0 items-center gap-2">
                                <AvailabilityBadge
                                    availability={h.availability}
                                />
                                {canBook && h.status === 'active' && (
                                    <Link
                                        href={appUrl(
                                            `/bookings/create?resource=${h.id}`,
                                        )}
                                        className="text-xs text-primary hover:underline"
                                    >
                                        Book
                                    </Link>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

function BookingList({
    items,
    empty,
    showResources = true,
}: {
    items: BookingRow[];
    empty: string;
    showResources?: boolean;
}) {
    if (items.length === 0) {
        return (
            <p className="px-3 py-6 text-center text-sm text-muted-foreground">
                {empty}
            </p>
        );
    }

    return (
        <ul className="divide-y">
            {items.map((b) => (
                <li key={b.id} className="flex items-start gap-3 px-3 py-2">
                    <div className="w-24 shrink-0 text-xs tabular-nums">
                        <p className="font-medium">
                            {b.start}–{b.end}
                        </p>
                        <p className="text-muted-foreground">
                            {b.dateLabel}
                            {b.multiDay && ` → ${b.endDateLabel}`}
                        </p>
                    </div>
                    <div className="min-w-0 flex-1">
                        {b.visibility === 'full' ? (
                            <Link
                                href={appUrl(`/bookings/${b.id}`)}
                                className="font-medium hover:text-primary hover:underline"
                            >
                                {b.title}
                            </Link>
                        ) : (
                            <span className="font-medium">{b.title}</span>
                        )}{' '}
                        <BookingFlags booking={b} />
                        <p className="truncate text-xs text-muted-foreground">
                            {showResources && b.resourceLabel}
                            {b.organizer && ` · ${b.organizer.name}`}
                            {b.participants && ` · ${b.participants} people`}
                        </p>
                    </div>
                    <BookingStatusBadge status={b.status} />
                </li>
            ))}
        </ul>
    );
}

/** Requests waiting for a decision, one row each, with the way to review it. */
function PendingTable({ items }: { items: BookingRow[] }) {
    return (
        <DataTable>
            <thead>
                <tr>
                    <th>When</th>
                    <th>Booking</th>
                    <th>Resources</th>
                    <th>Organizer</th>
                    <th className="text-right">People</th>
                    <th>
                        <span className="sr-only">Action</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                {items.map((b) => (
                    <tr key={b.id}>
                        <td className="whitespace-nowrap tabular-nums">
                            {b.dateLabel}
                            {b.multiDay && ` → ${b.endDateLabel}`}
                            <p className="text-xs text-muted-foreground">
                                {b.start}–{b.end}
                            </p>
                        </td>
                        <td>
                            <Link
                                href={appUrl(`/bookings/${b.id}`)}
                                className="font-medium hover:text-primary hover:underline"
                            >
                                {b.title}
                            </Link>{' '}
                            <BookingFlags booking={b} />
                            <p className="text-xs text-muted-foreground tabular-nums">
                                {b.reference}
                                {b.department && ` · ${b.department.name}`}
                            </p>
                        </td>
                        <td>{b.resourceLabel}</td>
                        <td className="whitespace-nowrap">
                            {b.organizer?.name ?? '—'}
                        </td>
                        <td className="text-right tabular-nums">
                            {b.participants ?? '—'}
                        </td>
                        <td className="text-right">
                            <ButtonLink
                                href={appUrl(`/bookings/${b.id}`)}
                                variant="outline"
                                size="sm"
                            >
                                Review
                            </ButtonLink>
                        </td>
                    </tr>
                ))}
            </tbody>
        </DataTable>
    );
}

function Operations(props: Props) {
    const [period, setPeriod] = useState<'weekly' | 'monthly'>('weekly');
    const trend = (period === 'weekly' ? props.weekly : props.monthly) ?? [];
    const pending = props.pending ?? [];

    return (
        <>
            {pending.length > 0 && (
                <Panel className="mt-3">
                    <PanelHeader
                        title="Waiting for your decision"
                        description="Requests not yet approved; the slot is not held until they are"
                        actions={
                            <Link
                                href={appUrl('/approvals')}
                                className="text-xs text-primary hover:underline"
                            >
                                Open approvals
                            </Link>
                        }
                    />
                    <PendingTable items={pending} />
                </Panel>
            )}
            <div className="mt-3 grid items-start gap-3 xl:grid-cols-3">
                <div className="grid content-start gap-3 xl:col-span-2">
                    <Panel>
                        <PanelHeader
                            title="Today"
                            actions={
                                <Link
                                    href={appUrl('/calendar?view=timeGridDay')}
                                    className="text-xs text-primary hover:underline"
                                >
                                    Day view
                                </Link>
                            }
                        />
                        <BookingList
                            items={props.schedule ?? []}
                            empty="Nothing booked for today."
                        />
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title="Coming up"
                            actions={
                                <Link
                                    href={appUrl('/calendar')}
                                    className="text-xs text-primary hover:underline"
                                >
                                    Calendar
                                </Link>
                            }
                        />
                        <BookingList
                            items={props.upcoming ?? []}
                            empty="No approved bookings coming up."
                        />
                    </Panel>
                </div>

                <div className="grid content-start gap-3">
                    <AvailabilityPanel
                        resources={props.resources}
                        canBook={props.canBook}
                    />

                    {(props.blocks ?? []).length > 0 && (
                        <Panel>
                            <PanelHeader title="Out of use" />
                            <ul className="divide-y text-sm">
                                {props.blocks!.map((b) => (
                                    <li key={b.id} className="px-3 py-2">
                                        <Link
                                            href={appUrl(
                                                `/resources/${b.resourceId}`,
                                            )}
                                            className="font-medium hover:underline"
                                        >
                                            {b.resource}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {b.reason}: {b.title}
                                        </p>
                                        <p className="text-xs tabular-nums">
                                            {b.from} → {b.to}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}

                    <Panel>
                        <PanelHeader title="Recent activity" />
                        {(props.activity ?? []).length === 0 ? (
                            <p className="px-3 py-4 text-sm text-muted-foreground">
                                No activity yet.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {props.activity!.map((a) => (
                                    <li
                                        key={a.id}
                                        className="flex items-baseline justify-between gap-2 px-3 py-1.5"
                                    >
                                        <span className="min-w-0 truncate">
                                            <Link
                                                href={appUrl(
                                                    `/bookings/${a.bookingId}`,
                                                )}
                                                className="font-medium tabular-nums hover:underline"
                                            >
                                                {a.label}
                                            </Link>{' '}
                                            {humanAction(a.action)
                                                .replace('Booking: ', '')
                                                .toLowerCase()}
                                        </span>
                                        <span
                                            className="shrink-0 text-xs text-muted-foreground"
                                            title={`${a.by}, ${a.at}`}
                                        >
                                            {a.ago}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                </div>
            </div>

            <div className="mt-3 grid items-start gap-3 xl:grid-cols-3">
                <Panel className="xl:col-span-2">
                    <PanelHeader
                        title="Bookings over time"
                        description="By the date of the booking"
                        actions={
                            <div
                                className="flex border text-xs"
                                role="group"
                                aria-label="Period"
                            >
                                {(['weekly', 'monthly'] as const).map((p) => (
                                    <button
                                        key={p}
                                        type="button"
                                        onClick={() => setPeriod(p)}
                                        aria-pressed={period === p}
                                        className={`px-2 py-1 ${period === p ? 'bg-primary text-white' : 'bg-white hover:bg-accent'}`}
                                    >
                                        {p === 'weekly' ? 'Weekly' : 'Monthly'}
                                    </button>
                                ))}
                            </div>
                        }
                    />
                    <PanelBody>
                        <div className="h-52">
                            <ResponsiveContainer width="100%" height="100%">
                                <BarChart
                                    data={trend}
                                    margin={{
                                        top: 4,
                                        right: 8,
                                        left: -16,
                                        bottom: 0,
                                    }}
                                >
                                    <CartesianGrid
                                        stroke="#e5e9f0"
                                        vertical={false}
                                    />
                                    <XAxis
                                        dataKey="label"
                                        tick={{ fontSize: 11 }}
                                    />
                                    <YAxis
                                        allowDecimals={false}
                                        tick={{ fontSize: 11 }}
                                    />
                                    <Tooltip />
                                    <Legend wrapperStyle={{ fontSize: 12 }} />
                                    <Bar
                                        dataKey="confirmed"
                                        name="Approved / completed"
                                        stackId="a"
                                        fill="#0058f5"
                                    />
                                    <Bar
                                        dataKey="pending"
                                        name="Pending"
                                        stackId="a"
                                        fill="#d99a00"
                                    />
                                    <Bar
                                        dataKey="cancelled"
                                        name="Not held"
                                        stackId="a"
                                        fill="#9aa5b4"
                                    />
                                </BarChart>
                            </ResponsiveContainer>
                        </div>
                    </PanelBody>
                </Panel>

                <Panel>
                    <PanelHeader
                        title="Use this month"
                        description="Hours booked out of hours open"
                        actions={
                            <Link
                                href={appUrl('/reports?type=utilization')}
                                className="text-xs text-primary hover:underline"
                            >
                                Report
                            </Link>
                        }
                    />
                    <PanelBody>
                        {(props.utilization ?? []).length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No bookings this month yet.
                            </p>
                        ) : (
                            <div className="grid gap-2.5">
                                {(props.utilization ?? []).map((u) => (
                                    <div key={u.resource}>
                                        <div className="flex justify-between gap-2 text-xs">
                                            <span className="truncate font-medium">
                                                {u.resource}
                                            </span>
                                            <span
                                                className="shrink-0 tabular-nums"
                                                title={`${u.reserved} of ${u.available} h`}
                                            >
                                                {u.utilization}%
                                            </span>
                                        </div>
                                        <div
                                            className="mt-1 h-1.5 bg-muted"
                                            role="meter"
                                            aria-valuenow={u.utilization}
                                            aria-valuemin={0}
                                            aria-valuemax={100}
                                            aria-label={`${u.resource} use`}
                                        >
                                            <div
                                                className="h-full bg-primary"
                                                style={{
                                                    width: `${Math.min(100, u.utilization)}%`,
                                                }}
                                            />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </PanelBody>
                </Panel>
            </div>
        </>
    );
}

function Staff(props: Props) {
    return (
        <div className="mt-3 grid gap-3 xl:grid-cols-3">
            <div className="grid content-start gap-3 xl:col-span-2">
                <Panel>
                    <PanelHeader
                        title="My upcoming meetings and requests"
                        actions={
                            <Link
                                href={appUrl('/my-bookings')}
                                className="text-xs text-primary hover:underline"
                            >
                                My bookings
                            </Link>
                        }
                    />
                    <BookingList
                        items={props.upcoming ?? []}
                        empty="You have no upcoming bookings."
                    />
                </Panel>
                {props.canBook && (
                    <Panel>
                        <PanelBody className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p className="font-medium">Need a room?</p>
                                <p className="text-sm text-muted-foreground">
                                    Check the calendar for free slots, or go
                                    straight to the booking form.
                                </p>
                            </div>
                            <div className="flex gap-2">
                                <ButtonLink
                                    href={appUrl('/calendar')}
                                    variant="outline"
                                >
                                    Calendar
                                </ButtonLink>
                                <ButtonLink href={appUrl('/bookings/create')}>
                                    Quick booking
                                </ButtonLink>
                            </div>
                        </PanelBody>
                    </Panel>
                )}
            </div>
            <div className="grid content-start gap-3">
                <AvailabilityPanel
                    resources={props.resources}
                    canBook={props.canBook}
                />
                <Panel>
                    <PanelHeader
                        title="Recent notifications"
                        actions={
                            <Link
                                href={appUrl('/notifications')}
                                className="text-xs text-primary hover:underline"
                            >
                                All
                            </Link>
                        }
                    />
                    {(props.notifications ?? []).length === 0 ? (
                        <p className="px-3 py-6 text-center text-sm text-muted-foreground">
                            No notifications.
                        </p>
                    ) : (
                        <ul className="divide-y text-sm">
                            {props.notifications!.map((n) => (
                                <li key={n.id} className="px-3 py-2">
                                    <p
                                        className={
                                            n.read ? '' : 'font-semibold'
                                        }
                                    >
                                        {n.title}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {n.ago}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </div>
    );
}
