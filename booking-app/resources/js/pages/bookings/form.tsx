import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    Info,
    Loader2,
    Plus,
    Repeat,
    Trash2,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Checkbox,
    ErrorList,
    Field,
    Notice,
    Select,
    TextArea,
    TextInput,
} from '@/components/ui';
import { WEEKDAYS, minutesLabel, toMinutes } from '@/lib/format';
import { postJson } from '@/lib/http';
import type {
    Alternative,
    Problem,
    ResourceKind,
    ResourceSummary,
    RuleKey,
} from '@/types';
import { appUrl } from '@/lib/url';

type ResourceOption = ResourceSummary & {
    description: string | null;
    hours: { weekday: number; opens: string; closes: string }[];
    rules: Record<RuleKey, number>;
};

type Line = { resource_id: number | ''; quantity: number };

type Props = {
    mode: 'create' | 'edit';
    booking: {
        id: number;
        reference: string;
        status: string;
        series: { reference: string; rule: string } | null;
    } | null;
    initial: Partial<FormData>;
    resources: ResourceOption[];
    types: { id: number; name: string; kind: ResourceKind }[];
    departments: { id: number; name: string; code: string }[];
    organizers:
        { id: string; name: string; department_id: number | null }[] | null;
    defaults: { department_id: number | null; organizer_id: string };
    rules: {
        minMinutes: number;
        maxMinutes: number;
        bufferMinutes: number;
        maxOccurrences: number;
        today: string;
    };
};

type FormData = {
    lines: Line[];
    title: string;
    purpose: string;
    start_date: string;
    start_time: string;
    end_date: string;
    end_time: string;
    participants: number | '';
    department_id: number | '';
    organizer_id: string;
    remarks: string;
    is_confidential: boolean;
    recurring: boolean;
    recurrence: {
        frequency: 'daily' | 'weekly' | 'monthly';
        interval: number;
        weekdays: number[];
        end: 'until' | 'count';
        until: string;
        count: number | '';
        excluded_dates: string[];
    };
    scope: 'single' | 'future' | 'all';
};

type Occurrence = {
    date: string;
    start: string;
    end: string;
    excluded: boolean;
    problems: Problem[];
};

type Check = {
    ok: boolean;
    problems: Problem[];
    alternatives: Alternative[];
    occurrences: Occurrence[];
    pending: number;
    autoApprove?: boolean;
};

const TIMES = Array.from(
    { length: 48 },
    (_, i) =>
        `${String(Math.floor(i / 2)).padStart(2, '0')}:${i % 2 ? '30' : '00'}`,
);

