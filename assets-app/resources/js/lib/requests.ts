import type { Tone } from '@miles/ui/components/status-badge';

/** Badge tone for an asset request status (ADR-0036 phase 2). */
export function requestTone(status: string): Tone {
    switch (status) {
        case 'submitted':
        case 'under_review':
            return 'info';
        case 'needs_info':
        case 'partially_allocated':
            return 'warning';
        case 'approved':
        case 'allocated':
            return 'success';
        case 'rejected':
            return 'danger';
        default:
            return 'neutral';
    }
}

/** Badge tone for a hold on the calendar or a booking line. */
export function holdTone(kind: string, status: string): Tone {
    if (kind === 'restricted') {
        return 'danger';
    }
    if (kind === 'maintenance') {
        return 'warning';
    }
    if (status === 'active') {
        return 'success';
    }

    return kind === 'busy' ? 'neutral' : 'info';
}
