import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { StatusBadge, type Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type BillingRow = {
    id: string;
    type: 'quotation' | 'invoice';
    number: string;
    status: string;
    customerName: string | null;
    currency: string;
    issueDate: string;
    dueDate: string | null;
    totalMinor: number;
    paidMinor: number;
    balanceMinor: number;
    overdue: boolean;
    editable: boolean;
};

export type ReceiptRow = {
    id: string;
    number: string | null;
    customerId: string;
    customerName: string | null;
    invoice: { id: string; number: string } | null;
    amountMinor: number;
    currency: string;
    method: string | null;
    reference: string | null;
    receivedBy: string | null;
    at: string;
};

export const STATUSES = {
    quotation: ['draft', 'sent', 'accepted', 'declined'],
    invoice: ['draft', 'issued', 'partly_paid', 'paid', 'void'],
} as const;

const TONES: Record<string, Tone> = {
    draft: 'neutral',
    sent: 'info',
    accepted: 'success',
    declined: 'danger',
    issued: 'info',
    partly_paid: 'warning',
    paid: 'success',
    void: 'danger',
};

export function DocumentStatus({
    status,
    overdue = false,
}: {
    status: string;
    overdue?: boolean;
}) {
    if (overdue) {
        return <StatusBadge tone="danger">overdue</StatusBadge>;
    }

    return (
        <StatusBadge tone={TONES[status] ?? 'neutral'}>
            {status.replace('_', ' ')}
        </StatusBadge>
    );
}

export function shortDate(value: string): string {
    const [y, m, d] = value.slice(0, 10).split('-').map(Number);

    return new Date(Date.UTC(y, m - 1, d)).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    });
}

export function methodLabel(method: string | null): string {
    return method ? method.replace(/_/g, ' ') : '—';
}

export function Pager({ page }: { page: Paginated<unknown> }) {
    if (page.last_page <= 1) {
        return null;
    }

    return (
        <div className="mt-3 flex items-center justify-between text-sm text-muted-foreground">
            <span>
                {page.from}–{page.to} of {page.total}
            </span>
            <div className="flex gap-1">
                <Button
                    variant="outline"
                    size="icon"
                    disabled={!page.prev_page_url}
                    aria-label="Previous page"
                    onClick={() =>
                        page.prev_page_url &&
                        router.get(
                            page.prev_page_url,
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    <ChevronLeft className="size-4" />
                </Button>
                <Button
                    variant="outline"
                    size="icon"
                    disabled={!page.next_page_url}
                    aria-label="Next page"
                    onClick={() =>
                        page.next_page_url &&
                        router.get(
                            page.next_page_url,
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    <ChevronRight className="size-4" />
                </Button>
            </div>
        </div>
    );
}
