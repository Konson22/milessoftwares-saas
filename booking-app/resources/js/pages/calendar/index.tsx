import type {
    DateSelectArg,
    EventClickArg,
    EventContentArg,
    EventSourceFuncArg,
} from '@fullcalendar/core';
import dayGridPlugin from '@fullcalendar/daygrid';
import interactionPlugin from '@fullcalendar/interaction';
import listPlugin from '@fullcalendar/list';
import FullCalendar from '@fullcalendar/react';
import timeGridPlugin from '@fullcalendar/timegrid';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Modal, useModalStack } from '@inertiaui/modal-react';
import { CalendarPlus, LayoutList, Lock, Repeat } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    BookingStatusBadge,
    DefinitionList,
    Select,
    TextInput,
} from '@/components/ui';
import { fromMinutes, isoParts, query, toMinutes } from '@/lib/format';
import { getJson } from '@/lib/http';
import type {
    BookingRow,
    Option,
    ResourceKind,
    ResourceSummary,
} from '@/types';
import { appUrl } from '@/lib/url';

type Props = {
    resources: ResourceSummary[];
    types: { id: number; name: string; kind: ResourceKind }[];
    departments: Option[];
    initial: {
        resource: number | null;
        type: number | null;
        view: string | null;
        date: string | null;
    };
    canBook: boolean;
};

type Selected =
    | { kind: 'booking'; booking: BookingRow }
    | {
          kind: 'block';
          resource: { id: number; name: string };
          units: number | null;
          reason: string;
          title: string;
          notes: string | null;
          startsAt: string;
          endsAt: string;
      };

const VIEWS = [
    'dayGridMonth',
    'timeGridWeek',
    'timeGridDay',
    'listWeek',
    'resources',
] as const;
type View = (typeof VIEWS)[number];

