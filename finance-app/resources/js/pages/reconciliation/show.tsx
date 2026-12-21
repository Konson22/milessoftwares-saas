import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { CheckCheck, Link2, Unlink, Wand2 } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { AttachmentsPanel } from '@/components/attachments';
import type { Attachment } from '@/components/attachments';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Amount } from '@/components/amount';
import { Select } from '@/components/field';
import { useCan } from '@/lib/access';
import { show as showJournal } from '@/routes/journals';
import {
    auto,
    destroy,
    group as groupRoute,
    index,
    reconcile,
    undo,
} from '@/routes/reconciliation';
import {
    approve,
    enter,
    match,
    reject,
    unmatch,
} from '@/routes/reconciliation/lines';

type Option = { id: string; label: string };

type Line = {
    id: string;
    date: string;
    description: string;
    reference: string | null;
    amountMinor: number;
    match: {
        journalId: string;
        number: string;
        date: string;
        memo: string;
    } | null;
    candidates: {
        id: string;
        journalId: string;
        number: string;
        date: string;
        memo: string;
    }[];
    rule: { accountId: string; account: string; memo: string | null } | null;
    /** Matched together with other lines. */
    group: {
        id: string;
        ledger: {
            journalId: string;
            number: string;
            date: string;
            amountMinor: number;
        }[];
    } | null;
    /** An entry proposed for it, waiting for someone else's approval. */
    adjustment: {
        account: string;
        memo: string | null;
        by: string | null;
        own: boolean;
    } | null;
};

type LedgerLine = {
    id: string;
    journalId: string;
    number: string;
    date: string;
    memo: string;
    amountMinor: number;
};

type Props = {
    attachments: Attachment[];
    canAttach: boolean;
    statement: {
        id: string;
        account: string;
        accountId: string;
        reference: string | null;
        startsOn: string;
        endsOn: string;
        openingMinor: number;
        closingMinor: number;
        linesMinor: number;
        reconciledAt: string | null;
        reconciledBy: string | null;
        importedBy: string;
        latest: boolean;
    };
    lines: Line[];
    accounts: Option[];
    ledger: LedgerLine[];
    adjustmentApproval: boolean;
    canApproveAdjustments: boolean;
    report: {
        asOf: string;
        statementMinor: number;
        depositsMinor: number;
        paymentsMinor: number;
        clearedAheadMinor: number;
        expectedMinor: number;
        booksMinor: number;
        differenceMinor: number;
        uncleared: {
            id: string;
            journalId: string;
            number: string;
            date: string;
            memo: string;
            amountMinor: number;
        }[];
    };
};

/**
 * Entering a statement line in the books against another account.
 */
function EnterLine({
    line,
    accounts,
    propose,
}: {
    line: Line;
    accounts: Option[];
    propose: boolean;
}) {
    return (
        <Form
            {...enter.form(line.id)}
            className="flex flex-wrap items-center gap-2"
        >
            {({ processing }) => (
                <>
                    <Select
                        name="account_id"
                        defaultValue={line.rule?.accountId ?? ''}
                        required
                        className="h-8 w-56"
                    >
                        <option value="">
                            {line.amountMinor > 0
                                ? 'Income from…'
                                : 'Spent on…'}
                        </option>
                        {accounts.map((account) => (
                            <option key={account.id} value={account.id}>
                                {account.label}
                            </option>
                        ))}
                    </Select>
                    <Input
                        name="memo"
                        placeholder={line.description}
                        defaultValue={line.rule?.memo ?? ''}
                        className="h-8 w-56"
                        maxLength={255}
                    />
                    <Button
                        size="sm"
                        type="submit"
                        variant="outline"
                        disabled={processing}
                    >
                        {propose
                            ? 'Propose the entry'
                            : line.amountMinor > 0
                              ? 'Record money in'
                              : 'Record money out'}
                    </Button>
                </>
            )}
        </Form>
    );
}

