import { Head, Link } from '@inertiajs/react';
import { ClipboardList } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel } from '@miles/ui/components/panel';
import { FilterBar, FilterField } from '@/components/filters';
import {
    BookingFlags,
    BookingStatusBadge,
    DataTable,
    Pagination,
    Select,
    TextInput,
} from '@/components/ui';
import type { BookingRow, Option, Paginated } from '@/types';
import { appUrl } from '@/lib/url';

type Props = {
    bookings: Paginated<BookingRow>;
    filters: Partial<
        Record<
            'q' | 'status' | 'hall' | 'department' | 'from' | 'to' | 'sort',
            string
        >
    >;
    halls: Option[];
    departments: Option[];
};

export default function BookingsIndex({
    bookings,
    filters,
    halls,
    departments,
}: Props) {
    return (
        <>
            <Head title="All bookings" />
            <PageHeader title="All bookings" />
            <Panel>
                <FilterBar
                    url={appUrl('/bookings')}
                    initial={{
                        q: filters.q ?? '',
                        status: filters.status ?? '',
                        hall: filters.hall ?? '',
                        department: filters.department ?? '',
                        from: filters.from ?? '',
                        to: filters.to ?? '',
                        sort: filters.sort ?? '',
                    }}
                >
                    {(v, set) => (
                        <>
                            <FilterField
                                label="Search"
                                className="min-w-48 flex-1"
                            >
                                <TextInput
                                    placeholder="Title, reference or organizer"
                                    value={v.q}
                                    onChange={(e) => set('q', e.target.value)}
                                />
                            </FilterField>
                            <FilterField label="Status">
                                <Select
                                    value={v.status}
                                    onChange={(e) =>
                                        set('status', e.target.value)
                                    }
                                >
                                    <option value="">Any</option>
                                    {[
                                        'pending',
                                        'approved',
                                        'completed',
                                        'rejected',
                                        'cancelled',
                                    ].map((s) => (
                                        <option key={s} value={s}>
                                            {s[0].toUpperCase() + s.slice(1)}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="Hall">
                                <Select
                                    value={v.hall}
                                    onChange={(e) =>
                                        set('hall', e.target.value)
                                    }
                                >
                                    <option value="">Any</option>
                                    {halls.map((h) => (
                                        <option key={h.id} value={h.id}>
                                            {h.name}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="Department">
                                <Select
                                    value={v.department}
                                    onChange={(e) =>
                                        set('department', e.target.value)
                                    }
                                >
                                    <option value="">Any</option>
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="From">
                                <TextInput
                                    type="date"
                                    value={v.from}
                                    onChange={(e) =>
                                        set('from', e.target.value)
                                    }
                                />
                            </FilterField>
                            <FilterField label="To">
                                <TextInput
                                    type="date"
                                    value={v.to}
                                    onChange={(e) => set('to', e.target.value)}
                                />
                            </FilterField>
                            <FilterField label="Sort">
                                <Select
                                    value={v.sort}
                                    onChange={(e) =>
                                        set('sort', e.target.value)
                                    }
                                >
                                    <option value="">
                                        Newest meeting first
                                    </option>
                                    <option value="oldest">
                                        Oldest meeting first
                                    </option>
                                    <option value="created">
                                        Recently requested
                                    </option>
                                </Select>
                            </FilterField>
                        </>
                    )}
                </FilterBar>
                {bookings.data.length === 0 ? (
                    <EmptyState
                        icon={ClipboardList}
                        title="No bookings match these filters"
                    />
                ) : (
                    <BookingTable rows={bookings.data} />
                )}
                <Pagination page={bookings} />
            </Panel>
        </>
    );
}

export function BookingTable({
    rows,
    extra,
}: {
    rows: (BookingRow & {
        decisionReason?: string | null;
        cancellationReason?: string | null;
    })[];
    extra?: boolean;
}) {
    return (
        <DataTable>
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Meeting</th>
                    <th>Date</th>
                    <th>Time</th>
                    <th>Hall</th>
                    <th>Organizer</th>
                    <th className="text-right">People</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((b) => (
                    <tr key={b.id} className="hover:bg-muted">
                        <td className="whitespace-nowrap">
                            <Link
                                href={appUrl(`/bookings/${b.id}`)}
                                className="font-medium text-primary hover:underline"
                            >
                                {b.reference}
                            </Link>
                        </td>
                        <td className="min-w-48">
                            <Link
                                href={appUrl(`/bookings/${b.id}`)}
                                className="hover:underline"
                            >
                                {b.title}
                            </Link>{' '}
                            <BookingFlags booking={b} />
                            {b.department && (
                                <p className="text-xs text-muted-foreground">
                                    {b.department.name}
                                </p>
                            )}
                            {extra &&
                                b.status === 'rejected' &&
                                b.decisionReason && (
                                    <p className="text-xs text-red-800">
                                        Reason: {b.decisionReason}
                                    </p>
                                )}
                            {extra &&
                                b.status === 'cancelled' &&
                                b.cancellationReason && (
                                    <p className="text-xs text-muted-foreground">
                                        Cancelled: {b.cancellationReason}
                                    </p>
                                )}
                        </td>
                        <td className="whitespace-nowrap">{b.dateLabel}</td>
                        <td className="whitespace-nowrap tabular-nums">
                            {b.start}–{b.end}
                        </td>
                        <td className="whitespace-nowrap">{b.hall.name}</td>
                        <td className="whitespace-nowrap">
                            {b.organizer?.name}
                        </td>
                        <td className="text-right tabular-nums">
                            {b.participants}
                        </td>
                        <td>
                            <BookingStatusBadge status={b.status} />
                        </td>
                    </tr>
                ))}
            </tbody>
        </DataTable>
    );
}
