import { Form, Head, Link } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge, type Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Field } from '@/components/field';

type Row = {
    id: string;
    type: string;
    description: string;
    severity: string;
    status: string;
    resolution: string | null;
    shiftId: string | null;
    shift: string | null;
    expected: string | null;
    actual: string | null;
    difference: string | null;
    detectedAt: string | null;
    raisedBy: string | null;
    settledBy: string | null;
    system: boolean;
};

const STATUS: Record<string, { label: string; tone: Tone }> = {
    open: { label: 'Open', tone: 'danger' },
    under_review: { label: 'Under review', tone: 'warning' },
    resolved: { label: 'Resolved', tone: 'success' },
    approved_variance: { label: 'Difference accepted', tone: 'info' },
    closed: { label: 'Closed', tone: 'neutral' },
};

const TYPES: Record<string, string> = {
    fuel_variance: 'Metered vs sold',
    meter_gap: 'Meter gap',
    meter_missing_closing: 'Missing closing reading',
    tank_variance: 'Tank dip',
    cash_variance: 'Cash count',
    cash_dispute: 'Disputed handover',
    bank_shortfall: 'Bank shortfall',
    delivery_shortage: 'Delivery shortage',
    delivery_override: 'Delivery quantity overridden',
    delivery_unmeasured: 'Delivery not measured',
    reversal_pattern: 'Sale cancellations',
    offline_refused: 'Phone sale refused',
    offline_pending: 'Phone items unsent',
    device_clock: 'Phone clock',
    water: 'Water in tank',
};

const label = (type: string) => TYPES[type] ?? type.replaceAll('_', ' ');