export default function BookingForm({
    mode,
    booking,
    initial,
    resources,
    types,
    departments,
    organizers,
    defaults,
    rules,
}: Props) {
    const { flash } = usePage().props;
    const weekdayOf = (date: string) =>
        date ? ((new Date(`${date}T12:00:00`).getDay() + 6) % 7) + 1 : 1;

    const form = useForm<FormData>({
        lines: initial.lines?.length
            ? initial.lines
            : [
                  {
                      resource_id:
                          resources.length === 1 ? resources[0].id : '',
                      quantity: 1,
                  },
              ],
        title: initial.title ?? '',
        purpose: initial.purpose ?? '',
        start_date: initial.start_date ?? rules.today,
        start_time: initial.start_time ?? '09:00',
        end_date: initial.end_date ?? initial.start_date ?? rules.today,
        end_time: initial.end_time ?? '10:00',
        participants: initial.participants ?? '',
        department_id: initial.department_id ?? defaults.department_id ?? '',
        organizer_id: initial.organizer_id ?? defaults.organizer_id,
        remarks: initial.remarks ?? '',
        is_confidential: initial.is_confidential ?? false,
        recurring: false,
        recurrence: {
            frequency: 'weekly',
            interval: 1,
            weekdays: [weekdayOf(initial.start_date ?? rules.today)],
            end: 'count',
            until: '',
            count: 8,
            excluded_dates: [],
        },
        scope: 'single',
    });
    const d = form.data;
    const errors = form.errors as Record<string, string>;
    const chosen = d.lines
        .map((l) => resources.find((r) => r.id === l.resource_id))
        .filter((r): r is ResourceOption => r !== undefined);
    const hasSpace = chosen.some((r) => r.kind === 'space');
    const seats = chosen
        .filter((r) => r.seats !== null)
        .map((r) => r.seats as number);
    const days =
        d.start_date && d.end_date ? daysBetween(d.start_date, d.end_date) : 0;
    const minutes =
        days * 1440 + toMinutes(d.end_time) - toMinutes(d.start_time);
    const multiDay = days > 0;
    const setLine = (i: number, patch: Partial<Line>) =>
        form.setData(
            'lines',
            d.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)),
        );
    const used = d.lines.map((l) => l.resource_id);

    // Live check: debounced, cancelled when the form changes again.
    const [check, setCheck] = useState<Check | null>(null);
    const [checking, setChecking] = useState(false);
    const controller = useRef<AbortController | null>(null);
    const payload = useMemo(
        () => buildPayload(d, booking?.id),
        [d, booking?.id],
    );
    const ready =
        d.lines.length > 0 &&
        d.lines.every((l) => l.resource_id !== '') &&
        d.start_date !== '' &&
        (!hasSpace || (d.participants !== '' && Number(d.participants) > 0)) &&
        minutes > 0;

    useEffect(() => {
        if (!ready) {
            setCheck(null);
            return;
        }
        const timer = window.setTimeout(async () => {
            controller.current?.abort();
            controller.current = new AbortController();
            setChecking(true);
            try {
                const result = await postJson<Check>(
                    appUrl('/bookings/check'),
                    payload,
                    controller.current.signal,
                );
                if (result.ok) {
                    setCheck(result.data);
                }
            } catch {
                // aborted or offline: the server checks again on submit
            } finally {
                setChecking(false);
            }
        }, 450);

        return () => window.clearTimeout(timer);
    }, [payload, ready]);

    const conflict = flash.conflict;

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const transform = (data: FormData) =>
            buildPayload(data, undefined, false);
        form.transform(transform as never);
        if (mode === 'edit' && booking) {
            form.put(appUrl(`/bookings/${booking.id}`), {
                preserveScroll: true,
            });
        } else {
            form.post(appUrl('/bookings'), { preserveScroll: true });
        }
    };

    const applyAlternative = (alt: Alternative) => {
        // An alternative moves the whole booking, or swaps its first resource.
        form.setData((data) => ({
            ...data,
            lines: data.lines.map((l, i) =>
                i === 0 ? { ...l, resource_id: alt.resource_id } : l,
            ),
            start_date: alt.date,
            start_time: alt.start,
            end_date: alt.end_date,
            end_time: alt.end,
        }));
    };

    const toggleExcluded = (date: string) => {
        const list = d.recurrence.excluded_dates;
        form.setData('recurrence', {
            ...d.recurrence,
            excluded_dates: list.includes(date)
                ? list.filter((x) => x !== date)
                : [...list, date],
        });
    };

    const occurrences = check?.occurrences ?? [];
    const failing = occurrences.filter(
        (o) => !o.excluded && o.problems.length > 0,
    );

    return (
        <>
            <Head
                title={
                    mode === 'edit'
                        ? `Edit ${booking?.reference}`
                        : 'New booking'
                }
            />
            <PageHeader
                title={
                    mode === 'edit'
                        ? `Modify booking ${booking?.reference}`
                        : 'New booking request'
                }
            />

            {resources.length === 0 && (
                <Notice tone="warning">
                    Nothing is open for booking right now.
                </Notice>
            )}

            <form onSubmit={submit} className="grid gap-3 xl:grid-cols-3">
                <div className="grid content-start gap-3 xl:col-span-2">
                    {((form.errors as Record<string, string>).booking ||
                        conflict) && (
                        <ErrorList
                            messages={
                                conflict?.messages?.length
                                    ? conflict.messages
                                    : [
                                          (
                                              form.errors as Record<
                                                  string,
                                                  string
                                              >
                                          ).booking,
                                      ]
                            }
                        />
                    )}

                    <Panel>
                        <PanelHeader title="Booking" />
                        <PanelBody className="grid gap-3 sm:grid-cols-2">
                            <Field
                                label="Title"
                                required
                                error={form.errors.title}
                                className="sm:col-span-2"
                            >
                                <TextInput
                                    value={d.title}
                                    maxLength={200}
                                    onChange={(e) =>
                                        form.setData('title', e.target.value)
                                    }
                                    required
                                />
                            </Field>
                            <Field
                                label="Purpose"
                                error={form.errors.purpose}
                                className="sm:col-span-2"
                            >
                                <TextArea
                                    value={d.purpose}
                                    onChange={(e) =>
                                        form.setData('purpose', e.target.value)
                                    }
                                />
                            </Field>
                            {organizers && (
                                <Field
                                    label="Organizer"
                                    hint="You may book on behalf of a colleague."
                                    error={form.errors.organizer_id}
                                >
                                    <Select
                                        value={d.organizer_id}
                                        onChange={(e) => {
                                            const id = e.target.value;
                                            const person = organizers.find(
                                                (o) => o.id === id,
                                            );
                                            form.setData((data) => ({
                                                ...data,
                                                organizer_id: id,
                                                department_id:
                                                    person?.department_id ??
                                                    data.department_id,
                                            }));
                                        }}
                                    >
                                        {organizers.map((o) => (
                                            <option key={o.id} value={o.id}>
                                                {o.name}
                                            </option>
                                        ))}
                                    </Select>
                                </Field>
                            )}
                            <Field
                                label="Department or unit"
                                error={form.errors.department_id}
                            >
                                <Select
                                    value={d.department_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'department_id',
                                            e.target.value
                                                ? Number(e.target.value)
                                                : '',
                                        )
                                    }
                                >
                                    <option value="">—</option>
                                    {departments.map((dep) => (
                                        <option key={dep.id} value={dep.id}>
                                            {dep.name}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            <Field
                                label="Expected participants"
                                required={hasSpace}
                                error={form.errors.participants}
                                hint={
                                    seats.length
                                        ? `Seats: ${Math.min(...seats)}`
                                        : undefined
                                }
                            >
                                <TextInput
                                    type="number"
                                    min={1}
                                    max={10000}
                                    value={d.participants}
                                    onChange={(e) =>
                                        form.setData(
                                            'participants',
                                            e.target.value
                                                ? Number(e.target.value)
                                                : '',
                                        )
                                    }
                                    required={hasSpace}
                                />
                            </Field>
                            <div className="flex items-end sm:col-span-2">
                                <Checkbox
                                    label="Confidential: colleagues see only that it is reserved"
                                    checked={d.is_confidential}
                                    onChange={(e) =>
                                        form.setData(
                                            'is_confidential',
                                            e.target.checked,
                                        )
                                    }
                                />
                            </div>
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title="What and when"
                            description="Book several things together, e.g. a room, a vehicle and a projector"
                        />
                        <PanelBody className="grid gap-3">
                            <div className="grid gap-2">
                                {d.lines.map((line, i) => {
                                    const r = resources.find(
                                        (x) => x.id === line.resource_id,
                                    );
                                    const lineError =
                                        errors[`lines.${i}.resource_id`] ??
                                        errors[`lines.${i}.quantity`];
                                    return (
                                        <div
                                            key={i}
                                            className="grid gap-1 border p-2"
                                        >
                                            <div className="flex flex-wrap items-end gap-2">
                                                <Field
                                                    label={
                                                        i === 0
                                                            ? 'Resource'
                                                            : 'Also book'
                                                    }
                                                    required
                                                    className="min-w-56 flex-1"
                                                    error={lineError}
                                                >
                                                    <Select
                                                        value={line.resource_id}
                                                        onChange={(e) =>
                                                            setLine(i, {
                                                                resource_id: e
                                                                    .target
                                                                    .value
                                                                    ? Number(
                                                                          e
                                                                              .target
                                                                              .value,
                                                                      )
                                                                    : '',
                                                                quantity: 1,
                                                            })
                                                        }
                                                        required
                                                    >
                                                        <option value="">
                                                            Choose…
                                                        </option>
                                                        {types.map((t) => (
                                                            <ResourceGroup
                                                                key={t.id}
                                                                label={t.name}
                                                                list={resources.filter(
                                                                    (x) =>
                                                                        x.typeId ===
                                                                        t.id,
                                                                )}
                                                                current={
                                                                    line.resource_id
                                                                }
                                                                used={used}
                                                            />
                                                        ))}
                                                    </Select>
                                                </Field>
                                                {r?.pooled && (
                                                    <Field
                                                        label={`Units (of ${r.quantity})`}
                                                        className="w-32"
                                                    >
                                                        <TextInput
                                                            type="number"
                                                            min={1}
                                                            max={r.quantity}
                                                            value={
                                                                line.quantity
                                                            }
                                                            onChange={(e) =>
                                                                setLine(i, {
                                                                    quantity:
                                                                        Math.max(
                                                                            1,
                                                                            Number(
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            ),
                                                                        ),
                                                                })
                                                            }
                                                        />
                                                    </Field>
                                                )}
                                                {d.lines.length > 1 && (
                                                    <button
                                                        type="button"
                                                        className="grid size-8 place-items-center border bg-white text-red-700 hover:bg-red-50"
                                                        onClick={() =>
                                                            form.setData(
                                                                'lines',
                                                                d.lines.filter(
                                                                    (_, j) =>
                                                                        j !== i,
                                                                ),
                                                            )
                                                        }
                                                        aria-label="Remove"
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </button>
                                                )}
                                            </div>
                                            {r && (
                                                <p className="text-xs text-muted-foreground">
                                                    {describe(r)}
                                                </p>
                                            )}
                                        </div>
                                    );
                                })}
                                {errors.lines && (
                                    <p className="text-xs text-red-700">
                                        {errors.lines}
                                    </p>
                                )}
                                <div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        disabled={
                                            d.lines.length >= 20 ||
                                            d.lines.length >= resources.length
                                        }
                                        onClick={() =>
                                            form.setData('lines', [
                                                ...d.lines,
                                                {
                                                    resource_id: '',
                                                    quantity: 1,
                                                },
                                            ])
                                        }
                                    >
                                        <Plus className="size-4" /> Add another
                                        resource
                                    </Button>
                                </div>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-4">
                                <Field
                                    label="From"
                                    required
                                    error={form.errors.start_date}
                                >
                                    <TextInput
                                        type="date"
                                        min={
                                            mode === 'create'
                                                ? rules.today
                                                : undefined
                                        }
                                        value={d.start_date}
                                        onChange={(e) => {
                                            const date = e.target.value;
                                            form.setData((data) => ({
                                                ...data,
                                                start_date: date,
                                                // Keep the length of a multi-day booking.
                                                end_date:
                                                    date && data.start_date
                                                        ? shiftDate(
                                                              date,
                                                              daysBetween(
                                                                  data.start_date,
                                                                  data.end_date ||
                                                                      data.start_date,
                                                              ),
                                                          )
                                                        : date,
                                                recurrence: {
                                                    ...data.recurrence,
                                                    weekdays:
                                                        data.recurrence.weekdays
                                                            .length > 1
                                                            ? data.recurrence
                                                                  .weekdays
                                                            : [weekdayOf(date)],
                                                    excluded_dates: [],
                                                },
                                            }));
                                        }}
                                        required
                                        disabled={
                                            mode === 'edit' &&
                                            d.scope !== 'single'
                                        }
                                    />
                                </Field>
                                <Field
                                    label="Start"
                                    required
                                    error={form.errors.start_time}
                                >
                                    <Select
                                        value={d.start_time}
                                        onChange={(e) =>
                                            form.setData(
                                                'start_time',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {withValue(TIMES, d.start_time).map(
                                            (t) => (
                                                <option key={t} value={t}>
                                                    {t}
                                                </option>
                                            ),
                                        )}
                                    </Select>
                                </Field>
                                <Field
                                    label="Until"
                                    required
                                    error={form.errors.end_date}
                                >
                                    <TextInput
                                        type="date"
                                        min={d.start_date}
                                        value={d.end_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'end_date',
                                                e.target.value,
                                            )
                                        }
                                        required
                                        disabled={
                                            mode === 'edit' &&
                                            d.scope !== 'single'
                                        }
                                    />
                                </Field>
                                <Field
                                    label="End"
                                    required
                                    error={form.errors.end_time}
                                >
                                    <Select
                                        value={d.end_time}
                                        onChange={(e) =>
                                            form.setData(
                                                'end_time',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {withValue(
                                            [...TIMES.slice(1), '24:00'],
                                            d.end_time,
                                        ).map((t) => (
                                            <option key={t} value={t}>
                                                {t}
                                            </option>
                                        ))}
                                    </Select>
                                </Field>
                            </div>
                            <p className="flex items-center text-sm text-muted-foreground">
                                <Clock className="mr-1 size-4" aria-hidden />
                                {minutes > 0
                                    ? `${minutesLabel(minutes)}${multiDay ? ` over ${days + 1} days` : ''}`
                                    : 'The end must be after the start'}
                            </p>
                        </PanelBody>
                    </Panel>

                    {mode === 'create' && (
                        <Panel>
                            <PanelHeader
                                title="Recurrence"
                                actions={
                                    <Checkbox
                                        label="Repeat this meeting"
                                        checked={d.recurring}
                                        onChange={(e) =>
                                            form.setData(
                                                'recurring',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                }
                            />
                            {d.recurring && (
                                <PanelBody className="grid gap-3">
                                    <div className="grid gap-3 sm:grid-cols-4">
                                        <Field
                                            label="Repeats"
                                            error={
                                                form.errors[
                                                    'recurrence.frequency' as keyof FormData
                                                ]
                                            }
                                        >
                                            <Select
                                                value={d.recurrence.frequency}
                                                onChange={(e) =>
                                                    form.setData('recurrence', {
                                                        ...d.recurrence,
                                                        frequency: e.target
                                                            .value as FormData['recurrence']['frequency'],
                                                        excluded_dates: [],
                                                    })
                                                }
                                            >
                                                <option value="daily">
                                                    Daily
                                                </option>
                                                <option value="weekly">
                                                    Weekly
                                                </option>
                                                <option value="monthly">
                                                    Monthly (same date)
                                                </option>
                                            </Select>
                                        </Field>
                                        <Field label="Every">
                                            <Select
                                                value={d.recurrence.interval}
                                                onChange={(e) =>
                                                    form.setData('recurrence', {
                                                        ...d.recurrence,
                                                        interval: Number(
                                                            e.target.value,
                                                        ),
                                                        excluded_dates: [],
                                                    })
                                                }
                                            >
                                                {Array.from(
                                                    { length: 12 },
                                                    (_, i) => i + 1,
                                                ).map((n) => (
                                                    <option key={n} value={n}>
                                                        {n}{' '}
                                                        {d.recurrence
                                                            .frequency ===
                                                        'daily'
                                                            ? 'day'
                                                            : d.recurrence
                                                                    .frequency ===
                                                                'weekly'
                                                              ? 'week'
                                                              : 'month'}
                                                        {n > 1 ? 's' : ''}
                                                    </option>
                                                ))}
                                            </Select>
                                        </Field>
                                        <Field
                                            label="Ends"
                                            error={
                                                form.errors[
                                                    'recurrence.until' as keyof FormData
                                                ] ??
                                                form.errors[
                                                    'recurrence.count' as keyof FormData
                                                ]
                                            }
                                        >
                                            <Select
                                                value={d.recurrence.end}
                                                onChange={(e) =>
                                                    form.setData('recurrence', {
                                                        ...d.recurrence,
                                                        end: e.target.value as
                                                            'until' | 'count',
                                                        excluded_dates: [],
                                                    })
                                                }
                                            >
                                                <option value="count">
                                                    After a number of times
                                                </option>
                                                <option value="until">
                                                    On a date
                                                </option>
                                            </Select>
                                        </Field>
                                        {d.recurrence.end === 'count' ? (
                                            <Field
                                                label="Occurrences"
                                                hint={`At most ${rules.maxOccurrences}`}
                                            >
                                                <TextInput
                                                    type="number"
                                                    min={2}
                                                    max={rules.maxOccurrences}
                                                    value={d.recurrence.count}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'recurrence',
                                                            {
                                                                ...d.recurrence,
                                                                count: e.target
                                                                    .value
                                                                    ? Number(
                                                                          e
                                                                              .target
                                                                              .value,
                                                                      )
                                                                    : '',
                                                                excluded_dates:
                                                                    [],
                                                            },
                                                        )
                                                    }
                                                />
                                            </Field>
                                        ) : (
                                            <Field label="Until">
                                                <TextInput
                                                    type="date"
                                                    min={d.start_date}
                                                    value={d.recurrence.until}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'recurrence',
                                                            {
                                                                ...d.recurrence,
                                                                until: e.target
                                                                    .value,
                                                                excluded_dates:
                                                                    [],
                                                            },
                                                        )
                                                    }
                                                />
                                            </Field>
                                        )}
                                    </div>
                                    {d.recurrence.frequency === 'weekly' && (
                                        <fieldset>
                                            <legend className="mb-1 text-xs font-medium">
                                                On
                                            </legend>
                                            <div className="flex flex-wrap gap-1">
                                                {WEEKDAYS.map((w) => {
                                                    const on =
                                                        d.recurrence.weekdays.includes(
                                                            w.value,
                                                        );
                                                    return (
                                                        <button
                                                            key={w.value}
                                                            type="button"
                                                            aria-pressed={on}
                                                            onClick={() =>
                                                                form.setData(
                                                                    'recurrence',
                                                                    {
                                                                        ...d.recurrence,
                                                                        excluded_dates:
                                                                            [],
                                                                        weekdays:
                                                                            on
                                                                                ? d.recurrence.weekdays.filter(
                                                                                      (
                                                                                          x,
                                                                                      ) =>
                                                                                          x !==
                                                                                          w.value,
                                                                                  )
                                                                                : [
                                                                                      ...d
                                                                                          .recurrence
                                                                                          .weekdays,
                                                                                      w.value,
                                                                                  ].sort(),
                                                                    },
                                                                )
                                                            }
                                                            className={`h-8 w-12 border text-sm ${on ? 'border-primary bg-primary text-white' : 'bg-white hover:bg-accent'}`}
                                                        >
                                                            {w.short}
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </fieldset>
                                    )}

                                    <div>
                                        <p className="mb-1 flex items-center gap-2 text-xs font-medium">
                                            <Repeat
                                                className="size-3.5"
                                                aria-hidden
                                            />{' '}
                                            Occurrences (
                                            {
                                                occurrences.filter(
                                                    (o) => !o.excluded,
                                                ).length
                                            }{' '}
                                            to book
                                            {failing.length > 0 && (
                                                <span className="text-red-700">
                                                    {' '}
                                                    · {failing.length} with
                                                    conflicts
                                                </span>
                                            )}
                                            )
                                            {checking && (
                                                <Loader2
                                                    className="size-3.5 animate-spin"
                                                    aria-label="Checking"
                                                />
                                            )}
                                        </p>
                                        {occurrences.length === 0 ? (
                                            <p className="text-sm text-muted-foreground">
                                                Fill in what to book, the date
                                                and time to see every
                                                occurrence.
                                            </p>
                                        ) : (
                                            <ul className="max-h-72 divide-y overflow-y-auto border">
                                                {occurrences.map((o) => (
                                                    <li
                                                        key={o.date}
                                                        className={`flex items-start gap-3 px-2 py-1.5 text-sm ${o.excluded ? 'bg-muted text-muted-foreground' : o.problems.length ? 'bg-red-50' : ''}`}
                                                    >
                                                        <span className="w-32 shrink-0 tabular-nums">
                                                            {new Date(
                                                                `${o.date}T12:00:00`,
                                                            ).toLocaleDateString(
                                                                undefined,
                                                                {
                                                                    weekday:
                                                                        'short',
                                                                    day: 'numeric',
                                                                    month: 'short',
                                                                    year: 'numeric',
                                                                },
                                                            )}
                                                        </span>
                                                        <span className="min-w-0 flex-1">
                                                            {o.excluded ? (
                                                                'Excluded'
                                                            ) : o.problems
                                                                  .length ? (
                                                                <span className="text-red-800">
                                                                    {o.problems
                                                                        .map(
                                                                            (
                                                                                p,
                                                                            ) =>
                                                                                p.message,
                                                                        )
                                                                        .join(
                                                                            ' ',
                                                                        )}
                                                                </span>
                                                            ) : (
                                                                <span className="text-emerald-800">
                                                                    Available
                                                                </span>
                                                            )}
                                                        </span>
                                                        <button
                                                            type="button"
                                                            className="shrink-0 text-xs text-primary hover:underline"
                                                            onClick={() =>
                                                                toggleExcluded(
                                                                    o.date,
                                                                )
                                                            }
                                                        >
                                                            {o.excluded
                                                                ? 'Include'
                                                                : 'Exclude'}
                                                        </button>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                        {failing.length > 0 && (
                                            <p className="mt-1 text-xs text-red-800">
                                                Conflicting dates are never
                                                skipped silently: change the
                                                time or what is booked, or
                                                exclude those dates.
                                            </p>
                                        )}
                                    </div>
                                </PanelBody>
                            )}
                        </Panel>
                    )}

                    <Panel>
                        <PanelHeader title="Remarks" />
                        <PanelBody className="grid gap-3">
                            <Field label="Remarks" error={form.errors.remarks}>
                                <TextArea
                                    value={d.remarks}
                                    onChange={(e) =>
                                        form.setData('remarks', e.target.value)
                                    }
                                />
                            </Field>
                        </PanelBody>
                    </Panel>
                </div>

                <div className="grid content-start gap-3">
                    <Panel className="xl:sticky xl:top-16">
                        <PanelHeader
                            title="Availability check"
                            description="Checked live; checked again when you submit"
                        />
                        <PanelBody className="grid gap-3 text-sm">
                            {!ready ? (
                                <p className="text-muted-foreground">
                                    Choose what to book, the date and time
                                    {hasSpace
                                        ? ' and the number of participants'
                                        : ''}
                                    .
                                </p>
                            ) : checking && !check ? (
                                <p className="flex items-center gap-2 text-muted-foreground">
                                    <Loader2 className="size-4 animate-spin" />{' '}
                                    Checking…
                                </p>
                            ) : check && !d.recurring ? (
                                <>
                                    {check.ok ? (
                                        <p className="flex items-start gap-2 text-emerald-800">
                                            <CheckCircle2 className="mt-0.5 size-4 shrink-0" />{' '}
                                            Everything is free and the request
                                            meets every rule.
                                        </p>
                                    ) : (
                                        <div className="grid gap-1">
                                            {check.problems.map((p) => (
                                                <p
                                                    key={p.message}
                                                    className="flex items-start gap-2 text-red-800"
                                                >
                                                    <AlertTriangle className="mt-0.5 size-4 shrink-0" />{' '}
                                                    {p.message}
                                                </p>
                                            ))}
                                        </div>
                                    )}
                                    {check.ok && check.pending > 0 && (
                                        <Notice tone="warning">
                                            {check.pending} other pending
                                            request
                                            {check.pending > 1 ? 's' : ''} ask
                                            {check.pending === 1 ? 's' : ''} for
                                            this time. Pending requests are not
                                            confirmed; only one can be approved.
                                        </Notice>
                                    )}
                                    {check.ok && (
                                        <p className="flex items-start gap-2 text-muted-foreground">
                                            <Info className="mt-0.5 size-4 shrink-0" />
                                            {check.autoApprove
                                                ? 'This request will be approved automatically.'
                                                : 'A resource manager must approve this request before it is confirmed.'}
                                        </p>
                                    )}
                                </>
                            ) : check && d.recurring ? (
                                <p
                                    className={
                                        check.ok
                                            ? 'text-emerald-800'
                                            : 'text-red-800'
                                    }
                                >
                                    {check.ok
                                        ? `All ${occurrences.filter((o) => !o.excluded).length} occurrences are available.${check.autoApprove ? ' They will be approved automatically.' : ' They will wait for approval.'}`
                                        : `${failing.length} occurrence(s) conflict. See the list.`}
                                </p>
                            ) : null}

                            {(() => {
                                const alternatives = check?.alternatives?.length
                                    ? check.alternatives
                                    : (conflict?.alternatives ?? []);
                                return alternatives.length > 0 &&
                                    !d.recurring ? (
                                    <div>
                                        <p className="mb-1 text-xs font-medium">
                                            Free alternatives
                                        </p>
                                        <ul className="grid gap-1">
                                            {alternatives.map((alt) => (
                                                <li key={alt.label}>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            applyAlternative(
                                                                alt,
                                                            )
                                                        }
                                                        className="w-full border bg-white px-2 py-1 text-left text-xs hover:border-primary hover:bg-blue-50"
                                                    >
                                                        {alt.label}
                                                    </button>
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                ) : null;
                            })()}

                            {mode === 'edit' && booking?.series && (
                                <Field label="Apply this change to">
                                    <Select
                                        value={d.scope}
                                        onChange={(e) =>
                                            form.setData(
                                                'scope',
                                                e.target
                                                    .value as FormData['scope'],
                                            )
                                        }
                                    >
                                        <option value="single">
                                            This occurrence only
                                        </option>
                                        <option value="future">
                                            This and future occurrences
                                        </option>
                                        <option value="all">
                                            All upcoming occurrences of{' '}
                                            {booking.series.reference}
                                        </option>
                                    </Select>
                                </Field>
                            )}
                            {mode === 'edit' &&
                                booking?.status === 'approved' && (
                                    <Notice>
                                        Changing what is booked, the time or a
                                        larger group sends an approved booking
                                        back for approval, unless it is approved
                                        automatically.
                                    </Notice>
                                )}

                            <div className="flex gap-2">
                                <Button
                                    type="submit"
                                    disabled={
                                        form.processing ||
                                        resources.length === 0
                                    }
                                >
                                    {form.processing
                                        ? 'Saving…'
                                        : mode === 'edit'
                                          ? 'Save changes'
                                          : d.recurring
                                            ? 'Request series'
                                            : 'Submit request'}
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() =>
                                        mode === 'edit' && booking
                                            ? router.visit(
                                                  appUrl(
                                                      `/bookings/${booking.id}`,
                                                  ),
                                              )
                                            : window.history.back()
                                    }
                                >
                                    Cancel
                                </Button>
                            </div>
                            <Link
                                href={appUrl('/calendar')}
                                className="text-xs text-primary hover:underline"
                            >
                                See the calendar
                            </Link>
                        </PanelBody>
                    </Panel>
                </div>
            </form>
        </>
    );
}

function daysBetween(from: string, to: string): number {
    return Math.round(
        (Date.parse(`${to}T12:00:00Z`) - Date.parse(`${from}T12:00:00Z`)) /
            86400000,
    );
}

function shiftDate(date: string, days: number): string {
    const t = new Date(`${date}T12:00:00Z`);
    t.setUTCDate(t.getUTCDate() + Math.max(0, days));

    return t.toISOString().slice(0, 10);
}

function describe(r: ResourceOption): string {
    const parts = [r.type];
    if (r.location) {
        parts.push(r.location);
    }
    if (r.hoursMode === 'always') {
        parts.push('any time');
    } else {
        const open =
            r.hours.length === 0
                ? 'no opening hours set'
                : r.hours
                      .map(
                          (h) =>
                              `${WEEKDAYS[h.weekday - 1].short} ${h.opens}–${h.closes}`,
                      )
                      .join(', ');
        parts.push(
            r.hoursMode === 'pickup_return'
                ? `collect and return ${open}`
                : open,
        );
    }
    parts.push(
        `${minutesLabel(r.rules.min_duration_minutes)} to ${minutesLabel(r.rules.max_duration_minutes)}`,
    );
    if (r.rules.buffer_minutes) {
        parts.push(`${r.rules.buffer_minutes}-minute buffer after`);
    }

    return parts.join(' · ');
}

function ResourceGroup({
    label,
    list,
    current,
    used,
}: {
    label: string;
    list: ResourceOption[];
    current: number | '';
    used: (number | '')[];
}) {
    if (list.length === 0) {
        return null;
    }

    return (
        <optgroup label={label}>
            {list.map((x) => (
                <option
                    key={x.id}
                    value={x.id}
                    disabled={x.id !== current && used.includes(x.id)}
                >
                    {x.name} ({x.code})
                    {x.pooled
                        ? ` · ${x.quantity} units`
                        : x.seats
                          ? ` · ${x.seats} seats`
                          : ''}{' '}
                    · {x.approvalLabel}
                </option>
            ))}
        </optgroup>
    );
}

function withValue(list: string[], value: string): string[] {
    return list.includes(value) ? list : [...list, value].sort();
}

function buildPayload(
    d: FormData,
    bookingId: number | undefined,
    forCheck = true,
) {
    return {
        booking_id: bookingId,
        lines: d.lines.map((l) => ({
            resource_id: l.resource_id,
            quantity: l.quantity,
        })),
        title: forCheck ? d.title || 'Untitled' : d.title,
        purpose: d.purpose || null,
        start_date: d.start_date,
        start_time: d.start_time,
        end_date: d.end_date || d.start_date,
        end_time: d.end_time,
        participants: d.participants === '' ? null : d.participants,
        department_id: d.department_id || null,
        organizer_id: d.organizer_id || null,
        remarks: d.remarks || null,
        is_confidential: d.is_confidential,
        recurring: d.recurring,
        recurrence: d.recurring
            ? {
                  frequency: d.recurrence.frequency,
                  interval: d.recurrence.interval,
                  weekdays:
                      d.recurrence.frequency === 'weekly'
                          ? d.recurrence.weekdays
                          : [],
                  until:
                      d.recurrence.end === 'until'
                          ? d.recurrence.until || null
                          : null,
                  count:
                      d.recurrence.end === 'count'
                          ? d.recurrence.count || null
                          : null,
                  excluded_dates: d.recurrence.excluded_dates,
              }
            : undefined,
        scope: d.scope,
    };
}
