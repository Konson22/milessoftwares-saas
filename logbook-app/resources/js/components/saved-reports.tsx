import { router, usePage } from '@inertiajs/react';
import { Bookmark, Trash2 } from 'lucide-react';
import type { RequestPayload } from '@inertiajs/core';
import { useState } from 'react';
import { Button } from '@miles/ui/components/ui/button';
import { useConfirm } from '@/components/dialogs';
import { Check, SelectField, TextField } from '@/components/fields';
import * as saved from '@/routes/reports/saved';

export type SavedReport = {
    id: string;
    name: string;
    view: string;
    period: string;
    periodLabel: string;
    shared: boolean;
    mine: boolean;
    by: string;
    canChange: boolean;
};

/** The quick period buttons of Reports, as a saved rolling period. */
const FROM_QUICK: Record<string, string> = {
    today: 'today',
    '7': 'last_7',
    '30': 'last_30',
    month: 'this_month',
};

/**
 * ADR-0037 A13: open a saved report, or keep the one on screen (its view,
 * filters and period) under a name, private or shared. Opening a shared
 * report shows the reader only what they may see.
 */
export function SavedReportsBar({
    reports,
    current,
    view,
    filters,
    options,
    quickPeriod,
    periods,
}: {
    reports: SavedReport[];
    current: string | null;
    view: string;
    filters: Record<string, string | number | boolean>;
    options: { month?: string | null; field?: string | null };
    quickPeriod: string | null;
    periods: Record<string, string>;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const confirm = useConfirm();
    const active = reports.find((r) => r.id === current) ?? null;
    const [saving, setSaving] = useState(false);
    const [data, setData] = useState({
        name: '',
        period: (quickPeriod && FROM_QUICK[quickPeriod]) || 'fixed',
        shared: false,
    });
    const body = (extra: Record<string, string | boolean>): RequestPayload => ({
        view,
        filters,
        options: Object.fromEntries(
            Object.entries(options).filter(([, v]) => v),
        ),
        ...extra,
    });

    return (
        <div className="grid gap-3 border-t border-[#ebebeb] px-4 py-3">
            <div className="flex flex-wrap items-center gap-2">
                <Bookmark className="size-4 text-muted-foreground" />
                {reports.length > 0 && (
                    <select
                        aria-label="Saved reports"
                        value={current ?? ''}
                        onChange={(e) =>
                            e.target.value &&
                            router.visit(saved.open(e.target.value).url)
                        }
                        className="h-9 min-w-56 rounded-md border border-[#c7c7c7] bg-card px-2.5 text-sm"
                    >
                        <option value="">Open a saved report…</option>
                        {reports.map((r) => (
                            <option key={r.id} value={r.id}>
                                {r.name}
                                {r.shared ? ' · shared' : ''}
                                {r.mine ? '' : ` · by ${r.by}`}
                            </option>
                        ))}
                    </select>
                )}
                {active && (
                    <span className="text-xs text-muted-foreground">
                        {active.periodLabel}
                        {active.shared
                            ? ' · shared with readers of reports'
                            : ''}
                    </span>
                )}
                <div className="ml-auto flex gap-2">
                    {active?.canChange && (
                        <>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    router.put(
                                        saved.update(active.id).url,
                                        body({
                                            name: active.name,
                                            period: active.period,
                                            shared: active.shared,
                                        }),
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Update with these filters
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={async () => {
                                    if (
                                        await confirm({
                                            title: `Remove “${active.name}”?`,
                                            message: active.shared
                                                ? 'It is shared: it goes for everyone. No records are removed.'
                                                : 'No records are removed.',
                                            confirmLabel: 'Remove',
                                            destructive: true,
                                        })
                                    ) {
                                        router.delete(
                                            saved.destroy(active.id).url,
                                        );
                                    }
                                }}
                            >
                                <Trash2 /> Remove
                            </Button>
                        </>
                    )}
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setSaving(!saving)}
                    >
                        Save this report
                    </Button>
                </div>
            </div>
            {saving && (
                <form
                    className="flex flex-wrap items-end gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.post(saved.store().url, body(data), {
                            onSuccess: () => setSaving(false),
                        });
                    }}
                >
                    <TextField
                        label="Name"
                        value={data.name}
                        onChange={(name) => setData({ ...data, name })}
                        error={errors.name}
                    />
                    <SelectField
                        label="Period each time it opens"
                        value={data.period}
                        onChange={(period) => setData({ ...data, period })}
                        options={Object.entries(periods).map(
                            ([value, label]) => ({ value, label }),
                        )}
                    />
                    <Check
                        label="Share with everyone who reads reports"
                        checked={data.shared}
                        onChange={(shared) => setData({ ...data, shared })}
                    />
                    <Button type="submit">Save</Button>
                </form>
            )}
        </div>
    );
}
