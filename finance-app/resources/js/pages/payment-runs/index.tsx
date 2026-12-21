import { Form, Head } from '@inertiajs/react';
import { CalendarClock } from 'lucide-react';
import { Amount } from '@/components/amount';
import { Field, Select } from '@/components/field';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cancel, raise, store } from '@/routes/payment-runs';

type Run = {
    id: string;
    number: string;
    name: string;
    runOn: string;
    dueBy: string;
    account: string;
    status: 'scheduled' | 'raised' | 'cancelled';
    createdBy: string;
    raisedAt: string | null;
    result: {
        requests: { number: string; supplier: string; amountMinor: number }[];
        skipped: { supplier: string; reason: string }[];
    } | null;
    canCancel: boolean;
};

type Props = {
    runs: Run[];
    banks: { id: string; label: string }[];
    canSchedule: boolean;
    today: string;
};

const STATUS: Record<Run['status'], { label: string; tone: Tone }> = {
    scheduled: { label: 'Scheduled', tone: 'warning' },
    raised: { label: 'Raised', tone: 'success' },
    cancelled: { label: 'Cancelled', tone: 'neutral' },
};

/**
 * Days on which the bills that are due are raised as payment requests, one
 * per supplier. The requests are reviewed and approved as any other.
 */
export default function PaymentRuns({
    runs,
    banks,
    canSchedule,
    today,
}: Props) {
    return (
        <>
            <Head title="Payment runs" />
            <PageHeader
                title="Payment runs"
                description="Schedule a day on which the bills due by a date are raised as payment requests, one per supplier. Nothing is paid until the requests are approved."
            />
            {canSchedule && (
                <Panel className="mb-3">
                    <PanelHeader title="Schedule a run" />
                    <PanelBody>
                        <Form
                            {...store.form()}
                            resetOnSuccess
                            className="flex flex-wrap items-end gap-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <Field
                                        id="name"
                                        label="Name"
                                        error={errors.name}
                                    >
                                        <Input
                                            id="name"
                                            name="name"
                                            maxLength={160}
                                            required
                                        />
                                    </Field>
                                    <Field
                                        id="run_on"
                                        label="Run on"
                                        error={errors.run_on}
                                    >
                                        <Input
                                            id="run_on"
                                            name="run_on"
                                            type="date"
                                            min={today}
                                            defaultValue={today}
                                            required
                                        />
                                    </Field>
                                    <Field
                                        id="due_by"
                                        label="Bills due by"
                                        error={errors.due_by}
                                    >
                                        <Input
                                            id="due_by"
                                            name="due_by"
                                            type="date"
                                            defaultValue={today}
                                            required
                                        />
                                    </Field>
                                    <Field
                                        id="account_id"
                                        label="Pay from"
                                        error={errors.account_id}
                                    >
                                        <Select
                                            id="account_id"
                                            name="account_id"
                                            required
                                        >
                                            {banks.map((bank) => (
                                                <option
                                                    key={bank.id}
                                                    value={bank.id}
                                                >
                                                    {bank.label}
                                                </option>
                                            ))}
                                        </Select>
                                    </Field>
                                    <Button type="submit" disabled={processing}>
                                        Schedule
                                    </Button>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                {runs.length === 0 ? (
                    <EmptyState icon={CalendarClock} title="No payment runs">
                        Scheduled runs and what they raised appear here.
                    </EmptyState>
                ) : (
                    <div className="divide-y">
                        {runs.map((run) => (
                            <div key={run.id} className="grid gap-2 p-3">
                                <div className="flex flex-wrap items-baseline justify-between gap-2">
                                    <div>
                                        <span className="font-mono text-xs">
                                            {run.number}
                                        </span>{' '}
                                        <span className="font-medium">
                                            {run.name}
                                        </span>{' '}
                                        <StatusBadge
                                            tone={STATUS[run.status].tone}
                                        >
                                            {STATUS[run.status].label}
                                        </StatusBadge>
                                        <div className="text-xs text-muted-foreground">
                                            Runs {run.runOn} · bills due by{' '}
                                            {run.dueBy} · from {run.account} ·
                                            scheduled by {run.createdBy}
                                        </div>
                                    </div>
                                    {run.status === 'scheduled' && (
                                        <div className="flex gap-1">
                                            {canSchedule && (
                                                <Form {...raise.form(run.id)}>
                                                    {({ processing }) => (
                                                        <Button
                                                            type="submit"
                                                            size="sm"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            Raise now
                                                        </Button>
                                                    )}
                                                </Form>
                                            )}
                                            {run.canCancel && (
                                                <Form {...cancel.form(run.id)}>
                                                    {({ processing }) => (
                                                        <Button
                                                            type="submit"
                                                            size="sm"
                                                            variant="outline"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            Cancel
                                                        </Button>
                                                    )}
                                                </Form>
                                            )}
                                        </div>
                                    )}
                                </div>
                                {run.result && (
                                    <ul className="grid gap-1 text-sm">
                                        {run.result.requests.map((request) => (
                                            <li key={request.number}>
                                                <span className="font-mono text-xs">
                                                    {request.number}
                                                </span>{' '}
                                                {request.supplier}{' '}
                                                <Amount
                                                    minor={request.amountMinor}
                                                />
                                            </li>
                                        ))}
                                        {run.result.skipped.map((skipped) => (
                                            <li
                                                key={skipped.supplier}
                                                className="text-muted-foreground"
                                            >
                                                Left out: {skipped.supplier} (
                                                {skipped.reason})
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        ))}
                    </div>
                )}
            </Panel>
        </>
    );
}
