import { Head, Link } from '@inertiajs/react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { BookingStatusBadge, DataTable } from '@/components/ui';
import type { BookingRow, BookingStatus } from '@/types';
import { appUrl } from '@/lib/url';

type Props = {
    department: {
        id: number;
        name: string;
        code: string;
        description: string | null;
        isActive: boolean;
    };
    users: {
        id: string;
        name: string;
        email: string | null;
        jobTitle: string | null;
    }[];
    byHall: { hall: string; meetings: number; hours: number }[];
    byStatus: Partial<Record<BookingStatus, number>>;
    recent: BookingRow[];
    generatedAt: string;
};

export default function DepartmentShow({
    department,
    users,
    byHall,
    byStatus,
    recent,
    generatedAt,
}: Props) {
    const statuses: BookingStatus[] = [
        'approved',
        'completed',
        'pending',
        'rejected',
        'cancelled',
    ];
    return (
        <>
            <Head title={department.name} />
            <PageHeader
                title={department.name}
                badges={
                    <span className="text-sm text-muted-foreground">
                        {department.code}
                        {!department.isActive && ' · Inactive'}
                    </span>
                }
            />
            <div className="grid gap-3 xl:grid-cols-3">
                <div className="grid content-start gap-3 xl:col-span-2">
                    <Panel>
                        <PanelHeader
                            title="Hall usage"
                            description={`Approved and completed bookings · as of ${generatedAt}`}
                        />
                        <PanelBody>
                            {byHall.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No meetings yet.
                                </p>
                            ) : (
                                <div className="h-56">
                                    <ResponsiveContainer
                                        width="100%"
                                        height="100%"
                                    >
                                        <BarChart
                                            data={byHall}
                                            margin={{
                                                top: 4,
                                                right: 8,
                                                left: -16,
                                                bottom: 0,
                                            }}
                                        >
                                            <CartesianGrid
                                                stroke="#e5e9f0"
                                                vertical={false}
                                            />
                                            <XAxis
                                                dataKey="hall"
                                                tick={{ fontSize: 11 }}
                                            />
                                            <YAxis tick={{ fontSize: 11 }} />
                                            <Tooltip />
                                            <Bar
                                                dataKey="hours"
                                                name="Hours"
                                                fill="#0058f5"
                                            />
                                        </BarChart>
                                    </ResponsiveContainer>
                                </div>
                            )}
                        </PanelBody>
                    </Panel>
                    <Panel>
                        <PanelHeader title="Recent bookings" />
                        <DataTable>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Meeting</th>
                                    <th>Hall</th>
                                    <th>Organizer</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {recent.map((b) => (
                                    <tr key={b.id}>
                                        <td className="whitespace-nowrap">
                                            {b.dateLabel} {b.start}
                                        </td>
                                        <td>
                                            {b.visibility === 'full' ? (
                                                <Link
                                                    href={appUrl(
                                                        `/bookings/${b.id}`,
                                                    )}
                                                    className="hover:underline"
                                                >
                                                    {b.title}
                                                </Link>
                                            ) : (
                                                b.title
                                            )}
                                        </td>
                                        <td>{b.hall.name}</td>
                                        <td>{b.organizer?.name}</td>
                                        <td>
                                            <BookingStatusBadge
                                                status={b.status}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </DataTable>
                    </Panel>
                </div>
                <div className="grid content-start gap-3">
                    <Panel>
                        <PanelHeader title="Bookings by status" />
                        <ul className="divide-y text-sm">
                            {statuses.map((s) => (
                                <li
                                    key={s}
                                    className="flex items-center justify-between px-3 py-1.5"
                                >
                                    <BookingStatusBadge status={s} />
                                    <span className="tabular-nums">
                                        {byStatus[s] ?? 0}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Panel>
                    <Panel>
                        <PanelHeader title={`People (${users.length})`} />
                        <ul className="divide-y text-sm">
                            {users.map((u) => (
                                <li key={u.id} className="px-3 py-1.5">
                                    <p className="font-medium">{u.name}</p>
                                    <p className="text-xs text-muted-foreground">
                                        {[u.jobTitle, u.email]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </Panel>
                </div>
            </div>
        </>
    );
}
