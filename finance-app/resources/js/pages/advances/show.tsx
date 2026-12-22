import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
import { Field, Select } from '@/components/field';
import { LinesEditor } from '@/components/lines-editor';
import type {
    AccountOption,
    DimensionOptions,
} from '@/components/lines-editor';
import { AttachmentsPanel } from '@/components/attachments';
import type { Attachment } from '@/components/attachments';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { useCan } from '@/lib/access';
import { useAmountStep } from '@/lib/format';
import { approve, reject } from '@/routes/advance-settlements';
import { index, writeOff } from '@/routes/advances';
import { store as storeSettlement } from '@/routes/advances/settlements';
import { show as journalRoute } from '@/routes/journals';

type Settlement = {
    id: string;
    kind: 'expenses' | 'write_off';
    status: 'pending' | 'approved' | 'rejected';
    settledOn: string;
    expensesMinor: number;
    refundMinor: number;
    refundAccount: string | null;
    totalMinor: number;
    lines: { description: string | null; amountMinor: number }[];
    note: string | null;
    submittedBy: string;
    submittedById: string;
    decidedBy: string | null;
    decisionNote: string | null;
    journalId: string | null;
};

type Props = {
    advance: {
        id: string;
        number: string;
        staff: string;
        purpose: string;
        request: string;
        paidOn: string;
        dueOn: string;
        status: 'open' | 'settled';
        amountMinor: number;
        settledMinor: number;
        outstandingMinor: number;
    };
    settlements: Settlement[];
    accounts: AccountOption[];
    banks: AccountOption[];
    dimensions: DimensionOptions;
    today: string;
    userId: string;
    attachments: Attachment[];
    canAttach: boolean;
};

const STATUS: Record<Settlement['status'], [Tone, string]> = {
    pending: ['warning', 'Waiting for approval'],
    approved: ['success', 'Approved'],
    rejected: ['neutral', 'Rejected'],
};

/**
 * One advance: what it was for, what has been settled, and the accountings
 * and write-offs submitted against it.
 */
export default function AdvanceShow({
    advance,
    settlements,
    accounts,
    banks,
    dimensions,
    today,
    userId,
    attachments,
    canAttach,
}: Props) {
    const can = useCan();
    const prepare = can('finance.payments.prepare');
    const decide = can('finance.payments.approve');
    const open = advance.status === 'open';

    return (
        <>
            <Head title={advance.number} />
            <PageHeader
                title={`${advance.number}: ${advance.staff}`}
                description={`${advance.purpose}. Paid ${advance.paidOn} (${advance.request}), to account for by ${advance.dueOn}.`}
                badges={
                    open ? (
                        <StatusBadge tone="info">Open</StatusBadge>
                    ) : (
                        <StatusBadge tone="success">Settled</StatusBadge>
                    )
                }
                actions={
                    <Button variant="outline" asChild>
                        <Link href={index()}>All advances</Link>
                    </Button>
                }
            />

            <Panel className="mb-3">
                <PanelBody>
                    <dl className="grid gap-3 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-muted-foreground">Paid</dt>
                            <dd className="font-medium">
                                <Amount minor={advance.amountMinor} />
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Settled</dt>
                            <dd className="font-medium">
                                <Amount minor={advance.settledMinor} />
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                Outstanding
                            </dt>
                            <dd className="font-medium">
                                <Amount minor={advance.outstandingMinor} />
                            </dd>
                        </div>
                    </dl>
                </PanelBody>
            </Panel>

            {settlements.length > 0 && (
                <Panel className="mb-3">
                    <PanelHeader title="Settlements" />
                    <PanelBody className="grid gap-3">
                        {settlements.map((settlement) => (
                            <SettlementCard
                                key={settlement.id}
                                settlement={settlement}
                                decide={decide}
                                mine={settlement.submittedById === userId}
                            />
                        ))}
                    </PanelBody>
                </Panel>
            )}

            <div className="mt-3">
                <AttachmentsPanel
                    subjects="advances"
                    id={advance.id}
                    attachments={attachments}
                    canAttach={canAttach}
                />
            </div>

            {open && prepare && (
                <SettleForms
                    advanceId={advance.id}
                    accounts={accounts}
                    banks={banks}
                    dimensions={dimensions}
                    today={today}
                />
            )}
        </>
    );
}

