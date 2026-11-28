import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Plus } from 'lucide-react';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { SelectField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { Option } from '@/lib/logbook';
import { create } from '@/routes/requests';
import { calendar, show } from '@/routes/resources';

type Hold = {
    id: string;
    kind: string;
    label: string;
    status: string;
    from: string;
    to: string;
    overdue: boolean;
    reference: string | null;
    link: string | null;
    project: string | null;
    flag?: string | null;
};

type Props = {
    view: 'day' | 'week' | 'month' | 'timeline';
    date: string;
    from: string;
    to: string;
    days: number;
    assets: {
        id: string;
        label: string;
        location: string | null;
        holds: Hold[];
    }[];
    filters: Record<string, string>;
    options: {
        categories: Option[];
        locations: Option[];
        departments: Option[];
        kinds: Option[];
        members: Option[];
    };
    canRequest: boolean;
};

/** Solid fills per kind of hold (no opacity, no gradients). */
const COLOURS: Record<string, string> = {
    request: 'bg-[#2f6fdf] text-white',
    rental: 'bg-[#7a4fd6] text-white',
    trip: 'bg-[#0f8a7e] text-white',
    manual: 'bg-[#64748b] text-white',
    hired_in: 'bg-[#c9d6ea] text-[#1e3a64]',
    maintenance: 'bg-[#e2a300] text-[#3d2a00]',
    restricted: 'bg-[#c01c1c] text-white',
    busy: 'bg-[#94a3b8] text-white',
};

const VIEWS = [
    { value: 'day', label: 'Day' },
    { value: 'week', label: 'Week' },
    { value: 'month', label: 'Month' },
    { value: 'timeline', label: 'Timeline' },
];

function shift(date: string, view: Props['view'], days: number, dir: number) {
    const d = new Date(`${date}T00:00:00`);
    if (view === 'month') {
        d.setMonth(d.getMonth() + dir);
    } else {
        d.setDate(d.getDate() + dir * (view === 'day' ? 1 : days));
    }

    const p = (n: number) => String(n).padStart(2, '0');

    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

/**
 * The availability calendar (ADR-0036 phase 2): assets as rows and their
 * holds as bars across the period. Bars of others' bookings show only
 * "Not available" to viewers without reach.
 */
export default function AvailabilityCalendar({
    view,
    date,
    from,
    to,
    days,
    assets,
    filters,
    options,
    canRequest,
}: Props) {
    const start = new Date(from).getTime();
    const span = new Date(to).getTime() - start;
    const go = (patch: Record<string, string | undefined>) =>
        router.get(
            calendar().url,
            { view, date, ...filters, ...patch },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    const filter = (key: string) => (v: string) =>
        go({ [key]: v || undefined });
    const ticks =
        view === 'day'
            ? Array.from({ length: 12 }, (_, i) => ({
                  at: (i * 2) / 24,
                  label: `${String(i * 2).padStart(2, '0')}:00`,
              }))
            : Array.from({ length: days }, (_, i) => {
                  const d = new Date(start + (i * span) / days);

                  return {
                      at: i / days,
                      label:
                          days > 14
                              ? String(d.getDate())
                              : d.toLocaleDateString(undefined, {
                                    weekday: 'short',
                                    day: 'numeric',
                                }),
                  };
              });
    const bar = (h: Hold) => {
        const a = Math.max(0, (new Date(h.from).getTime() - start) / span);
        const b = Math.min(1, (new Date(h.to).getTime() - start) / span);

        return {
            left: `${a * 100}%`,
            width: `${Math.max(0.6, (b - a) * 100)}%`,
        };
    };

    return (
        <>
            <Head title="Availability calendar" />
            <PageHeader
                title="Availability calendar"
                description="Bookings, hires, trips, maintenance and restrictions on each asset."
                actions={
                    canRequest && (
                        <Button asChild>
                            <Link href={create().url}>
                                <Plus className="size-4" />
                                Request assets
                            </Link>
                        </Button>
                    )
                }
            />
            <Panel>
                <PanelToolbar>
                    <div className="flex items-center gap-1">
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                go({ date: shift(date, view, days, -1) })
                            }
                            aria-label="Earlier"
                        >
                            <ChevronLeft className="size-4" />
                        </Button>
                        <input
                            type="date"
                            value={date}
                            onChange={(e) => go({ date: e.target.value })}
                            className="h-8 rounded-md border px-2 text-sm"
                        />
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                go({ date: shift(date, view, days, 1) })
                            }
                            aria-label="Later"
                        >
                            <ChevronRight className="size-4" />
                        </Button>
                    </div>
                    <div className="flex gap-1">
                        {VIEWS.map((v) => (
                            <Button
                                key={v.value}
                                size="sm"
                                variant={
                                    view === v.value ? 'default' : 'outline'
                                }
                                onClick={() =>
                                    router.get(
                                        calendar().url,
                                        { ...filters, view: v.value, date },
                                        { preserveState: true, replace: true },
                                    )
                                }
                            >
                                {v.label}
                            </Button>
                        ))}
                    </div>
                </PanelToolbar>
                <div className="grid gap-3 border-b p-4 sm:grid-cols-3 lg:grid-cols-6">
                    <SelectField
                        label="Kind of asset"
                        value={filters.category ?? ''}
                        onChange={filter('category')}
                        options={options.categories}
                        empty="All"
                    />
                    <SelectField
                        label="Location"
                        value={filters.location ?? ''}
                        onChange={filter('location')}
                        options={options.locations}
                        empty="All"
                    />
                    <SelectField
                        label="Showing"
                        value={filters.kind ?? ''}
                        onChange={filter('kind')}
                        options={options.kinds}
                        empty="Everything"
                    />
                    <SelectField
                        label="Department"
                        value={filters.department ?? ''}
                        onChange={filter('department')}
                        options={options.departments}
                        empty="All"
                    />
                    <SelectField
                        label="Person"
                        value={filters.user ?? ''}
                        onChange={filter('user')}
                        options={options.members}
                        empty="Anyone"
                    />
                    <label className="grid gap-1 text-sm">
                        <span className="font-medium">Project</span>
                        <input
                            defaultValue={filters.project ?? ''}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    go({
                                        project:
                                            e.currentTarget.value || undefined,
                                    });
                                }
                            }}
                            className="h-9 rounded-md border px-2"
                            placeholder="Press Enter"
                        />
                    </label>
                </div>
                <div className="overflow-x-auto">
                    <div className="min-w-[760px]">
                        <div className="flex border-b text-xs text-muted-foreground">
                            <div className="w-56 shrink-0 px-4 py-2">Asset</div>
                            <div className="relative h-8 flex-1">
                                {ticks.map((t) => (
                                    <span
                                        key={t.at}
                                        className="absolute top-2 border-l pl-1"
                                        style={{ left: `${t.at * 100}%` }}
                                    >
                                        {t.label}
                                    </span>
                                ))}
                            </div>
                        </div>
                        {assets.length === 0 && (
                            <p className="p-6 text-center text-sm text-muted-foreground">
                                No assets match.
                            </p>
                        )}
                        {assets.map((a) => (
                            <div
                                key={a.id}
                                className="flex border-b last:border-0"
                            >
                                <div className="w-56 shrink-0 px-4 py-2 text-sm">
                                    <Link
                                        href={show(a.id).url}
                                        className="font-medium text-primary hover:underline"
                                    >
                                        {a.label}
                                    </Link>
                                    {a.location && (
                                        <div className="text-xs text-muted-foreground">
                                            {a.location}
                                        </div>
                                    )}
                                </div>
                                <div className="relative min-h-12 flex-1 bg-[#f8fafc]">
                                    {ticks.map((t) => (
                                        <span
                                            key={t.at}
                                            className="absolute inset-y-0 border-l border-[#e2e8f0]"
                                            style={{ left: `${t.at * 100}%` }}
                                        />
                                    ))}
                                    {a.holds.map((h, i) => {
                                        const title = `${h.label}${h.reference ? ` · ${h.reference}` : ''}${h.project ? ` · ${h.project}` : ''}${h.overdue ? ' · overdue' : ''}${h.flag ? ` · affected: ${h.flag}` : ''}`;
                                        const cls = `absolute h-5 truncate rounded px-1 text-[11px] leading-5 ${COLOURS[h.kind] ?? COLOURS.busy} ${h.overdue || h.flag ? 'ring-2 ring-[#c01c1c]' : ''}`;
                                        const style = {
                                            ...bar(h),
                                            top: `${6 + (i % 2) * 22}px`,
                                        };

                                        return h.link ? (
                                            <Link
                                                key={`${h.kind}-${h.id}`}
                                                href={`/logbook/${h.link}`}
                                                className={cls}
                                                style={style}
                                                title={title}
                                            >
                                                {h.reference ?? h.label}
                                            </Link>
                                        ) : (
                                            <span
                                                key={`${h.kind}-${h.id}`}
                                                className={cls}
                                                style={style}
                                                title={title}
                                            >
                                                {h.reference ?? h.label}
                                            </span>
                                        );
                                    })}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
                <div className="flex flex-wrap gap-3 border-t p-3 text-xs">
                    {options.kinds.map((k) => (
                        <span key={k.value} className="flex items-center gap-1">
                            <span
                                className={`inline-block size-3 rounded ${COLOURS[k.value] ?? COLOURS.busy}`}
                            />
                            {k.label}
                        </span>
                    ))}
                    <span className="flex items-center gap-1">
                        <span
                            className={`inline-block size-3 rounded ${COLOURS.busy}`}
                        />
                        Not available (details hidden)
                    </span>
                </div>
            </Panel>
        </>
    );
}
