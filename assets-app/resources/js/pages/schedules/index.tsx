import { Head, router, usePage } from '@inertiajs/react';
import {
    CalendarClock,
    CircleCheck,
    ClipboardCheck,
    Clock,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@/components/page-header';
import {
    Panel,
    PanelBody,
    PanelHeader,
    PanelToolbar,
} from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Button } from '@miles/ui/components/ui/button';
import { OccurrenceTable } from '@/components/schedules/occurrence-table';
import { SelectField, Status, TextField } from '@/components/fields';
import {
    ChannelPicker,
    LifecycleActions,
    ReminderPicker,
    WeekdayPicker,
} from '@/components/work';
import type { Option } from '@/lib/logbook';
import type { Channel, OccurrenceRow, ScheduleRow } from '@/lib/work';
import {
    frequencyOptions,
    RESPONSIBILITIES,
    recurrenceLabel,
} from '@/lib/work';
import { end, index, pause, resume, store, update } from '@/routes/schedules';

type Props = {
    filters: {
        from: string;
        to: string;
        logbook_id: string;
        log_sheet_id: string;
        responsible_id: string;
        resource_id: string;
        state: string;
    };
    figures: {
        expected: number;
        completed: number;
        late: number;
        missed: number;
        excused: number;
        awaitingReview: number;
        open: number;
        rate: number | null;
        outstandingReviews: number;
    };
    occurrences: OccurrenceRow[];
    schedules: ScheduleRow[];
    options: {
        logbooks: Option[];
        sheets: (Option & { logbook: string })[];
        members: Option[];
        /** Sheets that may take a new schedule: scheduled ones (ADR-0030). */
        schedulable: string[];
        /** ADR-0031: per sheet, the assets a schedule may be for. */
        sheetAssets: Record<string, Option[]>;
        assets: Option[];
    };
    canManage: boolean;
};

const STATES = [
    { value: 'due', label: 'Due now' },
    { value: 'overdue', label: 'Overdue' },
    { value: 'upcoming', label: 'Upcoming' },
    { value: 'awaiting_review', label: 'Awaiting review' },
    { value: 'completed', label: 'Completed' },
    { value: 'late', label: 'Late' },
    { value: 'missed', label: 'Missed' },
    { value: 'excused', label: 'Excused' },
];

const PRESETS = ['before:15', 'before:60', 'due', 'after:0', 'after:60'];

