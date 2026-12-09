import { Link } from '@inertiajs/react';
import { Lock, Repeat } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { cn } from '@miles/ui/lib/utils';
import type {
    Availability,
    BookingRow,
    BookingStatus,
    Paginated,
} from '@/types';

const STATUS: Record<BookingStatus, { tone: Tone; label: string }> = {
    pending: { tone: 'warning', label: 'Pending' },
    approved: { tone: 'info', label: 'Approved' },
    completed: { tone: 'success', label: 'Completed' },
    rejected: { tone: 'danger', label: 'Rejected' },
    cancelled: { tone: 'neutral', label: 'Cancelled' },
    expired: { tone: 'neutral', label: 'Expired' },
};

export function BookingStatusBadge({ status }: { status: BookingStatus }) {
    const s = STATUS[status];

    return <StatusBadge tone={s.tone}>{s.label}</StatusBadge>;
}

const AVAILABILITY: Record<Availability['state'], string> = {
    available: 'border-emerald-300 bg-emerald-50 text-emerald-800',
    reserved_later: 'border-amber-300 bg-amber-50 text-amber-800',
    occupied: 'border-blue-300 bg-blue-50 text-blue-800',
    unavailable: 'border-slate-300 bg-slate-100 text-slate-700',
};

const DOT: Record<Availability['state'], string> = {
    available: 'bg-emerald-600',
    reserved_later: 'bg-amber-500',
    occupied: 'bg-blue-600',
    unavailable: 'bg-slate-500',
};

export function AvailabilityBadge({
    availability,
}: {
    availability: Availability;
}) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 border px-1.5 py-px text-xs font-medium whitespace-nowrap',
                AVAILABILITY[availability.state],
            )}
            title={availability.detail}
        >
            <span
                className={cn('size-2 rounded-full', DOT[availability.state])}
                aria-hidden
            />
            {availability.label}
        </span>
    );
}

export function BookingFlags({
    booking,
}: {
    booking: Pick<BookingRow, 'isConfidential' | 'isRecurring'>;
}) {
    return (
        <>
            {booking.isRecurring && (
                <Repeat
                    className="inline size-3.5 text-muted-foreground"
                    aria-label="Recurring"
                />
            )}
            {booking.isConfidential && (
                <Lock
                    className="inline size-3.5 text-muted-foreground"
                    aria-label="Confidential"
                />
            )}
        </>
    );
}

/** A labelled form field with its error. */
export function Field({
    label,
    error,
    hint,
    children,
    className,
    required,
    htmlFor,
}: {
    label: string;
    error?: string;
    hint?: ReactNode;
    children: ReactNode;
    className?: string;
    required?: boolean;
    htmlFor?: string;
}) {
    return (
        <div className={cn('grid gap-1', className)}>
            <label
                htmlFor={htmlFor}
                className="text-xs font-medium text-foreground"
            >
                {label}
                {required && <span className="text-red-600"> *</span>}
            </label>
            {children}
            {hint && !error && (
                <p className="text-xs text-muted-foreground">{hint}</p>
            )}
            {error && <p className="text-xs text-red-700">{error}</p>}
        </div>
    );
}

export function TextInput({ className, ...props }: ComponentProps<'input'>) {
    return <input className={cn('field-input', className)} {...props} />;
}

export function Select({ className, ...props }: ComponentProps<'select'>) {
    return <select className={cn('field-input', className)} {...props} />;
}

export function TextArea({ className, ...props }: ComponentProps<'textarea'>) {
    return (
        <textarea
            className={cn('field-input', className)}
            rows={3}
            {...props}
        />
    );
}

export function Checkbox({
    label,
    className,
    ...props
}: ComponentProps<'input'> & { label: ReactNode }) {
    return (
        <label
            className={cn('inline-flex items-center gap-2 text-sm', className)}
        >
            <input
                type="checkbox"
                className="size-4 accent-[#0058f5]"
                {...props}
            />
            {label}
        </label>
    );
}

export function Pagination({ page }: { page: Paginated<unknown> }) {
    if (page.last_page <= 1) {
        return page.total > 0 ? (
            <p className="border-t px-3 py-2 text-xs text-muted-foreground">
                {page.total} {page.total === 1 ? 'record' : 'records'}
            </p>
        ) : null;
    }

    return (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t px-3 py-2 text-xs">
            <span className="text-muted-foreground">
                {page.from}–{page.to} of {page.total}
            </span>
            <nav className="flex flex-wrap gap-1" aria-label="Pages">
                {page.links.map((link, i) =>
                    link.url ? (
                        <Link
                            key={i}
                            href={link.url}
                            preserveScroll
                            className={cn(
                                'min-w-7 border px-2 py-1 text-center',
                                link.active
                                    ? 'border-primary bg-primary text-white'
                                    : 'bg-white hover:bg-accent',
                            )}
                            dangerouslySetInnerHTML={{ __html: link.label }}
                        />
                    ) : (
                        <span
                            key={i}
                            className="min-w-7 border px-2 py-1 text-center text-muted-foreground"
                            dangerouslySetInnerHTML={{ __html: link.label }}
                        />
                    ),
                )}
            </nav>
        </div>
    );
}

/** A table with the app's look: dense, bordered, scrolls sideways on phones. */
export function DataTable({
    children,
    className,
}: {
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className="overflow-x-auto">
            <table
                className={cn(
                    'w-full border-collapse text-sm [&_td]:border-t [&_td]:px-3 [&_td]:py-2 [&_td]:align-top [&_th]:bg-muted [&_th]:px-3 [&_th]:py-1.5 [&_th]:text-left [&_th]:text-xs [&_th]:font-semibold [&_th]:whitespace-nowrap [&_th]:text-muted-foreground',
                    className,
                )}
            >
                {children}
            </table>
        </div>
    );
}

export function ErrorList({ messages }: { messages: string[] }) {
    if (messages.length === 0) {
        return null;
    }

    return (
        <div
            role="alert"
            className="border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800"
        >
            <ul className="list-disc space-y-0.5 pl-4">
                {messages.map((m) => (
                    <li key={m}>{m}</li>
                ))}
            </ul>
        </div>
    );
}

export function Notice({
    tone = 'info',
    children,
}: {
    tone?: 'info' | 'warning' | 'success';
    children: ReactNode;
}) {
    const tones = {
        info: 'border-blue-200 bg-blue-50 text-blue-900',
        warning: 'border-amber-300 bg-amber-50 text-amber-900',
        success: 'border-emerald-300 bg-emerald-50 text-emerald-900',
    };

    return (
        <div className={cn('border px-3 py-2 text-sm', tones[tone])}>
            {children}
        </div>
    );
}

export function DefinitionList({ items }: { items: [string, ReactNode][] }) {
    return (
        <dl className="grid gap-x-4 gap-y-2 text-sm sm:grid-cols-[10rem_1fr]">
            {items.map(([term, value]) => (
                <div key={term} className="contents">
                    <dt className="text-muted-foreground">{term}</dt>
                    <dd className="min-w-0 break-words">{value ?? '—'}</dd>
                </div>
            ))}
        </dl>
    );
}
