import { Form, Head, Link } from '@inertiajs/react';
import { type Delegation, Delegations } from '@/components/delegations';
import { Check, CornerUpLeft, ShieldCheck, Undo2, X } from 'lucide-react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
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
import {
    approve,
    reject,
    returnMethod as returnDraft,
    withdraw,
} from '@/routes/bill-approvals';
import { create as createBill, show as billRoute } from '@/routes/bills';

type Draft = {
    id: string;
    number: string;
    status: string;
    supplier: string;
    supplierReference: string | null;
    billDate: string;
    dueOn: string | null;
    memo: string | null;
    currency: string | null;
    totalMinor: number;
    submittedBy: string;
    submittedAt: string;
    own: boolean;
    reviewedBy: string | null;
    reviewedAt: string | null;
    reviewNote: string | null;
    approvals: ApprovalProgressData;
    approvedByMe: boolean;
    approvingFor: string | null;
    canCorrect: boolean;
    corrects: string | null;
    bill: { id: string; number: string } | null;
    lines: {
        account: string;
        description: string;
        amountMinor: number;
        taxCode: string | null;
    }[];
};

type Props = {
    pending: Draft[];
    decided: Draft[];
    delegations: Delegation[];
    canDelegate: boolean;
    today: string;
};

const STATUS: Record<string, { label: string; tone: Tone }> = {
    pending: { label: 'Waiting', tone: 'warning' },
    approved: { label: 'Approved', tone: 'success' },
    rejected: { label: 'Rejected', tone: 'danger' },
    withdrawn: { label: 'Withdrawn', tone: 'neutral' },
    returned: { label: 'Returned to correct', tone: 'warning' },
};

/**
 * Supplier bills entered by hand, waiting for someone else's approval before
 * they are recorded, and recent decisions.
 */