export default function Exceptions({
    exceptions,
    filters,
    types,
    shifts,
    canReview,
    canResolve,
}: {
    exceptions: Row[];
    filters: { status: string; type: string | null };
    types: string[];
    shifts: { id: string; number: string }[];
    canReview: boolean;
    canResolve: boolean;
}) {
    const query = (status: string, type: string | null) =>
        `/petrol/exceptions?status=${status}${type ? `&type=${type}` : ''}`;

    return (
        <>
            <Head title="Exceptions" />
            <PageHeader
                title="Exceptions"
                description="Differences between what was recorded and what the meters, tanks, counts or the bank show. An exception describes a difference to explain, not a finding about a person. It stays on record after it is settled."
            />
            <div className="mb-4 flex flex-wrap items-center gap-2 text-sm">
                {[
                    ['unresolved', 'Needs someone'],
                    ['resolved', 'Settled'],
                    ['all', 'All'],
                ].map(([value, text]) => (
                    <Link
                        key={value}
                        href={query(value, filters.type)}
                        className={`border px-2 py-1 ${filters.status === value ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white'}`}
                    >
                        {text}
                    </Link>
                ))}
                <span className="mx-1 text-muted-foreground">·</span>
                <Link
                    href={query(filters.status, null)}
                    className={`border px-2 py-1 ${filters.type === null ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white'}`}
                >
                    Every type
                </Link>
                {types.map((type) => (
                    <Link
                        key={type}
                        href={query(filters.status, type)}
                        className={`border px-2 py-1 ${filters.type === type ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white'}`}
                    >
                        {label(type)}
                    </Link>
                ))}
            </div>
            <Panel className="mb-4">
                <PanelHeader title="Register" />
                <PanelBody className="grid gap-3 text-sm">
                    {exceptions.map((row) => (
                        <div key={row.id} className="border-b pb-3">
                            <div className="flex flex-wrap items-center gap-2">
                                <StatusBadge
                                    tone={
                                        row.severity === 'critical'
                                            ? 'danger'
                                            : 'warning'
                                    }
                                >
                                    {row.severity === 'critical'
                                        ? 'Critical'
                                        : 'Warning'}
                                </StatusBadge>
                                <span className="font-medium">
                                    {label(row.type)}
                                </span>
                                <StatusBadge
                                    tone={STATUS[row.status]?.tone ?? 'neutral'}
                                >
                                    {STATUS[row.status]?.label ?? row.status}
                                </StatusBadge>
                                {row.shift ? (
                                    <Link
                                        href={`/petrol/shifts/${row.shiftId}`}
                                        className="text-blue-700 underline"
                                    >
                                        Shift {row.shift}
                                    </Link>
                                ) : (
                                    <span className="text-muted-foreground">
                                        Station level
                                    </span>
                                )}
                                {row.detectedAt && (
                                    <span className="text-muted-foreground">
                                        {new Date(
                                            row.detectedAt,
                                        ).toLocaleString()}
                                    </span>
                                )}
                            </div>
                            <p className="mt-1">{row.description}</p>
                            {(row.expected || row.actual) && (
                                <dl className="mt-1 flex flex-wrap gap-x-6 gap-y-1">
                                    <Figure
                                        term="Expected"
                                        value={row.expected}
                                    />
                                    <Figure term="Found" value={row.actual} />
                                    <Figure
                                        term="Difference"
                                        value={row.difference}
                                        strong
                                    />
                                </dl>
                            )}
                            <p className="mt-1 text-muted-foreground">
                                {row.system
                                    ? 'Raised by the system'
                                    : `Recorded by ${row.raisedBy ?? 'someone'}`}
                                {row.settledBy &&
                                    ` · settled by ${row.settledBy}`}
                            </p>
                            {row.resolution && (
                                <p className="mt-1 border-l-2 border-slate-300 pl-2">
                                    {row.resolution}
                                </p>
                            )}
                            <Actions
                                row={row}
                                canReview={canReview}
                                canResolve={canResolve}
                            />
                        </div>
                    ))}
                    {exceptions.length === 0 && (
                        <p className="text-muted-foreground">
                            Nothing here for this filter.
                        </p>
                    )}
                </PanelBody>
            </Panel>
            {canReview && shifts.length > 0 && (
                <Panel>
                    <PanelHeader title="Record an exception by hand" />
                    <PanelBody>
                        <Form
                            action="/petrol/exceptions"
                            method="post"
                            className="grid gap-3 md:grid-cols-2"
                        >
                            <Field id="shift_id" label="Shift">
                                <select
                                    id="shift_id"
                                    name="shift_id"
                                    className="w-full rounded-md border px-3 py-2 text-sm"
                                    required
                                >
                                    {shifts.map((shift) => (
                                        <option key={shift.id} value={shift.id}>
                                            {shift.number}
                                        </option>
                                    ))}
                                </select>
                            </Field>
                            <Field id="type" label="Type">
                                <Input id="type" name="type" required />
                            </Field>
                            <Field id="description" label="What happened">
                                <Input
                                    id="description"
                                    name="description"
                                    required
                                />
                            </Field>
                            <Field id="severity" label="Severity">
                                <select
                                    id="severity"
                                    name="severity"
                                    className="w-full rounded-md border px-3 py-2 text-sm"
                                    defaultValue="warning"
                                >
                                    <option value="warning">Warning</option>
                                    <option value="critical">Critical</option>
                                </select>
                            </Field>
                            <Button type="submit">Record</Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
        </>
    );
}

function Figure({
    term,
    value,
    strong = false,
}: {
    term: string;
    value: string | null;
    strong?: boolean;
}) {
    if (value === null) {
        return null;
    }

    return (
        <div className="flex gap-1">
            <dt className="text-muted-foreground">{term}</dt>
            <dd className={strong ? 'font-semibold' : ''}>{value}</dd>
        </div>
    );
}

function Actions({
    row,
    canReview,
    canResolve,
}: {
    row: Row;
    canReview: boolean;
    canResolve: boolean;
}) {
    const unresolved = row.status === 'open' || row.status === 'under_review';

    return (
        <div className="mt-2 flex flex-wrap gap-2">
            {canReview && row.status === 'open' && (
                <Form
                    action={`/petrol/exceptions/${row.id}/review`}
                    method="post"
                >
                    <Button type="submit" variant="outline">
                        Take for review
                    </Button>
                </Form>
            )}
            {canResolve && unresolved && (
                <Form
                    action={`/petrol/exceptions/${row.id}/resolve`}
                    method="post"
                    className="flex gap-2"
                >
                    <Input
                        name="resolution"
                        placeholder="What was found and done"
                        required
                    />
                    <Button type="submit">Resolve</Button>
                </Form>
            )}
            {canResolve && unresolved && row.difference !== null && (
                <Form
                    action={`/petrol/exceptions/${row.id}/variance`}
                    method="post"
                    className="flex gap-2"
                >
                    <Input
                        name="resolution"
                        placeholder="Why this difference is accepted"
                        required
                    />
                    <Button type="submit" variant="outline">
                        Accept difference
                    </Button>
                </Form>
            )}
            {canResolve && row.status === 'resolved' && (
                <Form
                    action={`/petrol/exceptions/${row.id}/close`}
                    method="post"
                >
                    <Button type="submit" variant="outline">
                        Close
                    </Button>
                </Form>
            )}
            {canResolve &&
                ['resolved', 'closed', 'approved_variance'].includes(
                    row.status,
                ) && (
                    <Form
                        action={`/petrol/exceptions/${row.id}/reopen`}
                        method="post"
                        className="flex gap-2"
                    >
                        <Input
                            name="reason"
                            placeholder="Why it is open again"
                            required
                        />
                        <Button type="submit" variant="outline">
                            Reopen
                        </Button>
                    </Form>
                )}
        </div>
    );
}