export default function Schedules({
    filters,
    figures,
    occurrences,
    schedules,
    options,
    canManage,
}: Props) {
    const go = (query: Partial<Props['filters']>) =>
        router.get(
            index().url,
            { ...filters, ...query },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    return (
        <>
            <Head title="Schedules" />
            <PageHeader
                title="Schedules"
                description="Scheduled inspections and readings: what is due, on time, late or missed."
            />
            <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard
                    label="Completion rate"
                    value={
                        figures.rate === null
                            ? '—'
                            : `${Math.round(figures.rate * 100)}%`
                    }
                    hint={`${figures.completed + figures.late} of ${figures.expected} expected`}
                    icon={CircleCheck}
                    accent="emerald"
                />
                <StatCard
                    label="Missed"
                    value={figures.missed}
                    hint={`${figures.excused} excused`}
                    icon={TriangleAlert}
                    accent="red"
                />
                <StatCard
                    label="Late"
                    value={figures.late}
                    hint="Came in after the due time"
                    icon={Clock}
                    accent="amber"
                />
                <StatCard
                    label="Waiting on review"
                    value={figures.outstandingReviews}
                    hint={`${figures.open} due and not yet written`}
                    icon={ClipboardCheck}
                    accent="slate"
                />
            </div>

            <Panel>
                <PanelHeader
                    title={`Expected entries (${occurrences.length})`}
                />
                <PanelToolbar>
                    <div className="flex flex-wrap items-end gap-3">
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
                            label="Logsheet"
                            value={filters.logbook_id}
                            onChange={(logbook_id) =>
                                go({ logbook_id, log_sheet_id: '' })
                            }
                            options={options.logbooks}
                            empty="All"
                            className="w-44"
                        />
                        <SelectField
                            label="Log sheet"
                            value={filters.log_sheet_id}
                            onChange={(log_sheet_id) => go({ log_sheet_id })}
                            options={options.sheets.filter(
                                (s) =>
                                    !filters.logbook_id ||
                                    s.logbook === filters.logbook_id,
                            )}
                            empty="All"
                            className="w-44"
                        />
                        <SelectField
                            label="Responsible"
                            value={filters.responsible_id}
                            onChange={(responsible_id) =>
                                go({ responsible_id })
                            }
                            options={options.members}
                            empty="Anyone"
                            className="w-44"
                        />
                        <SelectField
                            label="Asset"
                            value={filters.resource_id}
                            onChange={(resource_id) => go({ resource_id })}
                            options={options.assets}
                            empty="All"
                            className="w-44"
                        />
                        <SelectField
                            label="State"
                            value={filters.state}
                            onChange={(state) => go({ state })}
                            options={STATES}
                            empty="Any"
                            className="w-40"
                        />
                    </div>
                </PanelToolbar>
                {occurrences.length === 0 ? (
                    <EmptyState
                        icon={CalendarClock}
                        title="Nothing expected in this period"
                    >
                        Schedule a log sheet below, and expected entries appear
                        a day ahead.
                    </EmptyState>
                ) : (
                    <OccurrenceTable
                        occurrences={occurrences}
                        canManage={canManage}
                    />
                )}
            </Panel>

            <Panel className="mt-6">
                <PanelHeader title="Scheduled log sheets" />
                {schedules.length === 0 && !canManage && (
                    <p className="px-4 py-3 text-sm text-muted-foreground">
                        No sheet is scheduled yet.
                    </p>
                )}
                <ul className="divide-y">
                    {schedules.map((s) => (
                        <ScheduleItem
                            key={s.id}
                            schedule={s}
                            options={options}
                            canManage={canManage}
                        />
                    ))}
                </ul>
                {canManage && (
                    <PanelBody>
                        <NewSchedule options={options} />
                    </PanelBody>
                )}
            </Panel>
        </>
    );
}

function ScheduleItem({
    schedule: s,
    options,
    canManage,
}: {
    schedule: ScheduleRow;
    options: Props['options'];
    canManage: boolean;
}) {
    const [open, setOpen] = useState(false);

    return (
        <li className="px-4 py-3 text-sm">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="font-medium">
                        {s.sheet.code} · {s.sheet.name}
                        {s.resource && ` · ${s.resource.label}`}
                    </p>
                    <p className="text-muted-foreground">
                        {recurrenceLabel(
                            s.frequency,
                            s.weekdays,
                            s.dayOfMonth,
                            s.interval,
                        )}{' '}
                        ·{' '}
                        {s.times.length === 1
                            ? `opens ${s.times[0].opens}, due ${s.times[0].due}`
                            : `${s.times.length} readings: ${s.times.map((t) => t.due).join(', ')}`}
                        , late for {s.lateMinutes} min ({s.timezone}) ·{' '}
                        {s.responsible?.name ??
                            (s.responsibility === 'shared'
                                ? 'anyone assigned'
                                : `one each: ${s.responsibility === 'individual' ? 'per person' : `per ${s.responsibility}`}`)}{' '}
                        ·{' '}
                        {s.completion === 'reviewed'
                            ? 'done once reviewed'
                            : 'done once submitted'}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <Status value={s.state} />
                    {canManage && (
                        <LifecycleActions
                            state={s.state}
                            what="schedule"
                            urls={{
                                pause: pause(s.id).url,
                                resume: resume(s.id).url,
                                end: end(s.id).url,
                            }}
                        />
                    )}
                    {canManage && s.state !== 'ended' && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setOpen(!open)}
                        >
                            {open ? 'Close' : 'Change'}
                        </Button>
                    )}
                </div>
            </div>
            {open && (
                <div className="mt-3 rounded-md border p-4">
                    <ScheduleForm
                        url={update(s.id).url}
                        method="put"
                        initial={s}
                        members={options.members}
                        onDone={() => setOpen(false)}
                    />
                </div>
            )}
        </li>
    );
}

function NewSchedule({ options }: { options: Props['options'] }) {
    const [sheet, setSheet] = useState('');

    return (
        <div className="grid gap-4">
            <SelectField
                label="Schedule a log sheet"
                value={sheet}
                onChange={setSheet}
                options={options.sheets.filter((s) =>
                    options.schedulable.includes(s.value),
                )}
                empty="Choose a published log sheet…"
                hint="Only sheets recorded as scheduled are listed; set that in a sheet's template."
                className="max-w-md"
            />
            {sheet && (
                <ScheduleForm
                    key={sheet}
                    url={store(sheet).url}
                    method="post"
                    members={options.members}
                    assets={options.sheetAssets[sheet] ?? []}
                    onDone={() => setSheet('')}
                />
            )}
        </div>
    );
}

