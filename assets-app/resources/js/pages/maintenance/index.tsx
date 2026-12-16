import { Head, router } from '@inertiajs/react';
import {
    CircleCheck,
    ClipboardList,
    Clock,
    Search,
    Wrench,
} from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Input } from '@miles/ui/components/ui/input';
import { Pagination } from '@/components/entries-table';
import { Check, SelectField } from '@/components/fields';
import type {
    MaintenanceLabels,
    MaintenanceRow,
} from '@/components/maintenance';
import {
    MaintenanceTable,
    RequestMaintenanceForm,
} from '@/components/maintenance';
import { PageHeader } from '@/components/page-header';
import { Tabs, Toggle } from '@/components/work';
import type { Option, Paginated } from '@/lib/logbook';
import { index } from '@/routes/maintenance';

type Props = {
    filters: {
        tab: string;
        kind: string;
        resource: string;
        mine: boolean;
        q: string;
    };
    counts: Record<string, number>;
    records: Paginated<MaintenanceRow>;
    labels: MaintenanceLabels;
    canRequest: boolean;
    resources: Option[];
};

const TABS = [
    { value: 'open', label: 'Open' },
    { value: 'requested', label: 'To approve' },
    { value: 'work_orders', label: 'Work orders' },
    { value: 'to_verify', label: 'To verify' },
    { value: 'overdue', label: 'Overdue' },
    { value: 'done', label: 'Done' },
    { value: 'any', label: 'All' },
];

/** Maintenance (ADR-0034 phase 2): requests, work orders, verification. */
export default function MaintenanceIndex({
    filters,
    counts,
    records,
    labels,
    canRequest,
    resources,
}: Props) {
    const [q, setQ] = useState(filters.q);
    const query = (patch: Record<string, string | boolean>) => {
        const next = { ...filters, ...patch };

        return {
            tab: next.tab,
            kind: next.kind || undefined,
            resource: next.resource || undefined,
            q: next.q || undefined,
            mine: next.mine ? 1 : undefined,
        };
    };
    const go = (patch: Record<string, string | boolean>) =>
        router.get(index().url, query(patch), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });

    return (
        <>
            <Head title="Maintenance" />
            <PageHeader
                title="Maintenance"
                description="Requests, work orders and preventive services of every asset."
                actions={
                    canRequest && (
                        <Toggle label="Request maintenance">
                            {(close) => (
                                <RequestMaintenanceForm
                                    resources={resources}
                                    onDone={close}
                                />
                            )}
                        </Toggle>
                    )
                }
            />

            <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="To approve"
                    value={counts.requested ?? 0}
                    hint="Requests waiting for a decision"
                    icon={ClipboardList}
                    accent={(counts.requested ?? 0) > 0 ? 'amber' : 'slate'}
                    href={index({ query: query({ tab: 'requested' }) })}
                />
                <StatCard
                    label="Work orders"
                    value={counts.work_orders ?? 0}
                    hint="Approved, assigned or in progress"
                    icon={Wrench}
                    accent="blue"
                    href={index({ query: query({ tab: 'work_orders' }) })}
                />
                <StatCard
                    label="Overdue"
                    value={counts.overdue ?? 0}
                    hint="Open past the date needed"
                    icon={Clock}
                    accent={(counts.overdue ?? 0) > 0 ? 'red' : 'slate'}
                    href={index({ query: query({ tab: 'overdue' }) })}
                />
                <StatCard
                    label="To verify"
                    value={counts.to_verify ?? 0}
                    hint="Completed, checked by someone else"
                    icon={CircleCheck}
                    accent="emerald"
                    href={index({ query: query({ tab: 'to_verify' }) })}
                />
            </div>

            <Tabs
                items={TABS.map((t) => ({
                    label:
                        counts[t.value] !== undefined
                            ? `${t.label} (${counts[t.value]})`
                            : t.label,
                    href: index({ query: query({ tab: t.value }) }).url,
                    active: filters.tab === t.value,
                }))}
            />

            <Panel>
                <PanelToolbar>
                    <div className="flex w-full flex-wrap items-center gap-3">
                        <form
                            className="relative w-full sm:w-72"
                            onSubmit={(e) => {
                                e.preventDefault();
                                go({ q });
                            }}
                        >
                            <Search
                                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden
                            />
                            <Input
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                onBlur={() => q !== filters.q && go({ q })}
                                placeholder="Search reference or title"
                                aria-label="Search maintenance"
                                className="pl-9"
                            />
                        </form>
                        <SelectField
                            label="Type"
                            value={filters.kind}
                            onChange={(kind) => go({ kind })}
                            options={Object.entries(labels.kinds).map(
                                ([value, label]) => ({ value, label }),
                            )}
                            empty="Corrective and preventive"
                            className="w-52 [&_label]:sr-only"
                        />
                        <SelectField
                            label="Asset"
                            value={filters.resource}
                            onChange={(resource) => go({ resource })}
                            options={resources}
                            empty="Every asset"
                            className="w-56 [&_label]:sr-only"
                        />
                        <Check
                            label="Mine"
                            checked={filters.mine}
                            onChange={(mine) => go({ mine })}
                        />
                        <span className="text-sm text-muted-foreground sm:ml-auto">
                            {records.total ?? records.data.length}{' '}
                            {(records.total ?? records.data.length) === 1
                                ? 'record'
                                : 'records'}
                        </span>
                    </div>
                </PanelToolbar>
                {records.data.length === 0 ? (
                    <EmptyState icon={Wrench} title="No maintenance here">
                        Request maintenance from an asset or an issue, or add a
                        preventive plan on the asset's Maintenance tab.
                    </EmptyState>
                ) : (
                    <>
                        <MaintenanceTable rows={records.data} labels={labels} />
                        <Pagination page={records} />
                    </>
                )}
            </Panel>
        </>
    );
}