function Row({
    line,
    open,
    accounts,
    propose,
    canApprove,
}: {
    line: Line;
    open: boolean;
    accounts: Option[];
    propose: boolean;
    canApprove: boolean;
}) {
    const [entering, setEntering] = useState(false);
    const [rejecting, setRejecting] = useState(false);

    return (
        <TableRow className="align-top">
            <TableCell className="tabular-nums">{line.date}</TableCell>
            <TableCell>
                {line.description}
                {line.reference && (
                    <span className="block text-xs text-muted-foreground">
                        {line.reference}
                    </span>
                )}
            </TableCell>
            <TableCell className="text-right text-emerald-700">
                <Amount minor={Math.max(line.amountMinor, 0)} blankZero />
            </TableCell>
            <TableCell className="text-right">
                <Amount minor={Math.max(-line.amountMinor, 0)} blankZero />
            </TableCell>
            <TableCell className="min-w-80">
                {line.match ? (
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge tone="success">
                            <Link2 className="size-3" aria-hidden />
                            Matched
                        </StatusBadge>
                        <Link
                            href={showJournal(line.match.journalId)}
                            className="font-mono text-xs text-primary hover:underline"
                        >
                            {line.match.number}
                        </Link>
                        <span className="text-xs text-muted-foreground">
                            {line.match.date} · {line.match.memo}
                        </span>
                        {open && (
                            <Form {...unmatch.form(line.id)}>
                                {({ processing }) => (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        type="submit"
                                        disabled={processing}
                                    >
                                        <Unlink
                                            className="size-4"
                                            aria-hidden
                                        />
                                        Unmatch
                                    </Button>
                                )}
                            </Form>
                        )}
                    </div>
                ) : line.group ? (
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge tone="success">
                            <Link2 className="size-3" aria-hidden />
                            Matched together
                        </StatusBadge>
                        {line.group.ledger.map((cleared) => (
                            <Link
                                key={`${cleared.journalId}-${cleared.amountMinor}`}
                                href={showJournal(cleared.journalId)}
                                className="font-mono text-xs text-primary hover:underline"
                            >
                                {cleared.number}
                            </Link>
                        ))}
                        {open && (
                            <Form {...unmatch.form(line.id)}>
                                {({ processing }) => (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        type="submit"
                                        disabled={processing}
                                    >
                                        <Unlink
                                            className="size-4"
                                            aria-hidden
                                        />
                                        Unmatch the group
                                    </Button>
                                )}
                            </Form>
                        )}
                    </div>
                ) : line.adjustment ? (
                    <div className="grid gap-2">
                        <div className="flex flex-wrap items-center gap-2 text-xs">
                            <StatusBadge tone="warning">
                                Waiting for approval
                            </StatusBadge>
                            <span>
                                {line.adjustment.account}
                                {line.adjustment.memo &&
                                    ` · ${line.adjustment.memo}`}
                                {line.adjustment.by &&
                                    ` · proposed by ${line.adjustment.by}`}
                            </span>
                        </div>
                        {canApprove && !line.adjustment.own && (
                            <div className="flex flex-wrap items-center gap-2">
                                <Form {...approve.form(line.id)}>
                                    {({ processing }) => (
                                        <Button
                                            size="sm"
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Approve and record
                                        </Button>
                                    )}
                                </Form>
                                {rejecting ? (
                                    <Form
                                        {...reject.form(line.id)}
                                        className="flex gap-1"
                                    >
                                        {({ processing }) => (
                                            <>
                                                <Input
                                                    name="note"
                                                    required
                                                    maxLength={500}
                                                    placeholder="Why"
                                                    aria-label="Why it is rejected"
                                                    className="h-8 w-48"
                                                />
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    type="submit"
                                                    disabled={processing}
                                                >
                                                    Reject
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                ) : (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => setRejecting(true)}
                                    >
                                        Reject
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                ) : open ? (
                    <div className="grid gap-2">
                        {line.candidates.map((candidate) => (
                            <Form
                                key={candidate.id}
                                {...match.form(line.id)}
                                className="flex flex-wrap items-center gap-2"
                            >
                                {({ processing }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="journal_line_id"
                                            value={candidate.id}
                                        />
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Match
                                        </Button>
                                        <span className="font-mono text-xs">
                                            {candidate.number}
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            {candidate.date} · {candidate.memo}
                                        </span>
                                    </>
                                )}
                            </Form>
                        ))}
                        {line.candidates.length === 0 && (
                            <span className="text-xs text-muted-foreground">
                                Nothing in the books for this amount within 30
                                days.
                                {line.rule && ` Rule: ${line.rule.account}.`}
                            </span>
                        )}
                        {entering || line.candidates.length === 0 ? (
                            <EnterLine
                                line={line}
                                accounts={accounts}
                                propose={propose}
                            />
                        ) : (
                            <Button
                                size="sm"
                                variant="link"
                                className="justify-self-start px-0"
                                onClick={() => setEntering(true)}
                            >
                                None of these: record it
                            </Button>
                        )}
                    </div>
                ) : (
                    <StatusBadge tone="warning">Not matched</StatusBadge>
                )}
            </TableCell>
        </TableRow>
    );
}

/**
 * One statement: its lines matched to the books, reconciliation, and how the
 * bank's balance compares with the books' on its last day.
 */
export default function Statement({
    attachments,
    canAttach,
    statement,
    lines,
    accounts,
    ledger,
    adjustmentApproval,
    canApproveAdjustments,
    report,
}: Props) {
    const can = useCan();
    const { errors } = usePage().props;
    const manage = can('finance.banking.reconcile');
    const open = manage && statement.reconciledAt === null;
    const unmatched = lines.filter(
        (line) => line.match === null && line.group === null,
    ).length;
    const adds =
        statement.openingMinor + statement.linesMinor ===
        statement.closingMinor;
    const error =
        errors.statement ??
        errors.line ??
        errors.entry_date ??
        errors.account_id ??
        errors.group ??
        errors.journal;

    return (
        <>
            <Head title={`Statement ${statement.reference ?? ''}`} />
            <PageHeader
                title={`${statement.account}: ${statement.reference || 'statement'}`}
                description={`${statement.startsOn} to ${statement.endsOn}, imported by ${statement.importedBy}.`}
                badges={
                    statement.reconciledAt ? (
                        <StatusBadge tone="success">
                            Reconciled
                            {statement.reconciledBy &&
                                ` by ${statement.reconciledBy}`}
                        </StatusBadge>
                    ) : unmatched > 0 ? (
                        <StatusBadge tone="warning">
                            {unmatched} to match
                        </StatusBadge>
                    ) : (
                        <StatusBadge tone="info">
                            Ready to reconcile
                        </StatusBadge>
                    )
                }
                actions={
                    manage && (
                        <>
                            {open && unmatched > 0 && (
                                <Form {...auto.form(statement.id)}>
                                    {({ processing }) => (
                                        <Button
                                            variant="outline"
                                            type="submit"
                                            disabled={processing}
                                        >
                                            <Wand2
                                                className="size-4"
                                                aria-hidden
                                            />
                                            Match automatically
                                        </Button>
                                    )}
                                </Form>
                            )}
                            {open && (
                                <Form {...reconcile.form(statement.id)}>
                                    {({ processing }) => (
                                        <Button
                                            type="submit"
                                            disabled={
                                                processing ||
                                                unmatched > 0 ||
                                                !adds
                                            }
                                        >
                                            <CheckCheck
                                                className="size-4"
                                                aria-hidden
                                            />
                                            Reconcile
                                        </Button>
                                    )}
                                </Form>
                            )}
                            {statement.reconciledAt && (
                                <Form {...undo.form(statement.id)}>
                                    {({ processing }) => (
                                        <Button
                                            variant="outline"
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Undo reconciliation
                                        </Button>
                                    )}
                                </Form>
                            )}
                            {open && statement.latest && (
                                <Form {...destroy.form(statement.id)}>
                                    {({ processing }) => (
                                        <Button
                                            variant="ghost"
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Remove
                                        </Button>
                                    )}
                                </Form>
                            )}
                        </>
                    )
                }
            />

            {error && <p className="mb-4 text-sm text-destructive">{error}</p>}

            <div className="mb-4 grid gap-4 sm:grid-cols-4">
                {[
                    { label: 'Opening balance', minor: statement.openingMinor },
                    { label: 'Lines', minor: statement.linesMinor },
                    { label: 'Closing balance', minor: statement.closingMinor },
                ].map((tile) => (
                    <div key={tile.label} className="border bg-card p-3">
                        <p className="text-xs text-muted-foreground">
                            {tile.label}
                        </p>
                        <p className="text-lg font-semibold">
                            <Amount minor={tile.minor} />
                        </p>
                    </div>
                ))}
                <div className="border bg-card p-3">
                    <p className="text-xs text-muted-foreground">
                        Lines add up
                    </p>
                    <p className="text-lg font-semibold">
                        {adds ? (
                            <StatusBadge tone="success">Yes</StatusBadge>
                        ) : (
                            <StatusBadge tone="danger">
                                Off by{' '}
                                <Amount
                                    minor={
                                        statement.closingMinor -
                                        statement.openingMinor -
                                        statement.linesMinor
                                    }
                                />
                            </StatusBadge>
                        )}
                    </p>
                </div>
            </div>

            <Panel className="mb-4">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-28">Date</TableHead>
                            <TableHead>Description</TableHead>
                            <TableHead className="text-right">In</TableHead>
                            <TableHead className="text-right">Out</TableHead>
                            <TableHead>In the books</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {lines.length === 0 && (
                            <TableEmpty colSpan={5}>
                                This statement has no lines.
                            </TableEmpty>
                        )}
                        {lines.map((line) => (
                            <Row
                                key={line.id}
                                line={line}
                                open={open}
                                accounts={accounts}
                                propose={adjustmentApproval}
                                canApprove={
                                    canApproveAdjustments &&
                                    statement.reconciledAt === null
                                }
                            />
                        ))}
                    </TableBody>
                </Table>
            </Panel>

            {open && unmatched > 0 && ledger.length > 0 && (
                <MatchTogether
                    statementId={statement.id}
                    lines={lines.filter(
                        (line) => line.match === null && line.group === null,
                    )}
                    ledger={ledger}
                />
            )}

            <Panel className="max-w-3xl">
                <PanelHeader
                    title={`Reconciliation on ${report.asOf}`}
                    description="The bank's balance against the books'."
                />
                <PanelBody className="grid gap-1 text-sm">
                    {[
                        {
                            label: 'Balance per bank statement',
                            minor: report.statementMinor,
                        },
                        {
                            label: 'Add deposits not yet on a statement',
                            minor: report.depositsMinor,
                        },
                        {
                            label: 'Less payments not yet on a statement',
                            minor: -report.paymentsMinor,
                        },
                        ...(report.clearedAheadMinor !== 0
                            ? [
                                  {
                                      label: 'Less statement lines matched to later entries',
                                      minor: -report.clearedAheadMinor,
                                  },
                              ]
                            : []),
                    ].map((row) => (
                        <p
                            key={row.label}
                            className="flex justify-between gap-4"
                        >
                            <span>{row.label}</span>
                            <Amount minor={row.minor} />
                        </p>
                    ))}
                    <p className="flex justify-between gap-4 border-t pt-1 font-semibold">
                        <span>Expected balance in the books</span>
                        <Amount minor={report.expectedMinor} />
                    </p>
                    <p className="flex justify-between gap-4">
                        <span>Balance in the books</span>
                        <Amount minor={report.booksMinor} />
                    </p>
                    <p className="flex justify-between gap-4">
                        <span>Unexplained difference</span>
                        {report.differenceMinor === 0 ? (
                            <StatusBadge tone="success">None</StatusBadge>
                        ) : (
                            <Amount
                                minor={report.differenceMinor}
                                className="font-semibold"
                            />
                        )}
                    </p>
                    {report.differenceMinor !== 0 && (
                        <p className="text-xs text-muted-foreground">
                            Usually lines still to match, or the first
                            statement's opening balance differing from the books
                            on that day.
                        </p>
                    )}
                </PanelBody>
                {report.uncleared.length > 0 && (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Not yet on a statement</TableHead>
                                <TableHead>Journal</TableHead>
                                <TableHead>Memo</TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {report.uncleared.map((item) => (
                                <TableRow key={item.id}>
                                    <TableCell className="tabular-nums">
                                        {item.date}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs">
                                        <Link
                                            href={showJournal(item.journalId)}
                                            className="text-primary hover:underline"
                                        >
                                            {item.number}
                                        </Link>
                                    </TableCell>
                                    <TableCell className="max-w-80 truncate">
                                        {item.memo}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={item.amountMinor} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </Panel>

            <p className="mt-4 text-sm">
                <Link href={index()} className="text-primary hover:underline">
                    All statements
                </Link>
            </p>
            <div className="mt-3">
                <AttachmentsPanel
                    subjects="bank-statements"
                    id={statement.id}
                    attachments={attachments}
                    canAttach={canAttach}
                />
            </div>
        </>
    );
}

/**
 * Several statement lines and ledger lines matched together once their
 * totals agree: one deposit for several receipts, a payment the bank split.
 */
function MatchTogether({
    statementId,
    lines,
    ledger,
}: {
    statementId: string;
    lines: Line[];
    ledger: LedgerLine[];
}) {
    const [chosenLines, setChosenLines] = useState<string[]>([]);
    const [chosenLedger, setChosenLedger] = useState<string[]>([]);
    const [processing, setProcessing] = useState(false);
    const toggle = (list: string[], id: string) =>
        list.includes(id)
            ? list.filter((other) => other !== id)
            : [...list, id];
    const bankSide = lines
        .filter((line) => chosenLines.includes(line.id))
        .reduce((sum, line) => sum + line.amountMinor, 0);
    const bookSide = ledger
        .filter((line) => chosenLedger.includes(line.id))
        .reduce((sum, line) => sum + line.amountMinor, 0);
    const ready =
        chosenLines.length > 0 &&
        chosenLedger.length > 0 &&
        chosenLines.length + chosenLedger.length >= 3 &&
        bankSide === bookSide;
    const submit = () =>
        router.post(
            groupRoute.url(statementId),
            { line_ids: chosenLines, journal_line_ids: chosenLedger },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: () => {
                    setChosenLines([]);
                    setChosenLedger([]);
                },
            },
        );

    return (
        <Panel className="mb-4">
            <PanelHeader
                title="Match several together"
                description="Tick statement lines and entries in the books whose totals agree."
            />
            <PanelBody className="grid gap-4 lg:grid-cols-2">
                <fieldset className="grid content-start gap-1 text-sm">
                    <legend className="mb-1 font-medium">
                        Statement lines
                    </legend>
                    {lines.map((line) => (
                        <label
                            key={line.id}
                            className="flex items-center gap-2"
                        >
                            <input
                                type="checkbox"
                                checked={chosenLines.includes(line.id)}
                                onChange={() =>
                                    setChosenLines((list) =>
                                        toggle(list, line.id),
                                    )
                                }
                            />
                            <span className="tabular-nums text-muted-foreground">
                                {line.date}
                            </span>
                            <span className="flex-1 truncate">
                                {line.description}
                            </span>
                            <Amount minor={line.amountMinor} />
                        </label>
                    ))}
                </fieldset>
                <fieldset className="grid max-h-96 content-start gap-1 overflow-y-auto text-sm">
                    <legend className="mb-1 font-medium">
                        Entries in the books, not cleared
                    </legend>
                    {ledger.map((line) => (
                        <label
                            key={line.id}
                            className="flex items-center gap-2"
                        >
                            <input
                                type="checkbox"
                                checked={chosenLedger.includes(line.id)}
                                onChange={() =>
                                    setChosenLedger((list) =>
                                        toggle(list, line.id),
                                    )
                                }
                            />
                            <span className="tabular-nums text-muted-foreground">
                                {line.date}
                            </span>
                            <span className="font-mono text-xs">
                                {line.number}
                            </span>
                            <span className="flex-1 truncate">{line.memo}</span>
                            <Amount minor={line.amountMinor} />
                        </label>
                    ))}
                </fieldset>
                <div className="flex flex-wrap items-center gap-4 text-sm lg:col-span-2">
                    <span>
                        Statement: <Amount minor={bankSide} />
                    </span>
                    <span>
                        Books: <Amount minor={bookSide} />
                    </span>
                    <span>
                        Difference: <Amount minor={bankSide - bookSide} />
                    </span>
                    <Button
                        type="button"
                        disabled={!ready || processing}
                        onClick={submit}
                    >
                        Match together
                    </Button>
                </div>
            </PanelBody>
        </Panel>
    );
}
