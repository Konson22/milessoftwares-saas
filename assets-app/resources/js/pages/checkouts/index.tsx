import { Head, Link } from '@inertiajs/react';
import { Clock, PackageCheck, PackageOpen, Timer } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import type { CheckoutRow } from '@/components/checkouts';
import { CheckoutStatus } from '@/components/checkouts';
import { Pagination } from '@/components/entries-table';
import { PageHeader } from '@/components/page-header';
import { Tabs, Toggle } from '@/components/work';
import type { Paginated } from '@/lib/logbook';
import { index } from '@/routes/checkouts';
import { show } from '@/routes/requests';

type Props = {
    tab: string;
    counts: { pending: number; out: number; overdue: number };
    checkouts: Paginated<CheckoutRow>;
};

const TABS = [
    { value: 'out', label: 'Out now' },
    { value: 'pending', label: 'Waiting for the receiver' },
    { value: 'overdue', label: 'Overdue' },
    { value: 'history', label: 'History' },
];

/** Check-outs (ADR-0036 phase 3): what is out, with whom, until when. */
export default function CheckoutsIndex({ tab, counts, checkouts }: Props) {
    return (
        <>
            <Head title="Check-outs" />
            <PageHeader
                title="Check-outs"
                description="Booked assets released to people, waiting for confirmation, overdue or returned."
            />
            <div className="mb-5 grid gap-4 sm:grid-cols-3">
                <StatCard
                    label="Out now"
                    value={counts.out}
                    hint="Confirmed by the receiver"
                    icon={PackageOpen}
                    accent="blue"
                    href={index({ query: { tab: 'out' } })}
                />
                <StatCard
                    label="Waiting"
                    value={counts.pending}
                    hint="Released, not yet confirmed"
                    icon={Timer}
                    accent={counts.pending > 0 ? 'amber' : 'slate'}
                    href={index({ query: { tab: 'pending' } })}
                />
                <StatCard
                    label="Overdue"
                    value={counts.overdue}
                    hint="Past the return time"
                    icon={Clock}
                    accent={counts.overdue > 0 ? 'red' : 'slate'}
                    href={index({ query: { tab: 'overdue' } })}
                />
            </div>
            <Tabs
                items={TABS.map((t) => ({
                    label: t.label,
                    href: index({ query: { tab: t.value } }).url,
                    active: tab === t.value,
                }))}
            />
            <Panel>
                {checkouts.data.length === 0 ? (
                    <EmptyState icon={PackageCheck} title="Nothing here">
                        Assets are checked out from a booking on its request
                        page.
                    </EmptyState>
                ) : (
                    <PanelBody className="grid gap-3">
                        {checkouts.data.map((c) => (
                            <div key={c.id} className="grid gap-1">
                                <div className="text-sm font-medium">
                                    {c.requestId ? (
                                        <Link
                                            href={show(c.requestId).url}
                                            className="text-primary hover:underline"
                                        >
                                            {c.asset}
                                        </Link>
                                    ) : (
                                        c.asset
                                    )}
                                </div>
                                <CheckoutStatus
                                    checkout={c}
                                    toggle={(label, body) => (
                                        <Toggle label={label} variant="outline">
                                            {body}
                                        </Toggle>
                                    )}
                                />
                            </div>
                        ))}
                    </PanelBody>
                )}
                <Pagination page={checkouts} />
            </Panel>
        </>
    );
}