function ScheduleForm({
    url,
    method,
    initial,
    members,
    assets = [],
    onDone,
}: {
    url: string;
    method: 'post' | 'put';
    initial?: ScheduleRow;
    members: Option[];
    /** ADR-0031: assets this new schedule may be for. A schedule keeps its asset. */
    assets?: Option[];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        frequency: initial?.frequency ?? 'daily',
        weekdays: initial?.weekdays ?? [1],
        day_of_month: String(initial?.dayOfMonth ?? 1),
        interval: String(initial?.interval ?? 4),
        // Every N hours keeps only its first reading here; the server repeats it.
        times:
            initial?.frequency === 'hourly'
                ? initial.times.slice(0, 1)
                : (initial?.times ?? [{ opens: '07:00', due: '09:00' }]),
        late_minutes: String(initial?.lateMinutes ?? 240),
        timezone:
            initial?.timezone ??
            Intl.DateTimeFormat().resolvedOptions().timeZone,
        starts_on: initial?.startsOn ?? new Date().toISOString().slice(0, 10),
        ends_on: initial?.endsOn ?? '',
        responsible_id: initial?.responsible?.id ?? '',
        responsibility: (initial?.responsibility ?? 'shared') as string,
        resource_id: initial?.resource?.id ?? '',
        completion: initial?.completion ?? 'submitted',
        reminders: initial?.reminders ?? ['due', 'after:0'],
        reminder_channels: (initial?.reminderChannels ?? null) as
            Channel[] | null,
    });
    const set = (patch: Partial<typeof data>) => setData({ ...data, ...patch });

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.visit(url, {
                    method,
                    data: {
                        ...data,
                        times:
                            data.frequency === 'hourly'
                                ? data.times.slice(0, 1)
                                : data.times,
                        ends_on: data.ends_on || null,
                        responsible_id: data.responsible_id || null,
                        resource_id: data.resource_id || null,
                    },
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            {!initial && assets.length > 0 && (
                <SelectField
                    label="For asset"
                    value={data.resource_id}
                    onChange={(resource_id) => set({ resource_id })}
                    options={assets}
                    empty="The whole sheet (any asset)"
                    error={errors.resource_id}
                    hint="One schedule per asset keeps each asset's readings apart: another asset's reading never completes it."
                    className="sm:col-span-2"
                />
            )}
            {initial?.resource && (
                <p className="text-sm text-muted-foreground sm:col-span-2">
                    For {initial.resource.label}. A schedule keeps its asset.
                </p>
            )}
            <SelectField
                label="Expected"
                value={data.frequency}
                onChange={(frequency) =>
                    set({ frequency: frequency as typeof data.frequency })
                }
                options={frequencyOptions(true)}
                error={errors.frequency}
            />
            {(data.frequency === 'hourly' ||
                data.frequency === 'every_n_days') && (
                <TextField
                    label={
                        data.frequency === 'hourly'
                            ? 'Every how many hours'
                            : 'Every how many days'
                    }
                    value={data.interval}
                    onChange={(interval) => set({ interval })}
                    inputMode="numeric"
                    error={errors.interval}
                    hint={
                        data.frequency === 'hourly'
                            ? '1, 2, 3, 4, 6, 8 or 12. The reading below repeats through the day.'
                            : 'Counted from the start date.'
                    }
                />
            )}
            {(data.frequency === 'weekly' ||
                data.frequency === 'fortnightly') && (
                <WeekdayPicker
                    value={data.weekdays}
                    onChange={(weekdays) => set({ weekdays })}
                    error={errors.weekdays}
                />
            )}
            {(data.frequency === 'monthly' ||
                data.frequency === 'quarterly') && (
                <TextField
                    label="Day of the month"
                    value={data.day_of_month}
                    onChange={(day_of_month) => set({ day_of_month })}
                    inputMode="numeric"
                    error={errors.day_of_month}
                />
            )}
            <TimesEditor
                value={
                    data.frequency === 'hourly'
                        ? data.times.slice(0, 1)
                        : data.times
                }
                onChange={(times) => set({ times })}
                errors={errors}
            />
            <TextField
                label="Accepted late for (minutes)"
                value={data.late_minutes}
                onChange={(late_minutes) => set({ late_minutes })}
                inputMode="numeric"
                error={errors.late_minutes}
                hint="After this, a missing entry is missed."
            />
            <TextField
                label="Time zone"
                value={data.timezone}
                onChange={(timezone) => set({ timezone })}
                error={errors.timezone}
            />
            <TextField
                label="First day"
                type="date"
                value={data.starts_on}
                onChange={(starts_on) => set({ starts_on })}
                error={errors.starts_on}
            />
            <TextField
                label="Last day (optional)"
                type="date"
                value={data.ends_on}
                onChange={(ends_on) => set({ ends_on })}
                error={errors.ends_on}
            />
            <SelectField
                label="Who completes the expected entries"
                value={data.responsibility}
                onChange={(responsibility) => set({ responsibility })}
                options={RESPONSIBILITIES}
                hint="From the sheet's assignments (Configuration › Assignments)."
                error={errors.responsibility}
            />
            <SelectField
                label="Responsible"
                value={data.responsible_id}
                onChange={(responsible_id) => set({ responsible_id })}
                options={members}
                empty="Anyone who writes on the sheet"
                error={errors.responsible_id}
            />
            <SelectField
                label="Done when the entry is"
                value={data.completion}
                onChange={(completion) =>
                    set({ completion: completion as typeof data.completion })
                }
                options={[
                    { value: 'submitted', label: 'Submitted' },
                    { value: 'reviewed', label: 'Reviewed' },
                ]}
                error={errors.completion}
            />
            <ReminderPicker
                value={data.reminders}
                presets={PRESETS}
                onChange={(reminders) => set({ reminders })}
                error={errors.reminders}
            />
            <ChannelPicker
                value={data.reminder_channels}
                onChange={(reminder_channels) => set({ reminder_channels })}
                error={errors.reminder_channels}
            />
            {initial && (
                <p className="text-xs text-muted-foreground sm:col-span-2">
                    Changes apply from now on. Expected entries already open or
                    settled keep their times.
                </p>
            )}
            {errors.schedule && (
                <p className="text-xs text-destructive sm:col-span-2">
                    {errors.schedule}
                </p>
            )}
            <div className="sm:col-span-2">
                <Button type="submit">
                    {initial ? 'Save schedule' : 'Schedule'}
                </Button>
            </div>
        </form>
    );
}

