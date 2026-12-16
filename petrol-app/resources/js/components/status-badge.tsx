import type { ReactNode } from 'react';
import { cn } from '@miles/ui/lib/utils';

export type Tone = 'neutral' | 'info' | 'success' | 'warning' | 'danger';

const TONES: Record<Tone, string> = {
    neutral:
        'border-[var(--status-neutral-border)] bg-[var(--status-neutral-bg)] text-[var(--status-neutral)]',
    info: 'border-[var(--status-info-border)] bg-[var(--status-info-bg)] text-[var(--status-info)]',
    success:
        'border-[var(--status-success-border)] bg-[var(--status-success-bg)] text-[var(--status-success)]',
    warning:
        'border-[var(--status-warning-border)] bg-[var(--status-warning-bg)] text-[var(--status-warning)]',
    danger: 'border-[var(--status-danger-border)] bg-[var(--status-danger-bg)] text-[var(--status-danger)]',
};

/**
 * One status colour per meaning across every petrol page. Words not listed
 * read as neutral; a page can still pass its own tone.
 */
const STATUS_TONES: Record<string, Tone> = {
    active: 'success',
    open: 'info',
    approved: 'success',
    completed: 'success',
    complete: 'success',
    confirmed: 'success',
    paid: 'success',
    posted: 'success',
    settled: 'success',
    balanced: 'success',
    accepted: 'success',
    issued: 'info',
    sent: 'info',
    in_progress: 'info',
    in_transit: 'info',
    submitted: 'info',
    closing_submitted: 'warning',
    under_review: 'warning',
    pending: 'warning',
    waiting: 'warning',
    partial: 'warning',
    partially_paid: 'warning',
    low: 'warning',
    short: 'danger',
    overdue: 'danger',
    failed: 'danger',
    rejected: 'danger',
    refused: 'danger',
    voided: 'neutral',
    void: 'neutral',
    cancelled: 'neutral',
    canceled: 'neutral',
    draft: 'neutral',
    closed: 'neutral',
    inactive: 'neutral',
    expired: 'neutral',
};

export function statusTone(status: string | null | undefined): Tone {
    return (
        STATUS_TONES[(status ?? '').toLowerCase().replace(/[\s-]+/g, '_')] ??
        'neutral'
    );
}

/** "under_review" → "Under review". */
export function statusLabel(status: string): string {
    const text = status.replace(/_/g, ' ');

    return text.charAt(0).toUpperCase() + text.slice(1);
}

/**
 * A small square label: a status, a type or a flag. Give `status` to take
 * the tone and the words from the status itself.
 */
export function StatusBadge({
    tone,
    status,
    className,
    children,
}: {
    tone?: Tone;
    status?: string;
    className?: string;
    children?: ReactNode;
}) {
    return (
        <span
            data-slot="status-badge"
            className={cn(
                'inline-flex h-5 items-center gap-1 border px-1.5 text-xs leading-none font-medium whitespace-nowrap',
                TONES[tone ?? statusTone(status)],
                className,
            )}
        >
            {children ?? (status ? statusLabel(status) : null)}
        </span>
    );
}
