import { Building2, CalendarDays, Gauge, Timer } from 'lucide-react';
import {
    CartesianGrid,
    Line,
    LineChart,
    ReferenceLine,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import {
    CHART,
    ChartTooltip,
    LegendItem,
    STATUS,
    tickStyle,
} from '@/components/dashboard/chart-kit';
import { Shell, useOpenRecord } from '@/components/report-views';
import { formatDate, formatDateTime } from '@/lib/logbook';

/*
 * ADR-0037 A13: the calendar, session and measurement views of Reports.
 * Solid colours only; every colour is shown with its words.
 */

export type CalendarData = {
    month: string;
    days: {
        day: string;
        entries: number;
        exceptions: number;
        expected: number;
        completed: number;
        late: number;
        missed: number;
        excused: number;
        open: number;
    }[];
};

export type SessionsData = {
    rows: {
        id: string;
        reference: string;
        status: string;
        open: boolean;
        sheet: string;
        asset: string | null;
        by: string;
        startedAt: string;
        endedAt: string | null;
        minutes: number;
        pausedMinutes: number;
        usage: string | null;
        fuel: number | null;
    }[];
    totals: {
        open: number;
        closed: number;
        minutes: number;
        average: number | null;
        paused: number;
    };
    limited: boolean;
};

export type MeasurementData = {
    fields: { value: string; label: string }[];
    field: string | null;
    unit: string | null;
    bands: {
        warnMin: number | null;
        warnMax: number | null;
        criticalMin: number | null;
        criticalMax: number | null;
    } | null;
    source: string | null;
    points: {
        id: string;
        reference: string;
        at: string;
        value: number;
        band: 'warning' | 'critical' | null;
        asset: string | null;
    }[];
    limited: boolean;
};

const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

export const duration = (minutes: number) =>
    minutes < 60
        ? `${minutes} min`
        : `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`;

function shiftMonth(month: string, by: number): string {
    const [y, m] = month.split('-').map(Number);
    const d = new Date(y, m - 1 + by, 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

/** A month: entries and exceptions a day, and the expected readings met, late or missed. */
export function CalendarView({
    data,
    onMonth,
    onDay,
}: {
    data: CalendarData;
    onMonth: (month: string) => void;
    onDay: (day: string) => void;
}) {
    const first = new Date(`${data.month}-01T00:00:00`);
    const lead = (first.getDay() + 6) % 7;
    const title = first.toLocaleDateString(undefined, {
        month: 'long',
        year: 'numeric',
    });
    const sum = (k: keyof CalendarData['days'][number]) =>
        data.days.reduce((s, d) => s + (d[k] as number), 0);

    return (
        <Shell
            title="Calendar"
            icon={CalendarDays}
            note="by when the activity happened"
        >
            <div className="flex flex-wrap items-center gap-2 border-b border-[#ebebeb] px-4 py-3">
                <button
                    type="button"
                    className="rounded-md border px-2.5 py-1 text-sm"
                    onClick={() => onMonth(shiftMonth(data.month, -1))}
                >
                    Previous
                </button>
                <span className="min-w-36 text-center text-sm font-semibold">
                    {title}
                </span>
                <button
                    type="button"
                    className="rounded-md border px-2.5 py-1 text-sm"
                    onClick={() => onMonth(shiftMonth(data.month, 1))}
                >
                    Next
                </button>
                <p className="ml-auto text-sm text-muted-foreground tabular-nums">
                    {sum('entries')} entries · {sum('exceptions')} with
                    exceptions · {sum('completed')} of {sum('expected')}{' '}
                    expected met · {sum('late')} late · {sum('missed')} missed
                </p>
            </div>
            <div className="overflow-x-auto p-3">
                <div className="grid min-w-[640px] grid-cols-7 gap-1">
                    {WEEKDAYS.map((w) => (
                        <div
                            key={w}
                            className="px-1 text-xs font-medium text-muted-foreground"
                        >
                            {w}
                        </div>
                    ))}
                    {Array.from({ length: lead }, (_, i) => (
                        <div key={`lead-${i}`} />
                    ))}
                    {data.days.map((d) => (
                        <button
                            key={d.day}
                            type="button"
                            onClick={() => onDay(d.day)}
                            disabled={d.entries === 0}
                            aria-label={`${formatDate(d.day)}: ${d.entries} entries, ${d.missed} missed`}
                            className={`grid min-h-20 content-start gap-0.5 rounded-md border p-1.5 text-left text-xs ${
                                d.missed > 0
                                    ? 'border-[#f2b8b5] bg-[#fdecec]'
                                    : 'bg-card'
                            } enabled:hover:border-primary`}
                        >
                            <span className="font-semibold">
                                {Number(d.day.slice(8))}
                            </span>
                            {d.entries > 0 && (
                                <span>
                                    {d.entries}{' '}
                                    {d.entries === 1 ? 'entry' : 'entries'}
                                </span>
                            )}
                            {d.exceptions > 0 && (
                                <span className="text-[#b45309]">
                                    {d.exceptions} flagged
                                </span>
                            )}
                            {d.expected > 0 && (
                                <span className="text-muted-foreground">
                                    {d.completed}/{d.expected} expected
                                </span>
                            )}
                            {d.late > 0 && (
                                <span className="text-[#b45309]">
                                    {d.late} late
                                </span>
                            )}
                            {d.missed > 0 && (
                                <span className="font-medium text-[#b42318]">
                                    {d.missed} missed
                                </span>
                            )}
                        </button>
                    ))}
                </div>
            </div>
        </Shell>
    );
}

/** Sessions: open first, then closed, with time, pauses and usage. */
export function SessionsView({ data }: { data: SessionsData }) {
    const open = useOpenRecord();
    const t = data.totals;

    return (
        <Shell
            title="Sessions"
            icon={Timer}
            note="entries recorded with a start and an end"
        >
            <dl className="grid grid-cols-2 gap-4 border-b border-[#ebebeb] px-4 py-3 sm:grid-cols-4">
                {(
                    [
                        ['Open now', t.open],
                        ['Closed', t.closed],
                        ['Time recorded', duration(t.minutes)],
                        [
                            'Average session',
                            t.average === null ? '—' : duration(t.average),
                        ],
                    ] as const
                ).map(([label, value]) => (
                    <div key={label}>
                        <dt className="text-xs text-muted-foreground">
                            {label}
                        </dt>
                        <dd className="text-lg font-semibold tabular-nums">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
            {data.rows.length === 0 ? (
                <p className="px-4 py-10 text-center text-sm text-muted-foreground">
                    No sessions in these filters.
                </p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="bg-[#f8f9fa] text-left text-xs text-muted-foreground">
                                <th className="px-4 py-2 font-medium">
                                    Session
                                </th>
                                <th className="px-3 py-2 font-medium">Asset</th>
                                <th className="px-3 py-2 font-medium">By</th>
                                <th className="px-3 py-2 font-medium">
                                    Started
                                </th>
                                <th className="px-3 py-2 font-medium">Ended</th>
                                <th className="px-3 py-2 text-right font-medium">
                                    Duration
                                </th>
                                <th className="px-3 py-2 text-right font-medium">
                                    Paused
                                </th>
                                <th className="px-3 py-2 text-right font-medium">
                                    Usage
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#f0f0f0]">
                            {data.rows.map((r) => (
                                <tr key={r.id}>
                                    <td className="px-4 py-2">
                                        {r.open ? (
                                            <span className="font-medium">
                                                {r.reference}
                                            </span>
                                        ) : (
                                            <button
                                                type="button"
                                                className="font-medium text-primary hover:underline"
                                                onClick={() => open(r.id)}
                                            >
                                                {r.reference}
                                            </button>
                                        )}
                                        <span className="block text-xs text-muted-foreground">
                                            {r.sheet}
                                        </span>
                                    </td>
                                    <td className="px-3 py-2">
                                        {r.asset ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">{r.by}</td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {formatDateTime(r.startedAt)}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {r.open ? (
                                            <span className="rounded bg-[#e6f4ea] px-1.5 py-0.5 text-xs font-medium text-[#137333]">
                                                Open
                                            </span>
                                        ) : (
                                            formatDateTime(r.endedAt)
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {duration(r.minutes)}
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {r.pausedMinutes > 0
                                            ? duration(r.pausedMinutes)
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {r.usage ?? '—'}
                                        {r.fuel !== null && (
                                            <span className="block text-xs text-muted-foreground">
                                                {r.fuel} L estimated
                                            </span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {data.limited && (
                        <p className="border-t px-4 py-2 text-xs text-muted-foreground">
                            Showing the latest {data.rows.length}. Narrow the
                            period to see the rest.
                        </p>
                    )}
                </div>
            )}
        </Shell>
    );
}

/** One number over time, with its warning and critical limits. */
export function MeasurementView({
    data,
    sheetChosen,
    onField,
}: {
    data: MeasurementData | null;
    sheetChosen: boolean;
    onField: (field: string) => void;
}) {
    const open = useOpenRecord();
    if (!sheetChosen || data === null) {
        return (
            <Shell title="Measurement" icon={Gauge}>
                <p className="px-4 py-10 text-center text-sm text-muted-foreground">
                    {sheetChosen
                        ? 'This log sheet has no number fields.'
                        : 'Choose one log sheet in the filters: a measurement follows one number field of one sheet.'}
                </p>
            </Shell>
        );
    }
    const unit = data.unit ? ` ${data.unit}` : '';
    const rows = data.points.map((p) => ({
        ...p,
        time: new Date(p.at).getTime(),
    }));
    const counts = {
        warning: data.points.filter((p) => p.band === 'warning').length,
        critical: data.points.filter((p) => p.band === 'critical').length,
    };
    const lines: { y: number; colour: string; label: string }[] = [];
    const b = data.bands;
    if (b) {
        if (b.warnMin !== null)
            lines.push({ y: b.warnMin, colour: STATUS.warning, label: 'Low' });
        if (b.warnMax !== null)
            lines.push({ y: b.warnMax, colour: STATUS.warning, label: 'High' });
        if (b.criticalMin !== null)
            lines.push({
                y: b.criticalMin,
                colour: STATUS.critical,
                label: 'Critical low',
            });
        if (b.criticalMax !== null)
            lines.push({
                y: b.criticalMax,
                colour: STATUS.critical,
                label: 'Critical high',
            });
    }
    const dot = (props: {
        cx?: number;
        cy?: number;
        payload?: (typeof rows)[number];
    }) => {
        const band = props.payload?.band;
        return (
            <circle
                key={props.payload?.id}
                cx={props.cx}
                cy={props.cy}
                r={band ? 4 : 2.5}
                fill={
                    band === 'critical'
                        ? STATUS.critical
                        : band === 'warning'
                          ? STATUS.warning
                          : CHART.series
                }
                stroke="#ffffff"
                strokeWidth={1}
                style={{ cursor: 'pointer' }}
                onClick={() => props.payload && open(props.payload.id)}
            />
        );
    };

    return (
        <Shell
            title="Measurement"
            icon={Gauge}
            note={data.source ?? 'no normal range or threshold set'}
        >
            <div className="flex flex-wrap items-end gap-3 border-b border-[#ebebeb] px-4 py-3">
                <label className="grid gap-1 text-xs font-medium text-muted-foreground">
                    Field
                    <select
                        value={data.field ?? ''}
                        onChange={(e) => onField(e.target.value)}
                        className="h-9 rounded-md border border-[#c7c7c7] bg-card px-2.5 text-sm text-foreground"
                    >
                        {data.fields.map((f) => (
                            <option key={f.value} value={f.value}>
                                {f.label}
                            </option>
                        ))}
                    </select>
                </label>
                <ul className="ml-auto flex flex-wrap gap-4">
                    <LegendItem
                        colour={CHART.series}
                        label="Readings"
                        value={data.points.length}
                    />
                    <LegendItem
                        colour={STATUS.warning}
                        label="Warning"
                        value={counts.warning}
                    />
                    <LegendItem
                        colour={STATUS.critical}
                        label="Critical"
                        value={counts.critical}
                    />
                </ul>
            </div>
            {rows.length === 0 ? (
                <p className="px-4 py-10 text-center text-sm text-muted-foreground">
                    No readings of this field in these filters.
                </p>
            ) : (
                <div className="h-72 px-2 pt-4 pb-2">
                    <ResponsiveContainer width="100%" height="100%">
                        <LineChart data={rows}>
                            <CartesianGrid
                                stroke={CHART.grid}
                                vertical={false}
                            />
                            <XAxis
                                dataKey="time"
                                type="number"
                                scale="time"
                                domain={['dataMin', 'dataMax']}
                                tick={tickStyle}
                                stroke={CHART.axis}
                                tickFormatter={(t: number) =>
                                    new Date(t).toLocaleDateString(undefined, {
                                        day: 'numeric',
                                        month: 'short',
                                    })
                                }
                            />
                            <YAxis
                                tick={tickStyle}
                                stroke={CHART.axis}
                                width={48}
                                domain={['auto', 'auto']}
                            />
                            {lines.map((l) => (
                                <ReferenceLine
                                    key={l.label}
                                    y={l.y}
                                    stroke={l.colour}
                                    strokeDasharray="5 4"
                                    label={{
                                        value: `${l.label} ${l.y}${unit}`,
                                        position: 'insideTopRight',
                                        fill: CHART.tick,
                                        fontSize: 11,
                                    }}
                                />
                            ))}
                            <Tooltip
                                content={({ active, payload }) => {
                                    const p = payload?.[0]?.payload as
                                        (typeof rows)[number] | undefined;
                                    return (
                                        <ChartTooltip
                                            active={active}
                                            label={
                                                p
                                                    ? `${p.reference} · ${formatDateTime(p.at)}`
                                                    : undefined
                                            }
                                            rows={
                                                p
                                                    ? [
                                                          {
                                                              name:
                                                                  p.asset ??
                                                                  'Reading',
                                                              value: `${p.value}${unit}${p.band ? ` (${p.band})` : ''}`,
                                                              colour:
                                                                  p.band ===
                                                                  'critical'
                                                                      ? STATUS.critical
                                                                      : p.band ===
                                                                          'warning'
                                                                        ? STATUS.warning
                                                                        : CHART.series,
                                                          },
                                                      ]
                                                    : []
                                            }
                                        />
                                    );
                                }}
                            />
                            <Line
                                type="linear"
                                dataKey="value"
                                stroke={CHART.series}
                                strokeWidth={1.5}
                                dot={dot}
                                activeDot={false}
                                isAnimationActive={false}
                            />
                        </LineChart>
                    </ResponsiveContainer>
                </div>
            )}
            {data.limited && (
                <p className="border-t px-4 py-2 text-xs text-muted-foreground">
                    Showing the first {data.points.length} readings. Narrow the
                    period to see the rest.
                </p>
            )}
        </Shell>
    );
}

export type DepartmentFigures = {
    logbooks: number;
    sheets: number;
    entries: number;
    awaiting: number;
    returned: number;
    expected: number;
    onTime: number;
    late: number;
    missed: number;
    compliance: number | null;
    openExceptions: number;
    critical: number;
    overdueTasks: number;
};

export type DepartmentsData = {
    rows: (DepartmentFigures & { department: string | null; label: string })[];
    totals: DepartmentFigures;
};

export type SessionGroup = {
    key: string;
    label: string;
    sessions: number;
    minutes: number;
    paused: number;
    km: number;
    hours: number;
    fuel: number;
};

const DEPARTMENT_COLUMNS: [keyof DepartmentFigures, string][] = [
    ['logbooks', 'Logsheets'],
    ['sheets', 'Sheets'],
    ['entries', 'Entries'],
    ['awaiting', 'Awaiting review'],
    ['returned', 'Returned'],
    ['expected', 'Expected'],
    ['onTime', 'On time'],
    ['late', 'Late'],
    ['missed', 'Missed'],
    ['compliance', 'On-time rate'],
    ['openExceptions', 'Open exceptions'],
    ['critical', 'Critical'],
    ['overdueTasks', 'Overdue tasks'],
];

/** Figures that need attention are shown in red when above zero. */
const ALERT: (keyof DepartmentFigures)[] = [
    'missed',
    'critical',
    'overdueTasks',
];

function departmentCell(row: DepartmentFigures, key: keyof DepartmentFigures) {
    const v = row[key];
    return key === 'compliance' ? (v === null ? '—' : `${v}%`) : v;
}

/** A row per department: entries, reviews, scheduled readings, issues. */
export function DepartmentsView({ data }: { data: DepartmentsData }) {
    return (
        <Shell
            title="Departments"
            icon={Building2}
            note="by the department each logsheet belongs to"
        >
            {data.rows.length === 0 ? (
                <p className="px-4 py-10 text-center text-sm text-muted-foreground">
                    No logsheets in these filters.
                </p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="bg-[#f8f9fa] text-left text-xs text-muted-foreground">
                                <th className="px-4 py-2 font-medium">
                                    Department
                                </th>
                                {DEPARTMENT_COLUMNS.map(([key, label]) => (
                                    <th
                                        key={key}
                                        className="px-3 py-2 text-right font-medium"
                                    >
                                        {label}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#f0f0f0] tabular-nums">
                            {[
                                ...data.rows,
                                {
                                    ...data.totals,
                                    department: 'total',
                                    label: 'Total',
                                },
                            ].map((r) => (
                                <tr
                                    key={r.department ?? 'workspace'}
                                    className={
                                        r.department === 'total'
                                            ? 'bg-[#f8f9fa] font-semibold'
                                            : ''
                                    }
                                >
                                    <td className="px-4 py-2 font-medium">
                                        {r.label}
                                    </td>
                                    {DEPARTMENT_COLUMNS.map(([key]) => (
                                        <td
                                            key={key}
                                            className={`px-3 py-2 text-right ${ALERT.includes(key) && (r[key] ?? 0) > 0 ? 'font-semibold text-[#b42318]' : ''}`}
                                        >
                                            {departmentCell(r, key)}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Shell>
    );
}

function SessionTable({
    title,
    first,
    rows,
}: {
    title: string;
    first: string;
    rows: SessionGroup[];
}) {
    return (
        <Shell title={title} icon={Timer} note="closed sessions">
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="bg-[#f8f9fa] text-left text-xs text-muted-foreground">
                            <th className="px-4 py-2 font-medium">{first}</th>
                            {[
                                'Sessions',
                                'Time',
                                'Distance',
                                'Running',
                                'Fuel',
                            ].map((h) => (
                                <th
                                    key={h}
                                    className="px-3 py-2 text-right font-medium"
                                >
                                    {h}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#f0f0f0] tabular-nums">
                        {rows.map((r) => (
                            <tr key={r.key}>
                                <td className="px-4 py-2">{r.label}</td>
                                <td className="px-3 py-2 text-right">
                                    {r.sessions}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {duration(r.minutes)}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {r.km > 0 ? `${r.km} km` : '—'}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {r.hours > 0 ? `${r.hours} h` : '—'}
                                </td>
                                <td className="px-3 py-2 text-right">
                                    {r.fuel > 0 ? `${r.fuel} L` : '—'}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </Shell>
    );
}

/** The session report: closed sessions summed by asset and by person. */
export function SessionSummaryView({
    byAsset,
    byPerson,
}: {
    byAsset: SessionGroup[];
    byPerson: SessionGroup[];
}) {
    if (byAsset.length === 0) {
        return null;
    }

    return (
        <div className="grid gap-5 xl:grid-cols-2">
            <SessionTable title="By asset" first="Asset" rows={byAsset} />
            <SessionTable title="By person" first="Person" rows={byPerson} />
        </div>
    );
}
