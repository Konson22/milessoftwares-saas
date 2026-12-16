import { Form, Head, Link } from '@inertiajs/react';
import {
    Banknote,
    Check,
    CornerUpLeft,
    Eye,
    Plus,
    Undo2,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
import { AttachmentList } from '@/components/attachments';
import type { Attachment } from '@/components/attachments';
import { Field } from '@/components/field';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import {
    ApprovalProgress,
    type ApprovalProgressData,
} from '@/components/approval-progress';
import { useCan } from '@/lib/access';
import { type Delegation, Delegations } from '@/components/delegations';
import { show as journalRoute } from '@/routes/journals';
import {
    approve,
    create,
    disburse,
    reject,
    returnMethod as returnRequest,
    review,
    withdraw,
} from '@/routes/payment-requests';

type Payment = {
    id: string;
    number: string;
    kind: string;
    status: string;
    description: string;
    payee: string | null;
    from: string;
    to: string | null;
    costCentre: string | null;
    amountMinor: number;
    currency: string | null;
    booksMinor: number;
    payOn: string;
    preparedBy: string;
    preparedAt: string;
    reviewedBy: string | null;
    approvedBy: string | null;
    approvals: ApprovalProgressData;
    disbursedBy: string | null;
    closedBy: string | null;
    closeNote: string | null;
    journal: { id: string; number: string } | null;
    own: boolean;
    canReview: boolean;
    canApprove: boolean;
    canDisburse: boolean;
    canReject: boolean;
    canWithdraw: boolean;
    canReturn: boolean;
    canCorrect: boolean;
    corrects: string | null;
    attachments: Attachment[];
    canAttach: boolean;
    overBudget: { account: string; overMinor: number }[];
    approvingFor: string | null;
    approvedFor: string | null;
};

type Props = {
    open: Payment[];
    closed: Payment[];
    today: string;
    delegations: Delegation[];
    canDelegate: boolean;
};

const KINDS: Record<string, string> = {
    supplier: 'Supplier payment',
    expense: 'Expense',
    advance: 'Employee advance',
    transfer: 'Transfer',
    tax: 'Tax settlement',
    journal: 'Manual journal',
    reversal: 'Journal reversal',
};

/**
 * Why paying was refused, whichever step of the books refused it: what the
 * date and reference fields do not show themselves.
 */
function refusal(errors: Record<string, string>): string | undefined {
    return Object.entries(errors).find(
        ([field]) => !['paid_on', 'entry_date', 'reference'].includes(field),
    )?.[1];
}

const STATUS: Record<string, { label: string; tone: Tone }> = {
    pending_review: { label: 'In review', tone: 'warning' },
    pending_approval: { label: 'Waiting for approval', tone: 'warning' },
    approved: { label: 'Ready to disburse', tone: 'info' },
    disbursed: { label: 'Disbursed', tone: 'success' },
    rejected: { label: 'Rejected', tone: 'danger' },
    withdrawn: { label: 'Withdrawn', tone: 'neutral' },
    returned: { label: 'Returned to correct', tone: 'warning' },
};

/**
 * Money on its way out: prepared, reviewed, approved, then disbursed, when it
 * reaches the books.
 */
export default function PaymentRequests({
    open,
    closed,
    today,
    delegations,
    canDelegate,
}: Props) {
    const can = useCan();

    return (
        <>
            <Head title="Payment requests" />
            <PageHeader
                title="Payment requests"
                description="Nothing reaches the books until a request is disbursed."
                actions={
                    can('finance.payments.prepare') && (
                        <Button asChild>
                            <Link href={create()}>
                                <Plus className="size-4" aria-hidden />
                                New request
                            </Link>
                        </Button>
                    )
                }
            />

            <Panel className="mb-3">
                <PanelHeader title="Open" />
                {open.length === 0 ? (
                    <EmptyState icon={Banknote} title="Nothing waiting">
                        Requests appear here when they are prepared.
                    </EmptyState>
                ) : (
                    <div className="divide-y">
                        {open.map((payment) => (
                            <OpenRequest
                                key={payment.id}
                                payment={payment}
                                today={today}
                            />
                        ))}
                    </div>
                )}
            </Panel>

            <Panel>
                <PanelHeader title="Recently closed" />
                {closed.length === 0 ? (
                    <PanelBody className="text-sm text-muted-foreground">
                        None yet.
                    </PanelBody>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Request</TableHead>
                                <TableHead>Who</TableHead>
                                <TableHead>Outcome</TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {closed.map((payment) => (
                                <TableRow key={payment.id}>
                                    <TableCell>
                                        <span className="font-mono text-xs">
                                            {payment.number}
                                        </span>{' '}
                                        {payment.journal && (
                                            <Link
                                                href={journalRoute(
                                                    payment.journal.id,
                                                )}
                                                className="font-mono text-xs hover:underline"
                                            >
                                                → {payment.journal.number}
                                            </Link>
                                        )}
                                        <div className="text-xs text-muted-foreground">
                                            {KINDS[payment.kind]} ·{' '}
                                            {payment.description}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-xs">
                                        <Trail payment={payment} />
                                        <Documents payment={payment} />
                                        {payment.overBudget.length > 0 && (
                                            <OverBudget payment={payment} />
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={STATUS[payment.status]?.tone}
                                        >
                                            {STATUS[payment.status]?.label ??
                                                payment.status}
                                        </StatusBadge>
                                        {payment.closeNote && (
                                            <div className="text-xs text-muted-foreground">
                                                {payment.closeNote}
                                            </div>
                                        )}
                                        {payment.canCorrect && (
                                            <Link
                                                href={create({
                                                    query: {
                                                        corrects: payment.id,
                                                    },
                                                })}
                                                className="text-xs font-medium underline"
                                            >
                                                Correct and resubmit
                                            </Link>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount
                                            minor={payment.amountMinor}
                                            currency={payment.currency}
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </Panel>

            <Delegations
                scope="payment"
                delegations={delegations}
                canDelegate={canDelegate}
                today={today}
            />
        </>
    );
}

function Trail({ payment }: { payment: Payment }) {
    return (
        <span className="text-muted-foreground">
            {[
                `Prepared by ${payment.preparedBy}`,
                payment.reviewedBy && `reviewed by ${payment.reviewedBy}`,
                payment.approvedBy &&
                    `approved by ${payment.approvedBy}${payment.approvedFor ? ` for ${payment.approvedFor}` : ''}`,
                payment.disbursedBy && `disbursed by ${payment.disbursedBy}`,
                payment.closedBy && `closed by ${payment.closedBy}`,
            ]
                .filter(Boolean)
                .join(', ')}
        </span>
    );
}

/**
 * A request that would take spending over budget: what it exceeds, and for
 * an approver, approval with the reason the override is allowed.
 */
function OverBudget({ payment }: { payment: Payment }) {
    return (
        <div className="mt-1.5 grid gap-2 border-l-2 border-amber-600 pl-3 text-xs">
            <p className="font-medium text-amber-800">
                Over budget:{' '}
                {payment.overBudget.map((row, i) => (
                    <span key={row.account}>
                        {i > 0 && '; '}
                        {row.account} by <Amount minor={row.overMinor} />
                    </span>
                ))}
            </p>
            {payment.canApprove && (
                <Form
                    {...approve.form(payment.id)}
                    className="flex flex-wrap items-end gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <Field
                                id={`override-${payment.id}`}
                                label="Why spending over budget is allowed"
                                error={errors.budget_override ?? errors.request}
                                className="min-w-64 flex-1"
                            >
                                <Input
                                    id={`override-${payment.id}`}
                                    name="budget_override"
                                    maxLength={500}
                                    required
                                />
                            </Field>
                            <Button
                                size="sm"
                                type="submit"
                                disabled={processing}
                            >
                                <Check className="size-4" aria-hidden />
                                Approve over budget
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </div>
    );
}

/** A request's supporting documents; nothing when it has none to show or add. */
function Documents({ payment }: { payment: Payment }) {
    if (payment.attachments.length === 0 && !payment.canAttach) {
        return null;
    }

    return (
        <div className="mt-1.5">
            <AttachmentList
                subjects="payment-requests"
                id={payment.id}
                attachments={payment.attachments}
                canAttach={payment.canAttach}
            />
        </div>
    );
}

function StepButton({
    action,
    label,
    icon: Icon,
    comment,
}: {
    action: ReturnType<typeof approve.form>;
    label: string;
    icon: typeof Check;
    /** The request number: shows an optional comment box for approvals. */
    comment?: string;
}) {
    return (
        <Form {...action} className="flex flex-wrap items-start gap-1">
            {({ processing, errors }) => (
                <>
                    {comment && (
                        <Input
                            name="comment"
                            maxLength={500}
                            placeholder="Comment (optional)"
                            aria-label={`Comment on approving ${comment}`}
                            className="h-8 w-48"
                        />
                    )}
                    <Button size="sm" type="submit" disabled={processing}>
                        <Icon className="size-4" aria-hidden />
                        {label}
                    </Button>
                    {(errors.request || errors.budget_override) && (
                        <p className="mt-1 w-full text-xs text-destructive">
                            {errors.request ?? errors.budget_override}
                        </p>
                    )}
                </>
            )}
        </Form>
    );
}

function OpenRequest({ payment, today }: { payment: Payment; today: string }) {
    const [closing, setClosing] = useState<'return' | 'reject' | null>(null);
    const [paying, setPaying] = useState(false);
    const status = STATUS[payment.status];

    return (
        <div className="grid gap-2 p-3">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <span className="font-mono text-xs">{payment.number}</span>{' '}
                    <span className="font-medium">{payment.description}</span>{' '}
                    <StatusBadge tone={status?.tone}>
                        {status?.label ?? payment.status}
                    </StatusBadge>
                    <div className="text-xs text-muted-foreground">
                        {KINDS[payment.kind]}
                        {payment.payee && ` to ${payment.payee}`} · from{' '}
                        {payment.from}
                        {payment.to && ` · ${payment.to}`}
                        {payment.costCentre && ` · ${payment.costCentre}`} · for{' '}
                        {payment.payOn}
                        {payment.corrects && ` · corrects ${payment.corrects}`}
                    </div>
                    <div className="text-xs">
                        <Trail payment={payment} />
                    </div>
                    <ApprovalProgress approvals={payment.approvals} />
                    <Documents payment={payment} />
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <Amount
                        minor={payment.amountMinor}
                        currency={payment.currency}
                        className="font-semibold"
                    />
                    {payment.canReview && (
                        <StepButton
                            action={review.form(payment.id)}
                            label="Mark reviewed"
                            icon={Eye}
                        />
                    )}
                    {payment.canApprove && payment.approvingFor && (
                        <span className="text-xs text-muted-foreground">
                            In {payment.approvingFor}'s place
                        </span>
                    )}
                    {payment.canApprove && payment.overBudget.length === 0 && (
                        <StepButton
                            action={approve.form(payment.id)}
                            label="Approve"
                            icon={Check}
                            comment={payment.number}
                        />
                    )}
                    {payment.canDisburse && (
                        <Button
                            size="sm"
                            onClick={() => setPaying((value) => !value)}
                        >
                            <Banknote className="size-4" aria-hidden />
                            Disburse
                        </Button>
                    )}
                    {payment.canReturn && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                setClosing((value) =>
                                    value === 'return' ? null : 'return',
                                )
                            }
                        >
                            <CornerUpLeft className="size-4" aria-hidden />
                            Return to correct
                        </Button>
                    )}
                    {payment.canReject && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                setClosing((value) =>
                                    value === 'reject' ? null : 'reject',
                                )
                            }
                        >
                            <X className="size-4" aria-hidden />
                            Reject
                        </Button>
                    )}
                    {payment.canWithdraw && (
                        <Form {...withdraw.form(payment.id)}>
                            {({ processing }) => (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    type="submit"
                                    disabled={processing}
                                >
                                    <Undo2 className="size-4" aria-hidden />
                                    Withdraw
                                </Button>
                            )}
                        </Form>
                    )}
                </div>
            </div>

            {paying && (
                <Form
                    {...disburse.form(payment.id)}
                    className="flex flex-wrap items-end gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <Field
                                id={`paid-on-${payment.id}`}
                                label="Paid on"
                                error={errors.paid_on ?? errors.entry_date}
                            >
                                <Input
                                    id={`paid-on-${payment.id}`}
                                    name="paid_on"
                                    type="date"
                                    defaultValue={today}
                                    required
                                />
                            </Field>
                            <Field
                                id={`reference-${payment.id}`}
                                label="Reference"
                                error={errors.reference}
                                className="min-w-48 flex-1"
                            >
                                <Input
                                    id={`reference-${payment.id}`}
                                    name="reference"
                                    maxLength={64}
                                />
                            </Field>
                            <Button type="submit" disabled={processing}>
                                Pay {payment.number}
                            </Button>
                            {refusal(errors) && (
                                <p className="w-full text-sm text-destructive">
                                    {refusal(errors)}
                                </p>
                            )}
                        </>
                    )}
                </Form>
            )}

            {closing && (
                <Form
                    {...(closing === 'return'
                        ? returnRequest.form(payment.id)
                        : reject.form(payment.id))}
                    className="flex flex-wrap items-end gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <Field
                                id={`reason-${payment.id}`}
                                label={
                                    closing === 'return'
                                        ? 'What to correct'
                                        : 'Why'
                                }
                                error={errors.reason ?? errors.request}
                                className="min-w-64 flex-1"
                            >
                                <Input
                                    id={`reason-${payment.id}`}
                                    name="reason"
                                    required
                                    maxLength={200}
                                />
                            </Field>
                            <Button
                                type="submit"
                                variant={
                                    closing === 'return'
                                        ? 'default'
                                        : 'destructive'
                                }
                                disabled={processing}
                            >
                                {closing === 'return'
                                    ? `Return ${payment.number}`
                                    : `Reject ${payment.number}`}
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </div>
    );
}