export default function CalendarPage({
    resources,
    types,
    departments,
    initial,
    canBook,
}: Props) {
    const { organization } = usePage().props;
    const [resource, setResource] = useState<string>(
        initial.resource ? String(initial.resource) : '',
    );
    const [type, setType] = useState<string>(
        initial.type ? String(initial.type) : '',
    );
    const [department, setDepartment] = useState('');
    const [status, setStatus] = useState('pending,approved,completed');
    const [search, setSearch] = useState('');
    const [q, setQ] = useState('');
    const [view, setView] = useState<View>(
        VIEWS.includes(initial.view as View)
            ? (initial.view as View)
            : 'timeGridWeek',
    );
    const [date, setDate] = useState<string>(
        initial.date ?? new Date().toISOString().slice(0, 10),
    );
    const [selected, setSelected] = useState<Selected | null>(null);
    const calendar = useRef<FullCalendar>(null);
    const { visitModal } = useModalStack();

    useEffect(() => {
        const t = window.setTimeout(() => setQ(search), 350);
        return () => window.clearTimeout(t);
    }, [search]);

    // Refetch when a filter changes.
    useEffect(() => {
        calendar.current?.getApi().refetchEvents();
    }, [resource, type, department, status, q]);

    useEffect(() => {
        if (view !== 'resources') {
            calendar.current?.getApi().changeView(view);
        }
    }, [view]);

    const fetchEvents = useCallback(
        async (info: EventSourceFuncArg) =>
            getJson<never[]>(
                appUrl(
                    `/calendar/events${query({ start: info.startStr, end: info.endStr, resource, type, department, status, q })}`,
                ),
            ),
        [resource, type, department, status, q],
    );

    const open = (s: Selected) => {
        setSelected(s);
        void visitModal('#calendar-event');
    };

    const onClick = (arg: EventClickArg) => {
        const p = arg.event.extendedProps as Record<string, unknown>;
        if (p.kind === 'block') {
            open({
                kind: 'block',
                resource: p.resource as { id: number; name: string },
                units: (p.units as number | null) ?? null,
                reason: p.reason as string,
                title: arg.event.title,
                notes: (p.notes as string) ?? null,
                startsAt: p.startsAt as string,
                endsAt: p.endsAt as string,
            });
        } else {
            open({ kind: 'booking', booking: p as unknown as BookingRow });
        }
    };

    const onSelect = (arg: DateSelectArg) => {
        if (!canBook) {
            return;
        }
        const start = isoParts(
            arg.startStr.length > 10 ? arg.startStr : `${arg.startStr}T09:00`,
        );
        const end = arg.allDay
            ? { date: start.date, time: '10:00' }
            : isoParts(arg.endStr);
        router.visit(
            appUrl(
                `/bookings/create${query({ resource, date: start.date, start: start.time, end_date: end.date, end: end.time })}`,
            ),
        );
    };

    const resourceName = useMemo(
        () => resources.find((r) => String(r.id) === resource)?.name,
        [resource, resources],
    );
    const listed = type
        ? resources.filter((r) => String(r.typeId) === type)
        : resources;

    return (
        <>
            <Head title="Calendar" />
            <PageHeader
                title="Calendar"
                badges={
                    <span className="text-sm text-muted-foreground">
                        Times in {organization.timezone}
                    </span>
                }
                actions={
                    canBook && (
                        <Link
                            href={appUrl(
                                `/bookings/create${query({ resource })}`,
                            )}
                            className="inline-flex h-8 items-center gap-1.5 bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                        >
                            <CalendarPlus className="size-4" /> New booking
                        </Link>
                    )
                }
            />
            <Panel>
                <PanelToolbar className="flex flex-wrap items-end gap-2">
                    <label className="grid gap-0.5 text-xs text-muted-foreground">
                        Type
                        <Select
                            value={type}
                            onChange={(e) => {
                                setType(e.target.value);
                                setResource('');
                            }}
                            className="w-44"
                        >
                            <option value="">All types</option>
                            {types.map((t) => (
                                <option key={t.id} value={t.id}>
                                    {t.name}
                                </option>
                            ))}
                        </Select>
                    </label>
                    <label className="grid gap-0.5 text-xs text-muted-foreground">
                        Resource
                        <Select
                            value={resource}
                            onChange={(e) => setResource(e.target.value)}
                            className="w-52"
                        >
                            <option value="">All</option>
                            {listed.map((r) => (
                                <option key={r.id} value={r.id}>
                                    {r.name}
                                </option>
                            ))}
                        </Select>
                    </label>
                    <label className="grid gap-0.5 text-xs text-muted-foreground">
                        Department
                        <Select
                            value={department}
                            onChange={(e) => setDepartment(e.target.value)}
                            className="w-48"
                        >
                            <option value="">All</option>
                            {departments.map((d) => (
                                <option key={d.id} value={d.id}>
                                    {d.name}
                                </option>
                            ))}
                        </Select>
                    </label>
                    <label className="grid gap-0.5 text-xs text-muted-foreground">
                        Show
                        <Select
                            value={status}
                            onChange={(e) => setStatus(e.target.value)}
                            className="w-52"
                        >
                            <option value="pending,approved,completed">
                                Confirmed and pending
                            </option>
                            <option value="approved,completed">
                                Confirmed only
                            </option>
                            <option value="pending">Pending only</option>
                            <option value="pending,approved,completed,rejected,cancelled,expired">
                                Everything (incl. cancelled)
                            </option>
                        </Select>
                    </label>
                    <label className="grid gap-0.5 text-xs text-muted-foreground">
                        Search
                        <TextInput
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Booking title"
                            className="w-48"
                        />
                    </label>
                    <div
                        className="ml-auto flex border text-sm"
                        role="group"
                        aria-label="View"
                    >
                        {(
                            [
                                ['timeGridDay', 'Day'],
                                ['timeGridWeek', 'Week'],
                                ['dayGridMonth', 'Month'],
                                ['listWeek', 'List'],
                                ['resources', 'Schedule'],
                            ] as [View, string][]
                        ).map(([v, label]) => (
                            <button
                                key={v}
                                type="button"
                                aria-pressed={view === v}
                                onClick={() => setView(v)}
                                className={`px-2.5 py-1 ${view === v ? 'bg-primary text-white' : 'bg-white hover:bg-accent'}`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                </PanelToolbar>
                <Legend />
                {view === 'resources' ? (
                    <ResourceSchedule
                        type={type}
                        date={date}
                        setDate={setDate}
                        onOpen={open}
                        canBook={canBook}
                    />
                ) : (
                    <div className="booking-calendar p-3">
                        <FullCalendar
                            ref={calendar}
                            plugins={[
                                dayGridPlugin,
                                timeGridPlugin,
                                listPlugin,
                                interactionPlugin,
                            ]}
                            initialView={view}
                            initialDate={date}
                            headerToolbar={{
                                left: 'prev,next today',
                                center: 'title',
                                right: '',
                            }}
                            firstDay={1}
                            height="auto"
                            slotMinTime="06:00:00"
                            slotMaxTime="21:00:00"
                            slotDuration="00:30:00"
                            allDaySlot={false}
                            nowIndicator
                            timeZone={organization.timezone}
                            eventTimeFormat={{
                                hour: '2-digit',
                                minute: '2-digit',
                                hour12: false,
                            }}
                            slotLabelFormat={{
                                hour: '2-digit',
                                minute: '2-digit',
                                hour12: false,
                            }}
                            selectable={canBook}
                            selectMirror
                            select={onSelect}
                            events={fetchEvents}
                            eventClick={onClick}
                            eventContent={renderEvent}
                            datesSet={(arg) =>
                                setDate(
                                    arg.view.currentStart
                                        .toISOString()
                                        .slice(0, 10),
                                )
                            }
                            dayMaxEvents={4}
                            noEventsText={
                                resourceName
                                    ? `No bookings for ${resourceName} in this period.`
                                    : 'No bookings in this period.'
                            }
                        />
                    </div>
                )}
            </Panel>

            <Modal name="calendar-event" maxWidth="lg">
                {({ close }: { close: () => void }) =>
                    selected ? (
                        <EventDetail selected={selected} close={close} />
                    ) : null
                }
            </Modal>
        </>
    );
}

function renderEvent(arg: EventContentArg) {
    const p = arg.event.extendedProps as Partial<BookingRow> & { kind: string };
    return (
        <div className="overflow-hidden leading-tight">
            <div className="truncate text-[11px] tabular-nums">
                {arg.timeText}
            </div>
            <div className="truncate font-medium">
                {p.isRecurring && <Repeat className="mr-0.5 inline size-3" />}
                {p.isConfidential && <Lock className="mr-0.5 inline size-3" />}
                {arg.event.title}
            </div>
            {p.kind === 'booking' && p.resourceLabel && (
                <div className="truncate text-[11px]">{p.resourceLabel}</div>
            )}
        </div>
    );
}

function Legend() {
    const items: [string, string][] = [
        ['ev-approved', 'Approved'],
        ['ev-pending', 'Pending (not confirmed)'],
        ['ev-completed', 'Completed'],
        ['ev-cancelled', 'Cancelled / rejected / expired'],
        ['ev-block', 'Unavailable (maintenance, closure)'],
    ];
    return (
        <div className="booking-calendar flex flex-wrap gap-3 border-b px-3 py-2 text-xs">
            {items.map(([cls, label]) => (
                <span key={cls} className="inline-flex items-center gap-1.5">
                    <span
                        className={`fc-event ${cls} inline-block h-3 w-5`}
                        aria-hidden
                    />
                    {label}
                </span>
            ))}
        </div>
    );
}

function EventDetail({
    selected,
    close,
}: {
    selected: Selected;
    close: () => void;
}) {
    if (selected.kind === 'block') {
        return (
            <div className="grid gap-3">
                <h2 className="text-lg font-semibold">{selected.title}</h2>
                <DefinitionList
                    items={[
                        [
                            'Resource',
                            selected.units
                                ? `${selected.resource.name} (${selected.units} units)`
                                : selected.resource.name,
                        ],
                        ['Reason', selected.reason],
                        [
                            'From',
                            selected.startsAt.replace('T', ' ').slice(0, 16),
                        ],
                        ['To', selected.endsAt.replace('T', ' ').slice(0, 16)],
                        ['Notes', selected.notes],
                    ]}
                />
                <p className="text-sm text-muted-foreground">
                    It cannot be booked during this period.
                </p>
            </div>
        );
    }
    const b = selected.booking;
    return (
        <div className="grid gap-3">
            <div className="flex flex-wrap items-center gap-2">
                <h2 className="text-lg font-semibold">{b.title}</h2>
                <BookingStatusBadge status={b.status} />
            </div>
            <DefinitionList
                items={[
                    ['Resources', b.resourceLabel],
                    [
                        'When',
                        b.multiDay
                            ? `${b.dateLabel} ${b.start} – ${b.endDateLabel} ${b.end}`
                            : `${b.dateLabel}, ${b.start}–${b.end}`,
                    ],
                    ...(b.visibility !== 'occupancy'
                        ? ([
                              ['Organizer', b.organizer?.name],
                              ['Department', b.department?.name],
                          ] as [string, string | undefined][])
                        : []),
                    ...(b.visibility === 'full'
                        ? ([
                              ['Reference', b.reference],
                              ['Participants', b.participants],
                              ['Purpose', b.purpose],
                          ] as [string, string | number | null][])
                        : []),
                ]}
            />
            {b.visibility === 'occupancy' && (
                <p className="text-sm text-muted-foreground">
                    Details of this booking are not shared with you; it is
                    reserved for this time.
                </p>
            )}
            {b.status === 'pending' && (
                <p className="text-sm text-amber-800">
                    Pending: the time is requested but not confirmed.
                </p>
            )}
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={close}>
                    Close
                </Button>
                {b.visibility === 'full' && (
                    <Link
                        href={appUrl(`/bookings/${b.id}`)}
                        onClick={close}
                        className="inline-flex h-8 items-center bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                    >
                        Open booking
                    </Link>
                )}
            </div>
        </div>
    );
}

type ScheduleRow = ResourceSummary & {
    hours: { opens: string; closes: string } | null;
    bookings: (BookingRow & { quantity: number })[];
    blocks: {
        id: number;
        units: number | null;
        title: string;
        reason: string;
        startsAt: string;
        endsAt: string;
    }[];
};

/** One day across every resource: a row each on a shared time axis. */
function ResourceSchedule({
    type,
    date,
    setDate,
    onOpen,
    canBook,
}: {
    type: string;
    date: string;
    setDate: (d: string) => void;
    onOpen: (s: Selected) => void;
    canBook: boolean;
}) {
    const [data, setData] = useState<{
        date: string;
        resources: ScheduleRow[];
    } | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        getJson<{ date: string; resources: ScheduleRow[] }>(
            appUrl(`/calendar/schedule${query({ date, type })}`),
            controller.signal,
        )
            .then((d) => {
                setData(d);
                setError(null);
            })
            .catch(
                (e: Error) =>
                    e.name !== 'AbortError' &&
                    setError('Could not load the schedule.'),
            );
        return () => controller.abort();
    }, [date, type]);

    const START = 6 * 60;
    const END = 21 * 60;
    const span = END - START;
    const pos = (iso: string) => {
        const { date: d, time } = isoParts(iso);
        const minutes = d < date ? 0 : d > date ? 24 * 60 : toMinutes(time);
        return Math.max(0, Math.min(100, ((minutes - START) / span) * 100));
    };
    const shift = (days: number) => {
        const d = new Date(`${date}T12:00:00`);
        d.setDate(d.getDate() + days);
        setDate(d.toISOString().slice(0, 10));
    };
    const hours = Array.from(
        { length: (END - START) / 60 + 1 },
        (_, i) => START + i * 60,
    );

    return (
        <div className="p-3">
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <Button size="sm" variant="outline" onClick={() => shift(-1)}>
                    ‹ Previous
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() =>
                        setDate(new Date().toISOString().slice(0, 10))
                    }
                >
                    Today
                </Button>
                <Button size="sm" variant="outline" onClick={() => shift(1)}>
                    Next ›
                </Button>
                <TextInput
                    type="date"
                    value={date}
                    onChange={(e) => e.target.value && setDate(e.target.value)}
                    className="w-40"
                />
                <span className="font-semibold">
                    {new Date(`${date}T12:00:00`).toLocaleDateString(
                        undefined,
                        {
                            weekday: 'long',
                            day: 'numeric',
                            month: 'long',
                            year: 'numeric',
                        },
                    )}
                </span>
                <LayoutList
                    className="ml-auto size-4 text-muted-foreground"
                    aria-hidden
                />
            </div>
            {error && <p className="text-sm text-red-700">{error}</p>}
            {data && (
                <div className="overflow-x-auto">
                    <div className="min-w-[760px]">
                        <div className="relative ml-44 h-5 border-b text-[11px] text-muted-foreground">
                            {hours.map((m) => (
                                <span
                                    key={m}
                                    className="absolute -translate-x-1/2"
                                    style={{
                                        left: `${((m - START) / span) * 100}%`,
                                    }}
                                >
                                    {fromMinutes(m)}
                                </span>
                            ))}
                        </div>
                        {data.resources.map((h) => {
                            const openL = h.hours
                                ? ((Math.max(toMinutes(h.hours.opens), START) -
                                      START) /
                                      span) *
                                  100
                                : 0;
                            const openR = h.hours
                                ? ((Math.min(toMinutes(h.hours.closes), END) -
                                      START) /
                                      span) *
                                  100
                                : 0;
                            return (
                                <div key={h.id} className="flex border-b">
                                    <div className="w-44 shrink-0 px-2 py-2 text-sm">
                                        <Link
                                            href={appUrl(`/resources/${h.id}`)}
                                            className="font-medium hover:underline"
                                        >
                                            {h.name}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {h.pooled
                                                ? `${h.quantity} units`
                                                : h.seats
                                                  ? `${h.seats} seats`
                                                  : h.type}{' '}
                                            ·{' '}
                                            {h.hours
                                                ? `${h.hours.opens}–${h.hours.closes}`
                                                : 'Closed'}
                                            {h.status !== 'active' &&
                                                ` · ${h.statusLabel}`}
                                        </p>
                                    </div>
                                    <div className="relative h-16 flex-1 bg-[#eceff3]">
                                        {hours.map((m) => (
                                            <span
                                                key={m}
                                                className="absolute inset-y-0 border-l border-[#dfe3ea]"
                                                style={{
                                                    left: `${((m - START) / span) * 100}%`,
                                                }}
                                                aria-hidden
                                            />
                                        ))}
                                        {h.hours && (
                                            <button
                                                type="button"
                                                disabled={
                                                    !canBook ||
                                                    h.status !== 'active'
                                                }
                                                onClick={() =>
                                                    router.visit(
                                                        appUrl(
                                                            `/bookings/create${query({ resource: h.id, date })}`,
                                                        ),
                                                    )
                                                }
                                                className="absolute inset-y-0 bg-white hover:bg-[#f2f7ff] disabled:cursor-default disabled:hover:bg-white"
                                                style={{
                                                    left: `${openL}%`,
                                                    width: `${Math.max(0, openR - openL)}%`,
                                                }}
                                                aria-label={`Book ${h.name} on ${date}`}
                                            />
                                        )}
                                        {h.blocks.map((x) => {
                                            const l = pos(x.startsAt);
                                            const r = pos(x.endsAt);
                                            return (
                                                <button
                                                    key={`x${x.id}`}
                                                    type="button"
                                                    onClick={() =>
                                                        onOpen({
                                                            kind: 'block',
                                                            resource: {
                                                                id: h.id,
                                                                name: h.name,
                                                            },
                                                            units: x.units,
                                                            reason: x.reason,
                                                            title: `${x.reason}: ${x.title}`,
                                                            notes: null,
                                                            startsAt:
                                                                x.startsAt,
                                                            endsAt: x.endsAt,
                                                        })
                                                    }
                                                    className="absolute inset-y-1 overflow-hidden border-l-[3px] border-[#6a4bb3] bg-[#e9e2f7] px-1 text-left text-[11px] text-[#3d2a73]"
                                                    style={{
                                                        left: `${l}%`,
                                                        width: `${Math.max(0.5, r - l)}%`,
                                                    }}
                                                >
                                                    {x.reason}: {x.title}
                                                </button>
                                            );
                                        })}
                                        {h.bookings.map((b) => {
                                            const l = pos(b.startsAt);
                                            const r = pos(b.endsAt);
                                            const tone =
                                                b.status === 'pending'
                                                    ? 'border-dashed border-[#d99a00] bg-[#fff4d6] text-[#7a5200] italic'
                                                    : b.status === 'completed'
                                                      ? 'border-[#1d8a4d] bg-[#dcf3e6] text-[#0f5130]'
                                                      : 'border-[#0058f5] bg-[#dbe8ff] text-[#0a2a6e]';
                                            return (
                                                <button
                                                    key={b.id}
                                                    type="button"
                                                    onClick={() =>
                                                        onOpen({
                                                            kind: 'booking',
                                                            booking: b,
                                                        })
                                                    }
                                                    className={`absolute overflow-hidden border-l-[3px] px-1 text-left text-[11px] leading-tight ${tone} ${b.status === 'pending' ? 'top-[55%] bottom-1' : 'top-1 bottom-[45%]'}`}
                                                    style={{
                                                        left: `${l}%`,
                                                        width: `${Math.max(0.5, r - l)}%`,
                                                    }}
                                                    title={`${b.start}–${b.end} ${b.title}`}
                                                >
                                                    <span className="block truncate tabular-nums">
                                                        {b.start}–{b.end}
                                                    </span>
                                                    <span className="block truncate font-medium">
                                                        {h.pooled &&
                                                            `${b.quantity}× `}
                                                        {b.title}
                                                    </span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                    <p className="mt-2 text-xs text-muted-foreground">
                        White = open hours, grey = closed. Confirmed bookings on
                        the upper band, pending requests on the lower band.
                        Click an open slot to book.
                    </p>
                </div>
            )}
        </div>
    );
}
