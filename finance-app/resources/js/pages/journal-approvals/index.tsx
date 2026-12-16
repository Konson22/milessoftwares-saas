import { Form, Head, Link } from '@inertiajs/react';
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
import { type Delegation, Delegations } from '@/components/delegations';
import { useCan } from '@/lib/access';
import {
    approve,
    reject,
    returnMethod as returnDraft,
    withdraw,
} from '@/routes/journal-approvals';
import {
    create as createJournal,
    show as journalRoute,
} from '@/routes/journals';
import { index as recurringJournals } from '@/routes/recurring-journals';

type Draft = {
    id: string;
    number: string;
    date: string;
    memo: string;
    totalMinor: number;
    status: string;
    submittedBy: string;
    submittedAt: string;
    own: boolean;
    reviewedBy: string | null;
    reviewedAt: string | null;
    reviewNote: string | null;
    journal: { id: string; number: string } | null;
    approvals: ApprovalProgressData;
    approvedByMe: boolean;
    approvingFor: string | null;
    canCorrect: boolean;
    corrects: string | null;
    lines: {
        account: string;
        description: string | null;
        debitMinor: number;
        creditMinor: number;
        dimensions: string;
    }[];
};

type Props = {
    pending: Draft[];
    decided: Draft[];
    recurringAwaiting: number;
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
 * Manual journals waiting for a second person, and recent decisions.
 */
export default function JournalApprovals({
    pending,
    decided,
    recurringAwaiting,
    delegations,
    canDelegate,
    today,
}: Props) {
    const can = useCan();
    const approver = can('finance.journals.approve');

    return (
        <>
            <Head title="Journal approvals" />
            <PageHeader
                title="Journal approvals"
                description="A second person checks manual journals before they reach the books. Nobody approves their own entry."
            />

            {recurringAwaiting > 0 && (
                <p className="mb-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    {recurringAwaiting === 1
                        ? '1 recurring journal is'
                        : `${recurringAwaiting} recurring journals are`}{' '}
                    waiting for approval and will not post until approved:{' '}
                    <Link
                        href={recurringJournals()}
                        className="font-medium underline"
                    >
                        Recurring journals
                    </Link>
                    .
                </p>
            )}

            <Panel className="mb-3">
                <PanelHeader
                    title="Waiting for approval"
                    description="Not in the books yet: they move no balance until approved."
                />
                {pending.length === 0 ? (
                    <EmptyState icon={ShieldCheck} title="Nothing waiting">
                        Journals that need approval appear here when they are
                        entered.
                    </EmptyState>
                ) : (
                    <div className="divide-y">
                        {pending.map((draft) => (
                            <PendingDraft
                                key={draft.id}
                                draft={draft}
                                approver={approver}
                                poster={
                                    can('finance.journals.post') ||
                                    can('finance.journals.prepare')
                                }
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
                                <TableHead>Entry</TableHead>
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
                                        {draft.journal && (
                                            <Link
                                                href={journalRoute(
                                                    draft.journal.id,
                                                )}
                                                className="font-mono text-xs hover:underline"
                                            >
                                                → {draft.journal.number}
                                            </Link>
                                        )}
                                        <div className="text-xs text-muted-foreground">
                                            {draft.date} · {draft.memo}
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
                                                href={createJournal({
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
                scope="journal"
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
    poster,
}: {
    draft: Draft;
    approver: boolean;
    poster: boolean;
}) {
    const [closing, setClosing] = useState<'return' | 'reject' | null>(null);

    return (
        <div className="grid gap-2 p-3">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <span className="font-mono text-xs">{draft.number}</span>{' '}
                    <span className="font-medium">{draft.memo}</span>
                    <div className="text-xs text-muted-foreground">
                        Dated {draft.date} · entered by {draft.submittedBy},{' '}
                        {new Date(draft.submittedAt).toLocaleString()}
                        {draft.corrects && ` · corrects ${draft.corrects}`}
                    </div>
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
                                            <Button
                                                size="sm"
                                                type="submit"
                                                disabled={processing}
                                            >
                                                <Check
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                                {draft.approvals.given + 1 <
                                                draft.approvals.required
                                                    ? 'Approve'
                                                    : 'Approve and post'}
                                            </Button>
                                            {errors.draft && (
                                                <p className="mt-1 text-xs text-destructive">
                                                    {errors.draft}
                                                </p>
                                            )}
                                            {errors.entry_date && (
                                                <p className="mt-1 text-xs text-destructive">
                                                    {errors.entry_date}
                                                </p>
                                            )}
                                        </>
                                    )}
                                </Form>
                                {approver && (
                                    <>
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
                            </>
                        )}
                    {draft.own && poster && (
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
                        <TableHead className="text-right">Debit</TableHead>
                        <TableHead className="text-right">Credit</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {draft.lines.map((line, index) => (
                        <TableRow key={index}>
                            <TableCell>
                                {line.account}
                                {line.dimensions && (
                                    <div className="text-xs text-muted-foreground">
                                        {line.dimensions}
                                    </div>
                                )}
                            </TableCell>
                            <TableCell className="text-muted-foreground">
                                {line.description}
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={line.debitMinor} blankZero />
                            </TableCell>
                            <TableCell className="text-right">
                                <Amount minor={line.creditMinor} blankZero />
                            </TableCell>
                        </TableRow>
                    ))}
                    <TableRow>
                        <TableCell colSpan={2} className="font-medium">
                            Total
                        </TableCell>
                        <TableCell className="text-right font-medium">
                            <Amount minor={draft.totalMinor} />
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