/**
 * The readings expected each day (ADR-0030 §4.2): each opens and is due
 * at its own time. A due time before the opening time is the next day.
 */
function TimesEditor({
    value,
    onChange,
    errors,
}: {
    value: { opens: string; due: string }[];
    onChange: (value: { opens: string; due: string }[]) => void;
    errors: Record<string, string>;
}) {
    const patch = (i: number, next: Partial<{ opens: string; due: string }>) =>
        onChange(value.map((t, j) => (j === i ? { ...t, ...next } : t)));
    const error =
        errors.times ??
        errors.opens_time ??
        errors.due_time ??
        Object.entries(errors).find(([k]) => k.startsWith('times.'))?.[1];

    return (
        <div className="grid gap-2 sm:col-span-2">
            <span className="text-sm font-medium">Readings each day</span>
            {value.map((t, i) => (
                <div key={i} className="flex flex-wrap items-end gap-2">
                    <TextField
                        label={`Opens${value.length > 1 ? ` (${i + 1})` : ''}`}
                        type="time"
                        value={t.opens}
                        onChange={(opens) => patch(i, { opens })}
                        className="w-36"
                    />
                    <TextField
                        label="Due"
                        type="time"
                        value={t.due}
                        onChange={(due) => patch(i, { due })}
                        className="w-36"
                    />
                    {t.due !== '' && t.due < t.opens && (
                        <span className="pb-2 text-xs text-muted-foreground">
                            due the next day
                        </span>
                    )}
                    {value.length > 1 && (
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            onClick={() =>
                                onChange(value.filter((_, j) => j !== i))
                            }
                        >
                            Remove
                        </Button>
                    )}
                </div>
            ))}
            {error && <p className="text-sm text-destructive">{error}</p>}
            {value.length < 24 && (
                <div>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            onChange([...value, { opens: '', due: '' }])
                        }
                    >
                        Add a reading
                    </Button>
                </div>
            )}
            <p className="text-xs text-muted-foreground">
                Each reading is expected on its own and must be due before the
                next one opens. Logsheet lists them; people still write each
                entry.
            </p>
        </div>
    );
}
