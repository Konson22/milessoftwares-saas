import { Head, Link } from '@inertiajs/react';
import {
    Building2,
    CalendarCheck,
    CalendarClock,
    CalendarPlus,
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
                actions={
                    props.canBook && (
                        <Link
                            href={appUrl('/bookings/create')}
                            className="inline-flex h-8 items-center gap-1.5 bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                        >
                            <CalendarPlus className="size-4" aria-hidden /> New
                            booking
                        </Link>
                    )
                }
            />

            <div
                className={`grid gap-3 ${isOps ? 'grid-cols-2 lg:grid-cols-4' : 'grid-cols-2 lg:grid-cols-4'}`}
            >
                {props.stats.map((s) => (
                    <StatCard
                        key={s.key}
                        label={s.label}
                        value={s.value}
                        icon={ICONS[s.key] ?? CalendarCheck}
                        accent={
                            s.key === 'pending'
                                ? 'amber'
                                : s.key === 'completed'
                                  ? 'emerald'
                                  : s.key === 'occupied'
                                    ? 'violet'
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
            <PanelHeader
                title="Availability now"
                description="Calculated from bookings, opening hours and blocks"
            />
            {resources.length === 0 ? (
                <EmptyState icon={Building2} title="No resources yet" />
            ) : (
                <ul className="max-h-[32rem] divide-y overflow-y-auto">
                    {resources.map((h) => (
                        <li
                            key={h.id}
                            className="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                        >
                            <div className="min-w-0">
                                <Link
                                    href={appUrl(`/resources/${h.id}`)}
                                    className="font-medium hover:text-primary hover:underline"
                                >
                                    {h.name}
                                </Link>
                                <p className="text-xs text-muted-foreground">
                                    {h.type}
                                    {h.pooled
                                        ? ` · ${h.availability.free ?? h.quantity} of ${h.quantity} free`
                                        : h.seats
                                          ? ` · ${h.seats} seats`
                                          : ''}{' '}
                                    · {h.availability.detail}
                                </p>
                            </div>
                            <div className="flex items-center gap-2">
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
                        <p className="text-muted-foreground">{b.dateLabel}</p>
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

function Operations(props: Props) {
    const [period, setPeriod] = useState<'weekly' | 'monthly'>('weekly');
    const trend = (period === 'weekly' ? props.weekly : props.monthly) ?? [];

    return (
        <div className="mt-3 grid gap-3 xl:grid-cols-3">
            <div className="grid gap-3 xl:col-span-2">
                <Panel>
                    <PanelHeader
                        title="Today's meeting schedule"
                        actions={
                            <Link
                                href={appUrl('/calendar?view=timeGridDay')}
                                className="text-xs text-primary hover:underline"
                            >
                                Open calendar
                            </Link>
                        }
                    />
                    <BookingList
                        items={props.schedule ?? []}
                        empty="No approved meetings today."
                    />
                </Panel>

                <Panel>
                    <PanelHeader
                        title="Booking trends"
                        description="Bookings by meeting date"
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
                        <div className="h-64">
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
                                        name="Not held (cancelled, rejected, expired)"
                                        stackId="a"
                                        fill="#9aa5b4"
                                    />
                                </BarChart>
                            </ResponsiveContainer>
                        </div>
                    </PanelBody>
                </Panel>

                <div className="grid gap-3 lg:grid-cols-2">
                    <Panel>
                        <PanelHeader
                            title="Pending approval requests"
                            actions={
                                <Link
                                    href={appUrl('/approvals')}
                                    className="text-xs text-primary hover:underline"
                                >
                                    Review all
                                </Link>
                            }
                        />
                        <BookingList
                            items={props.pending ?? []}
                            empty="Nothing waiting for approval."
                        />
                    </Panel>
                    <Panel>
                        <PanelHeader title="Upcoming reservations" />
                        <BookingList
                            items={props.upcoming ?? []}
                            empty="No upcoming approved reservations."
                        />
                    </Panel>
                </div>
            </div>

            <div className="grid content-start gap-3">
                <AvailabilityPanel
                    resources={props.resources}
                    canBook={props.canBook}
                />

                <Panel>
                    <PanelHeader
                        title="Utilization this month"
                        description="Reserved unit-hours ÷ available unit-hours"
                    />
                    <PanelBody>
                        {(props.utilization ?? []).length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No data.
                            </p>
                        ) : (
                            <div className="grid gap-3">
                                {(props.utilization ?? []).map((u) => (
                                    <div key={u.resource}>
                                        <div className="flex justify-between text-xs">
                                            <span className="font-medium">
                                                {u.resource}
                                            </span>
                                            <span className="tabular-nums">
                                                {u.utilization}% · {u.reserved}{' '}
                                                of {u.available} h
                                            </span>
                                        </div>
                                        <div
                                            className="mt-1 h-2.5 bg-muted"
                                            role="meter"
                                            aria-valuenow={u.utilization}
                                            aria-valuemin={0}
                                            aria-valuemax={100}
                                            aria-label={`${u.resource} utilization`}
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

                {(props.blocks ?? []).length > 0 && (
                    <Panel>
                        <PanelHeader title="Upcoming unavailability" />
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
                                    <p className="text-xs">
                                        {b.from} → {b.to}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </Panel>
                )}

                <Panel>
                    <PanelHeader title="Recent booking activity" />
                    {(props.activity ?? []).length === 0 ? (
                        <p className="px-3 py-6 text-center text-sm text-muted-foreground">
                            No activity yet.
                        </p>
                    ) : (
                        <ul className="divide-y text-sm">
                            {props.activity!.map((a) => (
                                <li key={a.id} className="px-3 py-2">
                                    <Link
                                        href={appUrl(
                                            `/bookings/${a.bookingId}`,
                                        )}
                                        className="font-medium hover:underline"
                                    >
                                        {a.label}
                                    </Link>{' '}
                                    <span className="text-muted-foreground">
                                        {humanAction(a.action).replace(
                                            'Booking: ',
                                            '',
                                        )}
                                    </span>
                                    <p className="text-xs text-muted-foreground">
                                        {a.by} ·{' '}
                                        <span title={a.at}>{a.ago}</span>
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
                                <Link
                                    href={appUrl('/calendar')}
                                    className="inline-flex h-8 items-center border bg-white px-3 text-sm hover:bg-accent"
                                >
                                    Calendar
                                </Link>
                                <Link
                                    href={appUrl('/bookings/create')}
                                    className="inline-flex h-8 items-center bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                                >
                                    Quick booking
                                </Link>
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