function SettlementCard({
    settlement,
    decide,
    mine,
}: {
    settlement: Settlement;
    decide: boolean;
    mine: boolean;
}) {
    const [tone, label] = STATUS[settlement.status];

    return (
        <div className="rounded-md border p-3 text-sm">
            <div className="mb-2 flex flex-wrap items-center gap-2">
                <span className="font-medium">
                    {settlement.kind === 'write_off'
                        ? 'Write-off'
                        : 'Accounting'}{' '}
                    of <Amount minor={settlement.totalMinor} />, dated{' '}
                    {settlement.settledOn}
                </span>
                <StatusBadge tone={tone}>{label}</StatusBadge>
                {settlement.journalId && (
                    <Link
                        href={journalRoute(settlement.journalId)}
                        className="underline-offset-2 hover:underline"
                    >
                        Journal
                    </Link>
                )}
            </div>
            {settlement.lines.length > 0 && (
                <ul className="mb-2 grid gap-1">
                    {settlement.lines.map((line, i) => (
                        <li key={i} className="flex justify-between gap-3">
                            <span>{line.description}</span>
                            <Amount minor={line.amountMinor} />
                        </li>
                    ))}
                </ul>
            )}
            {settlement.refundMinor > 0 && (
                <p>
                    Cash returned to {settlement.refundAccount}:{' '}
                    <Amount minor={settlement.refundMinor} />
                </p>
            )}
            {settlement.note && (
                <p className="text-muted-foreground">{settlement.note}</p>
            )}
            <p className="text-muted-foreground">
                Submitted by {settlement.submittedBy}
                {settlement.decidedBy && `, decided by ${settlement.decidedBy}`}
                {settlement.decisionNote && `: ${settlement.decisionNote}`}
            </p>
            {settlement.status === 'pending' && decide && !mine && (
                <div className="mt-2 flex flex-wrap items-end gap-3">
                    <Form
                        {...approve.form(settlement.id)}
                        className="flex flex-wrap items-end gap-2"
                    >
                        {({ processing, errors }) => (
                            <>
                                {errors.budget_override && (
                                    <Field
                                        id={`override-${settlement.id}`}
                                        label="Reason to go over budget"
                                        error={errors.budget_override}
                                    >
                                        <Input
                                            id={`override-${settlement.id}`}
                                            name="budget_override"
                                            maxLength={500}
                                        />
                                    </Field>
                                )}
                                <Button disabled={processing}>Approve</Button>
                                {errors.settlement && (
                                    <p className="text-sm text-destructive">
                                        {errors.settlement}
                                    </p>
                                )}
                            </>
                        )}
                    </Form>
                    <Form
                        {...reject.form(settlement.id)}
                        className="flex flex-wrap items-end gap-2"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Field
                                    id={`reject-${settlement.id}`}
                                    label="Reason to reject"
                                    error={errors.note}
                                >
                                    <Input
                                        id={`reject-${settlement.id}`}
                                        name="note"
                                        required
                                        maxLength={500}
                                    />
                                </Field>
                                <Button variant="outline" disabled={processing}>
                                    Reject
                                </Button>
                            </>
                        )}
                    </Form>
                </div>
            )}
        </div>
    );
}

function SettleForms({
    advanceId,
    accounts,
    banks,
    dimensions,
    today,
}: {
    advanceId: string;
    accounts: AccountOption[];
    banks: AccountOption[];
    dimensions: DimensionOptions;
    today: string;
}) {
    const [mode, setMode] = useState<'account' | 'write_off'>('account');
    const step = useAmountStep(null);

    return (
        <Panel>
            <PanelHeader title="Settle" />
            <PanelBody>
                <div className="mb-3 flex gap-1">
                    <Button
                        type="button"
                        size="sm"
                        variant={mode === 'account' ? 'default' : 'outline'}
                        onClick={() => setMode('account')}
                    >
                        Account for it
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant={mode === 'write_off' ? 'default' : 'outline'}
                        onClick={() => setMode('write_off')}
                    >
                        Write off
                    </Button>
                </div>
                {mode === 'account' ? (
                    <Form
                        {...storeSettlement.form(advanceId)}
                        resetOnSuccess
                        className="grid gap-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    List what was spent, with receipts, and any
                                    cash handed back. Spending beyond the
                                    advance is reimbursed by an expense request.
                                </p>
                                <LinesEditor
                                    accounts={accounts}
                                    mode="amount"
                                    errors={errors}
                                    minRows={0}
                                    dimensions={dimensions}
                                />
                                {errors.lines && (
                                    <p className="text-sm text-destructive">
                                        {errors.lines}
                                    </p>
                                )}
                                <div className="grid gap-3 sm:grid-cols-4">
                                    <Field
                                        id="refund"
                                        label="Cash returned"
                                        error={errors.refund}
                                    >
                                        <Input
                                            id="refund"
                                            name="refund"
                                            type="number"
                                            min="0"
                                            step={step}
                                        />
                                    </Field>
                                    <Field
                                        id="refund_account_id"
                                        label="Returned into"
                                        error={errors.refund_account_id}
                                    >
                                        <Select
                                            id="refund_account_id"
                                            name="refund_account_id"
                                            defaultValue=""
                                        >
                                            <option value="">Choose…</option>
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
                                    <Field
                                        id="settled_on"
                                        label="Date"
                                        error={
                                            errors.settled_on ?? errors.advance
                                        }
                                    >
                                        <Input
                                            id="settled_on"
                                            name="settled_on"
                                            type="date"
                                            required
                                            defaultValue={today}
                                        />
                                    </Field>
                                    <Field
                                        id="note"
                                        label="Note"
                                        error={errors.note}
                                    >
                                        <Input
                                            id="note"
                                            name="note"
                                            maxLength={500}
                                        />
                                    </Field>
                                </div>
                                <div>
                                    <Button disabled={processing}>
                                        Submit for approval
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                ) : (
                    <Form
                        {...writeOff.form(advanceId)}
                        resetOnSuccess
                        className="grid gap-3 sm:grid-cols-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Field
                                    id="wo-amount"
                                    label="Amount"
                                    error={errors.amount}
                                >
                                    <Input
                                        id="wo-amount"
                                        name="amount"
                                        type="number"
                                        min="0"
                                        step={step}
                                        required
                                    />
                                </Field>
                                <Field
                                    id="wo-date"
                                    label="Date"
                                    error={errors.settled_on ?? errors.advance}
                                >
                                    <Input
                                        id="wo-date"
                                        name="settled_on"
                                        type="date"
                                        required
                                        defaultValue={today}
                                    />
                                </Field>
                                <Field
                                    id="wo-note"
                                    label="Why it cannot be recovered"
                                    error={errors.note}
                                    className="sm:col-span-2"
                                >
                                    <Input
                                        id="wo-note"
                                        name="note"
                                        required
                                        maxLength={500}
                                    />
                                </Field>
                                <div>
                                    <Button disabled={processing}>
                                        Submit for approval
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </PanelBody>
        </Panel>
    );
}
