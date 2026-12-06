import { Head, Link, router, useForm } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Check } from '@/components/fields';
import { formatDateTime } from '@/lib/procurement';
import {
    index,
    open,
    readAll,
    settings as saveSettings,
} from '@/routes/notifications';

type Row = {
    id: string;
    category: string;
    title: string;
    body: string | null;
    read: boolean;
    emailed: boolean;
    at: string | null;
};

type Props = {
    unreadOnly: boolean;
    unread: number;
    notifications: Row[];
    email: { category: string; label: string; on: boolean }[];
};

/**
 * The member's notifications (ADR-0041): approvals waiting, decisions on
 * what they submitted, sealed bids to open, evaluations to do and supplier
 * documents expiring. Opening one goes to its record.
 */
export default function Notifications({
    unreadOnly,
    unread,
    notifications,
    email,
}: Props) {
    const form = useForm({
        email: Object.fromEntries(email.map((e) => [e.category, e.on])),
    });

    return (
        <>
            <Head title="Notifications" />
            <PageHeader
                title="Notifications"
                description="What waits for you, and what happened to what you submitted."
                actions={
                    unread > 0 ? (
                        <Button
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    readAll().url,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Mark all read
                        </Button>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                <div className="flex gap-4 text-sm">
                    <Link
                        href={index().url}
                        className={
                            unreadOnly
                                ? 'text-muted-foreground hover:underline'
                                : 'font-medium'
                        }
                    >
                        All
                    </Link>
                    <Link
                        href={index({ query: { unread: 1 } }).url}
                        className={
                            unreadOnly
                                ? 'font-medium'
                                : 'text-muted-foreground hover:underline'
                        }
                    >
                        Unread ({unread})
                    </Link>
                </div>
                <Panel>
                    {notifications.length === 0 ? (
                        <EmptyState icon={Bell} title="Nothing here">
                            You are told here when something waits for your
                            approval or evaluation, and when supplier documents
                            expire.
                        </EmptyState>
                    ) : (
                        <ul className="divide-y">
                            {notifications.map((n) => (
                                <li key={n.id}>
                                    <a
                                        href={open(n.id).url}
                                        className="flex items-start gap-3 px-4 py-3 hover:bg-muted"
                                    >
                                        <span
                                            className={
                                                n.read
                                                    ? 'mt-1.5 size-2 shrink-0 rounded-full bg-transparent'
                                                    : 'mt-1.5 size-2 shrink-0 rounded-full bg-blue-600'
                                            }
                                            aria-label={
                                                n.read ? undefined : 'Unread'
                                            }
                                        />
                                        <span className="grid gap-0.5 text-sm">
                                            <span
                                                className={
                                                    n.read ? '' : 'font-medium'
                                                }
                                            >
                                                {n.title}
                                            </span>
                                            {n.body && (
                                                <span className="text-muted-foreground">
                                                    {n.body}
                                                </span>
                                            )}
                                            <span className="text-xs text-muted-foreground">
                                                {formatDateTime(n.at)}
                                                {n.emailed && ' · emailed'}
                                            </span>
                                        </span>
                                    </a>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
                <Panel>
                    <PanelHeader
                        title="Email me about"
                        description="Everything also shows here; these choices are only for email."
                    />
                    <PanelBody>
                        <form
                            className="grid gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.put(saveSettings().url, {
                                    preserveScroll: true,
                                });
                            }}
                        >
                            {email.map((e) => (
                                <Check
                                    key={e.category}
                                    label={e.label}
                                    checked={form.data.email[e.category]}
                                    onChange={(v) =>
                                        form.setData('email', {
                                            ...form.data.email,
                                            [e.category]: v,
                                        })
                                    }
                                />
                            ))}
                            <div>
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    Save
                                </Button>
                            </div>
                        </form>
                    </PanelBody>
                </Panel>
            </div>
        </>
    );
}
