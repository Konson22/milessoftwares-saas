import { router } from '@inertiajs/react';
import { CalendarPlus, Check, Copy, RefreshCw, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@miles/ui/components/ui/button';
import { useConfirm } from '@/components/dialogs';
import { appUrl } from '@/lib/url';

/** A calendar subscription link (ADR-0043), as the server presents it. */
export type CalendarFeed = {
    id: number;
    url: string;
    resourceId: number | null;
    label: string;
    lastUsedAt: string | null;
    createdAt: string | null;
};

/** Makes the link for the person's own bookings, or for one resource. */
export function CreateFeedButton({
    resourceId = null,
    label = 'Add to my calendar',
}: {
    resourceId?: number | null;
    label?: string;
}) {
    const [busy, setBusy] = useState(false);

    return (
        <Button
            type="button"
            variant="outline"
            disabled={busy}
            onClick={() =>
                router.post(
                    appUrl('/calendar-feeds'),
                    { resource_id: resourceId },
                    {
                        preserveScroll: true,
                        onStart: () => setBusy(true),
                        onFinish: () => setBusy(false),
                    },
                )
            }
        >
            <CalendarPlus className="size-4" /> {label}
        </Button>
    );
}

/** One link: copy it, make a new one, or remove it. */
export function FeedLink({ feed }: { feed: CalendarFeed }) {
    const confirm = useConfirm();
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        await navigator.clipboard.writeText(feed.url);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 2000);
    };
    const reset = async () => {
        if (
            await confirm({
                title: 'Make a new link?',
                message:
                    'The current link stops working at once. Calendars subscribed to it stop updating until you subscribe again with the new link.',
                confirmLabel: 'Make new link',
            })
        ) {
            router.post(
                appUrl(`/calendar-feeds/${feed.id}/reset`),
                {},
                { preserveScroll: true },
            );
        }
    };
    const remove = async () => {
        if (
            await confirm({
                title: 'Remove this calendar link?',
                message:
                    'Calendars subscribed to it stop updating. Remove the subscription in your calendar app too.',
                confirmLabel: 'Remove',
                destructive: true,
            })
        ) {
            router.delete(appUrl(`/calendar-feeds/${feed.id}`), {
                preserveScroll: true,
            });
        }
    };

    return (
        <div className="grid gap-1.5 border p-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-sm font-medium">{feed.label}</span>
                <span className="text-xs text-muted-foreground">
                    {feed.lastUsedAt
                        ? `Last fetched ${feed.lastUsedAt}`
                        : 'Not fetched by a calendar yet'}
                </span>
            </div>
            <div className="flex gap-1">
                <input
                    readOnly
                    value={feed.url}
                    onFocus={(e) => e.target.select()}
                    className="field-input min-w-0 flex-1 font-mono text-xs"
                    aria-label={`Calendar link for ${feed.label}`}
                />
                <Button
                    type="button"
                    size="sm"
                    onClick={copy}
                    aria-label="Copy link"
                >
                    {copied ? (
                        <Check className="size-4" />
                    ) : (
                        <Copy className="size-4" />
                    )}
                    {copied ? 'Copied' : 'Copy'}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={reset}
                    aria-label="Make a new link"
                    title="Make a new link"
                >
                    <RefreshCw className="size-4" />
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={remove}
                    aria-label="Remove link"
                    title="Remove link"
                >
                    <Trash2 className="size-4 text-red-700" />
                </Button>
            </div>
        </div>
    );
}

/** How to use the link, for Google Calendar first. */
export function FeedHelp() {
    return (
        <div className="grid gap-1 text-xs text-muted-foreground">
            <p>
                <strong className="text-foreground">Google Calendar:</strong> on
                a computer, open{' '}
                <a
                    href="https://calendar.google.com/calendar/u/0/r/settings/addbyurl"
                    target="_blank"
                    rel="noreferrer"
                    className="text-primary hover:underline"
                >
                    Other calendars › From URL
                </a>
                , paste the link and choose Add calendar. Outlook: Add calendar
                › Subscribe from web. Apple Calendar: File › New Calendar
                Subscription.
            </p>
            <p>
                Calendar apps refresh subscriptions on their own schedule
                (Google every few hours), so a change can take a while to
                appear. Keep the link private: anyone with it sees what you see.
            </p>
        </div>
    );
}
