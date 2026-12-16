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
            | 'q'
            | 'status'
            | 'resource'
            | 'type'
            | 'department'
            | 'from'
            | 'to'
            | 'sort',
            string
        >
    >;
    resources: Option[];
    types: Option[];
    departments: Option[];
};

export default function BookingsIndex({
    bookings,
    filters,
    resources,
    types,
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
                        resource: filters.resource ?? '',
                        type: filters.type ?? '',
                        department: filters.department ?? '',
                        from: filters.from ?? '',
                        to: filters.to ?? '',
                        sort: filters.sort ?? '',
                    }}
                    moreKeys={['type', 'department', 'sort']}
                    more={(v, set) => (
                        <>
                            <FilterField label="Type">
                                <Select
                                    value={v.type}
                                    onChange={(e) =>
                                        set('type', e.target.value)
                                    }
                                >
                                    <option value="">Any</option>
                                    {types.map((t) => (
                                        <option key={t.id} value={t.id}>
                                            {t.name}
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
                                        'expired',
                                        'cancelled',
                                    ].map((s) => (
                                        <option key={s} value={s}>
                                            {s[0].toUpperCase() + s.slice(1)}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="Resource">
                                <Select
                                    value={v.resource}
                                    onChange={(e) =>
                                        set('resource', e.target.value)
                                    }
                                >
                                    <option value="">Any</option>
                                    {resources.map((r) => (
                                        <option key={r.id} value={r.id}>
                                            {r.name}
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
                    <th>Booking</th>
                    <th>When</th>
                    <th>Resources</th>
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
                                className="font-medium whitespace-nowrap text-primary tabular-nums hover:underline"
                            >
                                {b.reference}
                            </Link>
                        </td>
                        <td className="min-w-48">
                            <Link
                                href={appUrl(`/bookings/${b.id}`)}
                                className="font-medium hover:underline"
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
                        <td className="whitespace-nowrap tabular-nums">
                            {b.dateLabel}
                            <p className="text-xs text-muted-foreground">
                                {b.start}–
                                {b.multiDay
                                    ? `${b.endDateLabel} ${b.end}`
                                    : b.end}
                            </p>
                        </td>
                        <td className="min-w-40">{b.resourceLabel}</td>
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
