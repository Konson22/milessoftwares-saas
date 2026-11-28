import { Head, Link, router } from '@inertiajs/react';
import { CalendarClock, Plus, Search } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Pagination } from '@/components/entries-table';
import { Badge, SelectField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Tabs } from '@/components/work';
import type { Option, Paginated } from '@/lib/logbook';
import { requestTone } from '@/lib/requests';
import { calendar } from '@/routes/resources';
import { create, index, show } from '@/routes/requests';

export type RequestRow = {
    id: string;
    reference: string;
    purpose: string;
    project: string | null;
    status: string;
    statusLabel: string;
    priority: string;
    startsAt: string;
    endsAt: string;
    requester: string;
    department: string | null;
    assets: string[];
};

type Props = {
    requests: Paginated<RequestRow>;
    tab: string;
    filters: { status: string | null; q: string | null };
    statuses: Option[];
    counts: { review: number | null; allocate: number | null };
    can: { create: boolean; approve: boolean; allocate: boolean; all: boolean };
};

/** Asset requests (ADR-0036 phase 2): mine, to review, to allocate, all. */
export default function RequestsIndex({
    requests,
    tab,
    filters,
    statuses,
    counts,
    can,
}: Props) {
    const [q, setQ] = useState(filters.q ?? '');
    const go = (patch: Record<string, string | undefined>) =>
        router.get(
            index().url,
            {
                tab,
                status: filters.status || undefined,
                q: filters.q || undefined,
                ...patch,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    const tabs = [
        { value: 'mine', label: 'My requests', show: can.create },
        {
            value: 'review',
            label: `To review${counts.review ? ` (${counts.review})` : ''}`,
            show: can.approve,
        },
        {
            value: 'allocate',
            label: `To allocate${counts.allocate ? ` (${counts.allocate})` : ''}`,
            show: can.allocate,
        },
        { value: 'all', label: 'All', show: true },
    ].filter((t) => t.show);

    return (
        <>
            <Head title="Asset requests" />
            <PageHeader
                title="Asset requests"
                description="Ask for assets for a period and purpose; approvers decide, allocators reserve them."
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" asChild>
                            <Link href={calendar().url}>
                                <CalendarClock className="size-4" />
                                Availability
                            </Link>
                        </Button>
                        {can.allocate && (
                            <Button variant="outline" asChild>
                                <Link
                                    href={create({ query: { direct: 1 } }).url}
                                >
                                    Book directly
                                </Link>
                            </Button>
                        )}
                        {can.create && (
                            <Button asChild>
                                <Link href={create().url}>
                                    <Plus className="size-4" />
                                    New request
                                </Link>
                            </Button>
                        )}
                    </div>
                }
            />
            <Tabs
                items={tabs.map((t) => ({
                    label: t.label,
                    href: index({ query: { tab: t.value } }).url,
                    active: tab === t.value,
                }))}
            />
            <Panel>
                <PanelToolbar>
                    <form
                        className="relative w-full max-w-xs"
                        onSubmit={(e) => {
                            e.preventDefault();
                            go({ q: q || undefined });
                        }}
                    >
                        <Search className="absolute top-2.5 left-2.5 size-4 text-muted-foreground" />
                        <Input
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            placeholder="Reference, purpose or project"
                            className="pl-8"
                        />
                    </form>
                    <SelectField
                        label="Status"
                        value={filters.status ?? ''}
                        onChange={(v) => go({ status: v || undefined })}
                        options={statuses}
                        empty="Any status"
                        className="w-48"
                    />
                </PanelToolbar>
                {requests.data.length === 0 ? (
                    <EmptyState icon={CalendarClock} title="No requests here">
                        {can.create
                            ? 'Start one with New request.'
                            : 'Requests you can see will be listed here.'}
                    </EmptyState>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="border-b text-left text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-2">Reference</th>
                                    <th className="px-4 py-2">Purpose</th>
                                    <th className="px-4 py-2">Assets</th>
                                    <th className="px-4 py-2">Period</th>
                                    <th className="px-4 py-2">Requested by</th>
                                    <th className="px-4 py-2">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {requests.data.map((r) => (
                                    <tr
                                        key={r.id}
                                        className="border-b last:border-0 hover:bg-muted"
                                    >
                                        <td className="px-4 py-2 font-medium">
                                            <Link
                                                href={show(r.id).url}
                                                className="text-primary hover:underline"
                                            >
                                                {r.reference}
                                            </Link>
                                        </td>
                                        <td className="px-4 py-2">
                                            {r.purpose}
                                            {r.project && (
                                                <div className="text-xs text-muted-foreground">
                                                    {r.project}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-2">
                                            {r.assets.join(', ')}
                                        </td>
                                        <td className="px-4 py-2 whitespace-nowrap">
                                            {r.startsAt}
                                            <div className="text-xs text-muted-foreground">
                                                to {r.endsAt}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2">
                                            {r.requester}
                                            {r.department && (
                                                <div className="text-xs text-muted-foreground">
                                                    {r.department}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-2">
                                            <Badge tone={requestTone(r.status)}>
                                                {r.statusLabel}
                                            </Badge>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination page={requests} />
            </Panel>
        </>
    );
}
