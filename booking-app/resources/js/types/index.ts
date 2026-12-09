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
        managesResources: boolean;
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
    resource_id: number;
    resource: string;
    date: string;
    start: string;
    end_date: string;
    end: string;
    label: string;
};

export type BookingStatus =
    'pending' | 'approved' | 'rejected' | 'cancelled' | 'completed' | 'expired';

export type BookingRow = {
    id: number;
    reference: string | null;
    visibility: 'full' | 'summary' | 'occupancy';
    title: string;
    purpose: string | null;
    status: BookingStatus;
    resources: BookingResource[];
    resourceLabel: string;
    organizer: { id: string; name: string } | null;
    department: { id: number; name: string; code: string } | null;
    date: string;
    dateLabel: string;
    endDate: string;
    endDateLabel: string;
    multiDay: boolean;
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

export type ResourceKind = 'space' | 'asset' | 'provider';

export type LineApproval = 'not_required' | 'pending' | 'approved' | 'rejected';

/** One line of a booking: a resource and how many units of it. */
export type BookingResource = {
    id: number;
    name: string;
    code: string;
    kind: ResourceKind;
    type: string;
    quantity: number;
    pooled: boolean;
    approval: LineApproval | null;
};

export type ResourceSummary = {
    id: number;
    name: string;
    code: string;
    typeId: number;
    type: string;
    kind: ResourceKind;
    location: string | null;
    pooled: boolean;
    quantity: number;
    seats: number | null;
    hoursMode: 'within_hours' | 'pickup_return' | 'always';
    status: 'active' | 'maintenance' | 'inactive';
    statusLabel: string;
    approvalPolicy: string;
    approvalLabel: string;
};

export type ResourceTypeSummary = {
    id: number;
    name: string;
    code: string;
    kind: ResourceKind;
    kindLabel: string;
    description: string | null;
    capacityMode: 'exclusive' | 'pooled';
    hoursMode: 'within_hours' | 'pickup_return' | 'always';
    approvalPolicy: string | null;
    rules: Partial<Record<RuleKey, number>>;
    fields: { key: string; label: string; type: 'text' | 'number' }[];
    isActive: boolean;
};

export type RuleKey =
    | 'min_duration_minutes'
    | 'max_duration_minutes'
    | 'min_notice_minutes'
    | 'max_advance_days'
    | 'buffer_minutes';

export type Availability = {
    state: 'available' | 'occupied' | 'reserved_later' | 'unavailable';
    label: string;
    detail: string;
    until: string | null;
    /** Pooled resources: units free now. */
    free: number | null;
};

export type ValueOption = { value: string; label: string };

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
