import { Head, Link, router } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Pagination } from '@/components/ui';
import type { Paginated } from '@/types';
import { appUrl } from '@/lib/url';

type Item = {
    id: string;
    event: string;
    title: string;
    message: string;
    bookingId: number | null;
    read: boolean;
    at: string;
    ago: string;
};

export default function Notifications({
    filter,
    notifications,
}: {
    filter: string;
    notifications: Paginated<Item>;
}) {
    return (
        <>
            <Head title="Notifications" />
            <PageHeader
                title="Notifications"
                actions={
                    <Button
                        variant="outline"
                        onClick={() =>
                            router.post(
                                appUrl('/notifications/read-all'),
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        Mark all as read
                    </Button>
                }
            />
            <Panel>
                <div className="flex border-b" role="tablist">
                    {[
                        ['all', 'All'],
                        ['unread', 'Unread'],
                    ].map(([key, label]) => (
                        <Link
                            key={key}
                            href={appUrl(`/notifications?filter=${key}`)}
                            role="tab"
                            aria-selected={filter === key}
                            className={`border-b-2 px-3 py-2 text-sm ${filter === key ? 'border-primary font-medium text-primary' : 'border-transparent text-muted-foreground'}`}
                        >
                            {label}
                        </Link>
                    ))}
                </div>
                {notifications.data.length === 0 ? (
                    <EmptyState icon={Bell} title="No notifications" />
                ) : (
                    <ul className="divide-y">
                        {notifications.data.map((n) => (
                            <li
                                key={n.id}
                                className={`flex items-start gap-3 px-3 py-2.5 ${n.read ? '' : 'bg-[#f2f7ff]'}`}
                            >
                                <span
                                    className={`mt-1.5 size-2 shrink-0 rounded-full ${n.read ? 'bg-transparent' : 'bg-primary'}`}
                                    aria-hidden
                                />
                                <div className="min-w-0 flex-1">
                                    <p
                                        className={
                                            n.read
                                                ? 'text-sm'
                                                : 'text-sm font-semibold'
                                        }
                                    >
                                        {n.title}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {n.message}
                                    </p>
                                    <p
                                        className="text-xs text-muted-foreground"
                                        title={n.at}
                                    >
                                        {n.ago}
                                    </p>
                                </div>
                                <div className="flex shrink-0 gap-2">
                                    {n.bookingId && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                router.post(
                                                    appUrl(
                                                        `/notifications/${n.id}/read`,
                                                    ),
                                                    { open: true },
                                                )
                                            }
                                        >
                                            Open
                                        </Button>
                                    )}
                                    {!n.read && (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() =>
                                                router.post(
                                                    appUrl(
                                                        `/notifications/${n.id}/read`,
                                                    ),
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Mark read
                                        </Button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                <Pagination page={notifications} />
            </Panel>
        </>
    );
}