export default function BillApprovals({
    pending,
    decided,
    delegations,
    canDelegate,
    today,
}: Props) {
    const can = useCan();

    return (
        <>
            <Head title="Bill approvals" />
            <PageHeader
                title="Bill approvals"
                description="Someone else checks supplier bills before they are recorded. Nobody approves their own entry."
            />

            <Panel className="mb-3">
                <PanelHeader
                    title="Waiting for approval"
                    description="Not recorded yet: they are not owed in payables, count against no budget and cannot be paid until approved."
                />
                {pending.length === 0 ? (
                    <EmptyState icon={ShieldCheck} title="Nothing waiting">
                        Bills that need approval appear here when they are
                        entered.
                    </EmptyState>
                ) : (
                    <div className="divide-y">
                        {pending.map((draft) => (
                            <PendingDraft
                                key={draft.id}
                                draft={draft}
                                approver={can('finance.bills.approve')}
                                enterer={can('finance.bills.manage')}
                            />
                        ))}
                    </div>
                )}
            </Panel>

            <Panel>
                <PanelHeader title="Recent decisions" />
                {decided.length === 0 ? (
                    <PanelBody className="text-sm text-muted-foreground">
                        None yet.
                    </PanelBody>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Bill</TableHead>
                                <TableHead>Entered by</TableHead>
                                <TableHead>Decision</TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {decided.map((draft) => (
                                <TableRow key={draft.id}>
                                    <TableCell>
                                        <span className="font-mono text-xs">
                                            {draft.number}
                                        </span>{' '}
                                        {draft.bill && (
                                            <Link
                                                href={billRoute(draft.bill.id)}
                                                className="font-mono text-xs hover:underline"
                                            >
                                                → {draft.bill.number}
                                            </Link>
                                        )}
                                        <div className="text-xs text-muted-foreground">
                                            {draft.billDate} · {draft.supplier}
                                            {draft.supplierReference &&
                                                ` · ${draft.supplierReference}`}
                                        </div>
                                    </TableCell>
                                    <TableCell>{draft.submittedBy}</TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={STATUS[draft.status]?.tone}
                                        >
                                            {STATUS[draft.status]?.label ??
                                                draft.status}
                                        </StatusBadge>
                                        <div className="text-xs text-muted-foreground">
                                            {draft.reviewedBy}
                                            {draft.reviewedAt &&
                                                `, ${new Date(draft.reviewedAt).toLocaleString()}`}
                                            {draft.reviewNote &&
                                                `: ${draft.reviewNote}`}
                                        </div>
                                        <ApprovalProgress
                                            approvals={draft.approvals}
                                        />
                                        {draft.canCorrect && (
                                            <Link
                                                href={createBill({
                                                    query: {
                                                        corrects: draft.id,
                                                    },
                                                })}
                                                className="text-xs font-medium underline"
                                            >
                                                Correct and resubmit
                                            </Link>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={draft.totalMinor} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </Panel>

            <Delegations
                scope="bill"
                delegations={delegations}
                canDelegate={canDelegate}
                today={today}
            />
        </>
    );
}

function PendingDraft({
    draft,
    approver,
    enterer,
}: {
    draft: Draft;
    approver: boolean;
    enterer: boolean;
}) {
    const [closing, setClosing] = useState<'return' | 'reject' | null>(null);
    const last = draft.approvals.given + 1 >= draft.approvals.required;

    return (
        <div className="grid gap-2 p-3">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <span className="font-mono text-xs">{draft.number}</span>{' '}
                    <span className="font-medium">{draft.supplier}</span>
                    {draft.supplierReference && (
                        <span className="text-sm text-muted-foreground">
                            {' '}
                            · invoice {draft.supplierReference}
                        </span>
                    )}
                    <div className="text-xs text-muted-foreground">
                        Dated {draft.billDate}
                        {draft.dueOn && `, due ${draft.dueOn}`} · entered by{' '}
                        {draft.submittedBy},{' '}
                        {new Date(draft.submittedAt).toLocaleString()}
                        {draft.corrects && ` · corrects ${draft.corrects}`}
                    </div>
                    {draft.memo && <div className="text-sm">{draft.memo}</div>}
                    <ApprovalProgress approvals={draft.approvals} />
                </div>
                <div className="flex flex-wrap gap-1">
                    {draft.approvedByMe && (
                        <span className="self-center text-xs text-muted-foreground">
                            You approved it: someone else gives the next
                            approval.
                        </span>
                    )}
                    {(approver || draft.approvingFor) &&
                        !draft.own &&
                        !draft.approvedByMe && (
                            <>
                                {draft.approvingFor && (
                                    <span className="self-center text-xs text-muted-foreground">
                                        In {draft.approvingFor}'s place
                                    </span>
                                )}
                                <Form
                                    {...approve.form(draft.id)}
                                    className="flex flex-wrap items-start gap-1"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <Input
                                                name="comment"
                                                maxLength={500}
                                                placeholder="Comment (optional)"
                                                aria-label={`Comment on approving ${draft.number}`}
                                                className="h-8 w-48"
                                            />
                                            {last && (
                                                <Input
                                                    name="budget_override"
                                                    maxLength={500}
                                                    placeholder="Reason if over budget"
                                                    aria-label={`Reason for going over budget with ${draft.number}`}
                                                    className="h-8 w-48"
                                                />
                                            )}
                                            <Button
                                                size="sm"
                                                type="submit"
                                                disabled={processing}
                                            >
                                                <Check
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                                {last
                                                    ? 'Approve and record'
                                                    : 'Approve'}
                                            </Button>
                                            {Object.entries(errors).map(
                                                ([key, message]) => (
                                                    <p
                                                        key={key}
                                                        className="mt-1 w-full text-xs text-destructive"
                                                    >
                                                        {message}
                                                    </p>
                                                ),
                                            )}
                                        </>
                                    )}
                                </Form>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setClosing((value) =>
                                            value === 'return'
                                                ? null
                                                : 'return',
                                        )
                                    }
                                >
                                    <CornerUpLeft
                                        className="size-4"
                                        aria-hidden
                                    />
                                    Return to correct
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setClosing((value) =>
                                            value === 'reject'
                                                ? null
                                                : 'reject',
                                        )
                                    }
                                >
                                    <X className="size-4" aria-hidden />
                                    Reject
                                </Button>
                            </>
                        )}
                    {draft.own && enterer && (
                        <Form {...withdraw.form(draft.id)}>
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
                    {draft.own && (
                        <span className="self-center text-xs text-muted-foreground">
                            Your entry: someone else approves it.
                        </span>
                    )}
                </div>
            </div>

            {closing && (
                <Form
                    {...(closing === 'return'
                        ? returnDraft.form(draft.id)
                        : reject.form(draft.id))}
                    className="flex flex-wrap items-end gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <Field
                                id={`reason-${draft.id}`}
                                label={
                                    closing === 'return'
                                        ? 'What to correct'
                                        : 'Why'
                                }
                                error={errors.reason ?? errors.draft}
                                className="min-w-64 flex-1"
                            >
                                <Input
                                    id={`reason-${draft.id}`}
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
                                    ? `Return ${draft.number}`
                                    : `Reject ${draft.number}`}
                            </Button>
                        </>
                    )}
                </Form>
            )}

            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Account</TableHead>
                        <TableHead>Description</TableHead>
                        <TableHead>Tax</TableHead>
                        <TableHead className="text-right">
                            Amount{draft.currency && ` (${draft.currency})`}
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {draft.lines.map((line, index) => (
                        <TableRow key={index}>
                            <TableCell>{line.account}</TableCell>
                            <TableCell className="text-muted-foreground">
                                {line.description}
                            </TableCell>
                            <TableCell className="text-muted-foreground">
                                {line.taxCode}
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount
                                    minor={line.amountMinor}
                                    currency={draft.currency}
                                />
                            </TableCell>
                        </TableRow>
                    ))}
                    <TableRow>
                        <TableCell colSpan={3} className="font-medium">
                            Total with tax, in the books' currency
                        </TableCell>
                        <TableCell className="text-right font-medium">
                            <Amount minor={draft.totalMinor} />
                        </TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        </div>
    );
}
