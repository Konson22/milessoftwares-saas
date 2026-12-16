import { Head, Link, router } from '@inertiajs/react';
import { CalendarClock, Handshake, Search, Undo2, Users } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { ActionButton } from '@/components/actions';
import { Pagination } from '@/components/entries-table';
import { Badge, SelectField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { PartyRow, RentalLabels, RentalRow } from '@/components/rentals';
import { PartyForm, RentalTable } from '@/components/rentals';
import { Tabs, Toggle } from '@/components/work';
import type { Paginated } from '@/lib/logbook';
import { create, index } from '@/routes/rentals';
import * as parties from '@/routes/rentals/parties';

type Props = {
    filters: { tab: string; direction: string; q: string };
    counts: Record<string, number>;
    agreements: Paginated<RentalRow> | null;
    parties: PartyRow[] | null;
    labels: RentalLabels;
    canManage: boolean;
};

const TABS = [
    { value: 'reservations', label: 'Reservations' },
    { value: 'on_hire', label: 'On hire' },
    { value: 'due', label: 'Due and overdue' },
    { value: 'awaiting', label: 'Awaiting verification' },
    { value: 'drafts', label: 'Drafts' },
    { value: 'closed', label: 'Closed' },
    { value: 'any', label: 'All' },
    { value: 'parties', label: 'Customers & providers' },
];

/** Rentals and hire (ADR-0035): operational tracking, no amounts. */
export default function RentalsIndex({
    filters,
    counts,
    agreements,
    parties: partyRows,
    labels,
    canManage,
}: Props) {
    const [q, setQ] = useState(filters.q);
    const query = (patch: Partial<Props['filters']>) => {
        const next = { ...filters, ...patch };

        return {
            tab: next.tab,
            direction: next.direction || undefined,
            q: next.q || undefined,
        };
    };
    const go = (patch: Partial<Props['filters']>) =>
        router.get(index().url, query(patch), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });

    return (
        <>
            <Head title="Rentals & hire" />
            <PageHeader
                title="Rentals & hire"
                description="Assets we hire out and hire in: bookings, handovers, returns and their history. Money is kept in Finance, not here."
                actions={
                    canManage && (
                        <div className="flex flex-wrap gap-2">
                            <Toggle
                                label="Add customer or provider"
                                variant="outline"
                            >
                                {(done) => (
                                    <PartyForm
                                        kinds={labels.kinds}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                            <Button asChild>
                                <Link href={create()}>New agreement</Link>
                            </Button>
                        </div>
                    )
                }
            />

            <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="Reservations"
                    value={counts.reservations ?? 0}
                    hint="Booked, not yet handed over"
                    icon={CalendarClock}
                    accent="blue"
                    href={index({ query: query({ tab: 'reservations' }) })}
                />
                <StatCard
                    label="On hire"
                    value={counts.on_hire ?? 0}
                    hint="Handed over, not returned"
                    icon={Handshake}
                    accent="emerald"
                    href={index({ query: query({ tab: 'on_hire' }) })}
                />
                <StatCard
                    label="Due and overdue"
                    value={counts.due ?? 0}
                    hint="Return due within 7 days or past"
                    icon={Undo2}
                    accent={(counts.due ?? 0) > 0 ? 'amber' : 'slate'}
                    href={index({ query: query({ tab: 'due' }) })}
                />
                <StatCard
                    label="Customers & providers"
                    value={counts.parties ?? 0}
                    hint="Active"
                    icon={Users}
                    accent="slate"
                    href={index({ query: query({ tab: 'parties' }) })}
                />
            </div>

            <Tabs
                items={TABS.map((t) => ({
                    label:
                        counts[t.value] !== undefined && t.value !== 'parties'
                            ? `${t.label} (${counts[t.value]})`
                            : t.label,
                    href: index({ query: query({ tab: t.value }) }).url,
                    active: filters.tab === t.value,
                }))}
            />

            {partyRows ? (
                <Panel>
                    {partyRows.length === 0 ? (
                        <EmptyState
                            icon={Users}
                            title="No customers or providers"
                        >
                            Add the people and companies you hire assets to or
                            from.
                        </EmptyState>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <tbody>
                                    {partyRows.map((p) => (
                                        <tr
                                            key={p.id}
                                            className="border-b align-top last:border-0"
                                        >
                                            <td className="px-4 py-2">
                                                <div className="font-medium">
                                                    {p.name}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {[
                                                        p.contactPerson,
                                                        p.phone,
                                                        p.email,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </div>
                                            </td>
                                            <td className="px-4 py-2">
                                                {labels.kinds[p.kind]}
                                            </td>
                                            <td className="px-4 py-2">
                                                {p.openAgreements ?? 0} in
                                                progress
                                            </td>
                                            <td className="px-4 py-2">
                                                {!p.active && (
                                                    <Badge tone="neutral">
                                                        Archived
                                                    </Badge>
                                                )}
                                            </td>
                                            <td className="px-4 py-2">
                                                {canManage && (
                                                    <div className="flex justify-end gap-2">
                                                        <Toggle
                                                            label="Change"
                                                            variant="outline"
                                                        >
                                                            {(done) => (
                                                                <PartyForm
                                                                    party={p}
                                                                    kinds={
                                                                        labels.kinds
                                                                    }
                                                                    onDone={
                                                                        done
                                                                    }
                                                                />
                                                            )}
                                                        </Toggle>
                                                        <ActionButton
                                                            url={
                                                                parties.active(
                                                                    p.id,
                                                                ).url
                                                            }
                                                            data={{
                                                                active: p.active
                                                                    ? 0
                                                                    : 1,
                                                            }}
                                                            label={
                                                                p.active
                                                                    ? 'Archive'
                                                                    : 'Restore'
                                                            }
                                                            variant="outline"
                                                        />
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Panel>
            ) : (
                agreements && (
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
                                        onBlur={() =>
                                            q !== filters.q && go({ q })
                                        }
                                        placeholder="Search reference or party"
                                        aria-label="Search rentals"
                                        className="pl-9"
                                    />
                                </form>
                                <SelectField
                                    label="Direction"
                                    value={filters.direction}
                                    onChange={(direction) => go({ direction })}
                                    options={Object.entries(
                                        labels.directions,
                                    ).map(([value, label]) => ({
                                        value,
                                        label,
                                    }))}
                                    empty="Hired out and in"
                                    className="w-52 [&_label]:sr-only"
                                />
                            </div>
                        </PanelToolbar>
                        {agreements.data.length === 0 ? (
                            <EmptyState icon={Handshake} title="Nothing here">
                                Agreements show here as they are drafted,
                                reserved and handed over.
                            </EmptyState>
                        ) : (
                            <RentalTable
                                rows={agreements.data}
                                labels={labels}
                            />
                        )}
                        <Pagination page={agreements} />
                    </Panel>
                )
            )}
        </>
    );
}
