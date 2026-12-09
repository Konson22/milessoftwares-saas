import { Head, Link, router } from '@inertiajs/react';
import { CalendarPlus, ListChecks } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { Pagination, TextInput } from '@/components/ui';
import { BookingTable } from '@/pages/bookings/index';
import type { BookingRow, Paginated } from '@/types';
import { appUrl } from '@/lib/url';

type Row = BookingRow & {
    decisionReason: string | null;
    cancellationReason: string | null;
};

type Props = {
    tab: string;
    counts: Record<string, number>;
    q: string | null;
    bookings: Paginated<Row>;
};

const TABS = [
    ['upcoming', 'Upcoming'],
    ['pending', 'Pending'],
    ['approved', 'Approved'],
    ['rejected', 'Rejected'],
    ['cancelled', 'Cancelled'],
    ['completed', 'Completed'],
    ['expired', 'Expired'],
    ['history', 'History'],
] as const;

export default function MyBookings({ tab, counts, q, bookings }: Props) {
    const [search, setSearch] = useState(q ?? '');

    return (
        <>
            <Head title="My bookings" />
            <PageHeader
                title="My bookings"
                actions={
                    <Link
                        href={appUrl('/bookings/create')}
                        className="inline-flex h-8 items-center gap-1.5 bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                    >
                        <CalendarPlus className="size-4" /> New booking
                    </Link>
                }
            />
            <Panel>
                <div className="flex flex-wrap border-b" role="tablist">
                    {TABS.map(([key, label]) => (
                        <Link
                            key={key}
                            href={appUrl(`/my-bookings?tab=${key}`)}
                            role="tab"
                            aria-selected={tab === key}
                            preserveScroll
                            className={`border-b-2 px-3 py-2 text-sm ${tab === key ? 'border-primary font-medium text-primary' : 'border-transparent text-muted-foreground hover:text-foreground'}`}
                        >
                            {label}{' '}
                            <span className="ml-1 text-xs tabular-nums">
                                {counts[key] ?? 0}
                            </span>
                        </Link>
                    ))}
                </div>
                <PanelToolbar>
                    <form
                        className="flex w-full max-w-md gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            router.get(
                                appUrl('/my-bookings'),
                                { tab, q: search || undefined },
                                { preserveState: true },
                            );
                        }}
                    >
                        <TextInput
                            placeholder="Search title or reference"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </form>
                </PanelToolbar>
                {bookings.data.length === 0 ? (
                    <EmptyState
                        icon={ListChecks}
                        title="Nothing here"
                        action={
                            <Link
                                href={appUrl('/bookings/create')}
                                className="text-sm text-primary hover:underline"
                            >
                                Make a booking
                            </Link>
                        }
                    >
                        You have no {tab === 'history' ? 'past' : tab} bookings.
                    </EmptyState>
                ) : (
                    <BookingTable rows={bookings.data} extra />
                )}
                <Pagination page={bookings} />
            </Panel>
        </>
    );
}
