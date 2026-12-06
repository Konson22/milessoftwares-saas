/**
 * Props every page receives (app/Http/Middleware/HandleInertiaRequests.php).
 */
export type SharedProps = {
    app: { name: string; title: string; developer: string; base: string };
    /** The workspace Booking is opened in (its home is outside Booking). */
    workspace: { slug: string; name: string; url: string } | null;
    organization: {
        name: string;
        logo: string | null;
        timezone: string;
        timeFormat: string;
    };
    user: {
        id: string;
        name: string;
        email: string | null;
        role: string | null;
    } | null;
    /** For showing and hiding UI only: the server authorizes every action. */
    access: {
        permissions: string[];
        managesHalls: boolean;
        seesAllBookings: boolean;
        approves: boolean;
    } | null;
    counts: { unread: number; pending: number } | null;
    flash: { success: string | null; conflict: Conflict | null };
    errors: Record<string, string>;
};

export type Conflict = {
    messages: string[];
    alternatives: Alternative[];
    occurrences: { date: string; problems: Problem[] }[];
};

export type Problem = { code: string; message: string };

export type Alternative = {
    hall_id: number;
    hall: string;
    date: string;
    start: string;
    end: string;
    label: string;
};

export type BookingStatus =
    'pending' | 'approved' | 'rejected' | 'cancelled' | 'completed';

export type BookingRow = {
    id: number;
    reference: string | null;
    visibility: 'full' | 'summary' | 'occupancy';
    title: string;
    purpose: string | null;
    status: BookingStatus;
    hall: { id: number; name: string; code: string };
    organizer: { id: string; name: string } | null;
    department: { id: number; name: string; code: string } | null;
    date: string;
    dateLabel: string;
    start: string;
    end: string;
    startsAt: string;
    endsAt: string;
    participants: number | null;
    isConfidential: boolean;
    isRecurring: boolean;
    approvalMethod: string | null;
    createdAt: string | null;
};

export type HallSummary = {
    id: number;
    name: string;
    code: string;
    location: string | null;
    capacity: number;
    status: 'active' | 'maintenance' | 'inactive';
    statusLabel: string;
    approvalPolicy: string;
    approvalLabel: string;
};

export type Availability = {
    state: 'available' | 'occupied' | 'reserved_later' | 'unavailable';
    label: string;
    detail: string;
    until: string | null;
};

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: { url: string | null; label: string; active: boolean }[];
};

export type Option = { id: number | string; name: string };
