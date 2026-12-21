import { Form, Head, Link } from '@inertiajs/react';
import {
    Check,
    CopyPlus,
    CornerUpLeft,
    Pencil,
    Send,
    Trash2,
} from 'lucide-react';
import { Fragment, useState } from 'react';
import { Amount } from '@/components/amount';
import { Field } from '@/components/field';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { AttachmentsPanel } from '@/components/attachments';
import type { Attachment } from '@/components/attachments';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { useCan } from '@/lib/access';
import { useAmountStep } from '@/lib/format';
import {
    approve,
    destroy,
    forecast,
    returnMethod,
    revise,
    revision,
    show,
    submit,
    transfer,
    update,
} from '@/routes/budgets';
import { VERSION } from './index';
import { budgetVsActual } from '@/routes/reports';
import {
    approve as approveTransfer,
    reject as rejectTransfer,
} from '@/routes/budget-transfers';
import { Select } from '@/components/field';
import { toMinor } from '@/components/lines-editor';

type Props = {
    attachments: Attachment[];
    canAttach: boolean;
    budget: {
        id: string;
        name: string;
        year: string;
        costCentre: string | null;
        version: keyof typeof VERSION;
        revises: { id: string; name: string } | null;
        later: {
            id: string;
            name: string;
            version: keyof typeof VERSION;
            status: 'draft' | 'submitted' | 'approved';
        }[];
        status: 'draft' | 'submitted' | 'approved';
        submittedBy: string | null;
        submittedAt: string | null;
        approvedBy: string | null;
        approvedAt: string | null;
        statusNote: string | null;
    };
    approval: { enabled: boolean; editable: boolean; canDecide: boolean };
    periods: { number: number; label: string }[];
    accounts: { id: string; label: string; type: 'revenue' | 'expense' }[];
    /** Account id → period number → amount (minor units). */
    amounts: Record<string, Record<string, number>>;
    transfers: Transfer[];
    /** Other budgets of the year that budget can be moved to. */
    otherBudgets: { id: string; name: string }[];
    /** Approved, not a forecast and not replaced: budget can be moved in it. */
    inUse: boolean;
};

type Transfer = {
    id: string;
    otherBudget: { direction: 'to' | 'from'; name: string | null } | null;
    from: string;
    fromPeriod: number;
    to: string;
    toPeriod: number;
    amountMinor: number;
    reason: string;
    status: 'pending' | 'applied' | 'rejected';
    requestedBy: string;
    own: boolean;
    decidedBy: string | null;
    decisionNote: string | null;
    createdAt: string;
};

/**
 * One budget as a grid: an amount per revenue and expense account and month.
 */
export default function ShowBudget({
    attachments,
    canAttach,
    budget,
    approval,
    periods,
    accounts,
    amounts,
    transfers,
    otherBudgets,
    inUse,
}: Props) {
    const can = useCan();
    const manage = can('finance.budgets.manage');
    const edit = manage && approval.editable;
    const step = useAmountStep();
    const scale = step === '1' ? 1 : 100;
    const major = (minor: number) =>
        (minor / scale).toFixed(step === '1' ? 0 : 2);

    // Typed values, as strings, by account and period.
    const [values, setValues] = useState<
        Record<string, Record<number, string>>
    >(() =>
        Object.fromEntries(
            accounts.map((account) => [
                account.id,
                Object.fromEntries(
                    periods.map((period) => {
                        const minor = amounts[account.id]?.[period.number];

                        return [
                            period.number,
                            minor === undefined ? '' : major(minor),
                        ];
                    }),
                ),
            ]),
        ),
    );

    const set = (account: string, period: number, value: string) =>
        setValues((current) => ({
            ...current,
            [account]: { ...current[account], [period]: value },
        }));
    const parse = (value: string) =>
        value.startsWith('-')
            ? -toMinor(value.slice(1), step)
            : toMinor(value, step);
    const rowTotal = (account: string) =>
        periods.reduce(
            (sum, period) =>
                sum + parse(values[account]?.[period.number] ?? ''),
            0,
        );
    const columnTotal = (type: string, period: number) =>
        accounts
            .filter((account) => account.type === type)
            .reduce(
                (sum, account) =>
                    sum + parse(values[account.id]?.[period] ?? ''),
                0,
            );
    const typeTotal = (type: string) =>
        accounts
            .filter((account) => account.type === type)
            .reduce((sum, account) => sum + rowTotal(account.id), 0);

    /** Spreads a yearly amount evenly, the remainder in the last month. */
    const spread = (account: string, yearly: string) => {
        const total = parse(yearly);
        const each = Math.trunc(total / periods.length);
        setValues((current) => ({
            ...current,
            [account]: Object.fromEntries(
                periods.map((period, index) => [
                    period.number,
                    major(
                        index === periods.length - 1
                            ? total - each * (periods.length - 1)
                            : each,
                    ),
                ]),
            ),
        }));
    };

    const section = (type: 'revenue' | 'expense', title: string) => (
        <>
            <TableRow className="hover:bg-transparent">
                <TableCell
                    colSpan={periods.length + 2}
                    className="pt-4 font-semibold"
                >
                    {title}
                </TableCell>
            </TableRow>
            {accounts
                .filter((account) => account.type === type)
                .map((account) => (
                    <TableRow key={account.id}>
                        <TableCell className="sticky left-0 min-w-56 bg-card">
                            {account.label}
                            {edit && (
                                <Input
                                    aria-label={`Spread a yearly amount for ${account.label}`}
                                    placeholder="Spread a year…"
                                    inputMode="decimal"
                                    className="mt-1 h-7 w-36 text-xs"
                                    onKeyDown={(event) => {
                                        if (event.key === 'Enter') {
                                            event.preventDefault();
                                            spread(
                                                account.id,
                                                event.currentTarget.value,
                                            );
                                            event.currentTarget.value = '';
                                        }
                                    }}
                                />
                            )}
                        </TableCell>
                        {periods.map((period) => (
                            <TableCell key={period.number} className="p-1">
                                <Input
                                    name={`amounts[${account.id}][${period.number}]`}
                                    value={
                                        values[account.id]?.[period.number] ??
                                        ''
                                    }
                                    onChange={(event) =>
                                        set(
                                            account.id,
                                            period.number,
                                            event.target.value,
                                        )
                                    }
                                    inputMode="decimal"
                                    disabled={!edit}
                                    className="w-24 text-right tabular-nums"
                                    aria-label={`${account.label}, ${period.label}`}
                                />
                            </TableCell>
                        ))}
                        <TableCell className="text-right font-medium">
                            <Amount minor={rowTotal(account.id)} blankZero />
                        </TableCell>
                    </TableRow>
                ))}
            <TableRow className="hover:bg-transparent">
                <TableCell className="sticky left-0 bg-card font-medium">
                    Total {title.toLowerCase()}
                </TableCell>
                {periods.map((period) => (
                    <TableCell
                        key={period.number}
                        className="text-right font-medium"
                    >
                        <Amount
                            minor={columnTotal(type, period.number)}
                            blankZero
                        />
                    </TableCell>
                ))}
                <TableCell className="text-right font-semibold">
                    <Amount minor={typeTotal(type)} />
                </TableCell>
            </TableRow>
            <div className="mt-3">
                <AttachmentsPanel
                    subjects="budgets"
                    id={budget.id}
                    attachments={attachments}
                    canAttach={canAttach}
                />
            </div>
        </>
    );

    return (
        <>
            <Head title={`Budget ${budget.name}`} />
            <PageHeader
                title={`Budget ${budget.name}`}
                description={`${budget.year} · ${budget.costCentre ?? 'Whole organization'} · ${VERSION[budget.version]}`}
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link
                                href={budgetVsActual({
                                    query: { budget: budget.id },
                                })}
                            >
                                Budget vs actual
                            </Link>
                        </Button>
                        {edit && (
                            <Form {...destroy.form(budget.id)}>
                                {({ processing }) => (
                                    <Button
                                        type="submit"
                                        variant="ghost"
                                        disabled={processing}
                                    >
                                        <Trash2
                                            className="size-4"
                                            aria-hidden
                                        />
                                        Delete
                                    </Button>
                                )}
                            </Form>
                        )}
                    </>
                }
            />

            {(approval.enabled || budget.status !== 'approved') && (
                <BudgetStatus
                    budget={budget}
                    approval={approval}
                    manage={manage}
                />
            )}

            <Versions budget={budget} manage={manage} />

            <Form
                {...update.form(budget.id)}
                options={{ preserveScroll: true }}
            >
                {({ errors, processing }) => (
                    <Panel>
                        {edit && (
                            <PanelBody className="flex flex-wrap items-end gap-3">
                                <Field
                                    id="name"
                                    label="Name"
                                    error={errors.name}
                                    className="w-64"
                                >
                                    <Input
                                        id="name"
                                        name="name"
                                        defaultValue={budget.name}
                                        required
                                        maxLength={100}
                                    />
                                </Field>
                                <Button type="submit" disabled={processing}>
                                    Save budget
                                </Button>
                                {Object.entries(errors)
                                    .filter(([key]) => key !== 'name')
                                    .slice(0, 1)
                                    .map(([key, message]) => (
                                        <p
                                            key={key}
                                            className="text-sm text-destructive"
                                        >
                                            {message}
                                        </p>
                                    ))}
                            </PanelBody>
                        )}
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="sticky left-0 bg-card">
                                            Account
                                        </TableHead>
                                        {periods.map((period) => (
                                            <TableHead
                                                key={period.number}
                                                className="text-right whitespace-nowrap"
                                            >
                                                {period.label}
                                            </TableHead>
                                        ))}
                                        <TableHead className="text-right">
                                            Year
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    <Fragment>
                                        {section('revenue', 'Revenue')}
                                        {section('expense', 'Expenses')}
                                    </Fragment>
                                </TableBody>
                                <TableFooter>
                                    <TableRow className="hover:bg-transparent">
                                        <TableCell className="sticky left-0 bg-muted font-semibold">
                                            Planned profit
                                        </TableCell>
                                        {periods.map((period) => (
                                            <TableCell
                                                key={period.number}
                                                className="text-right font-semibold"
                                            >
                                                <Amount
                                                    minor={
                                                        columnTotal(
                                                            'revenue',
                                                            period.number,
                                                        ) -
                                                        columnTotal(
                                                            'expense',
                                                            period.number,
                                                        )
                                                    }
                                                />
                                            </TableCell>
                                        ))}
                                        <TableCell className="text-right font-semibold">
                                            <Amount
                                                minor={
                                                    typeTotal('revenue') -
                                                    typeTotal('expense')
                                                }
                                            />
                                        </TableCell>
                                    </TableRow>
                                </TableFooter>
                            </Table>
                        </div>
                    </Panel>
                )}
            </Form>

            <Transfers
                budgetId={budget.id}
                transfers={transfers}
                otherBudgets={otherBudgets}
                periods={periods}
                accounts={accounts.filter(
                    (account) => account.type === 'expense',
                )}
                canMove={manage && inUse}
            />
        </>
    );
}

const TRANSFER: Record<Transfer['status'], { label: string; tone: Tone }> = {
    pending: { label: 'Waiting for approval', tone: 'warning' },
    applied: { label: 'Applied', tone: 'success' },
    rejected: { label: 'Rejected', tone: 'neutral' },
};

/**
 * Budget moved between expense accounts or months; its total never changes.
 */
function Transfers({
    budgetId,
    transfers,
    otherBudgets,
    periods,
    accounts,
    canMove,
}: {
    budgetId: string;
    transfers: Transfer[];
    otherBudgets: Props['otherBudgets'];
    periods: Props['periods'];
    accounts: Props['accounts'];
    canMove: boolean;
}) {
    const can = useCan();
    const decide = can('finance.budgets.approve');
    const step = useAmountStep();
    const [rejecting, setRejecting] = useState<string | null>(null);
    const month = (number: number) =>
        periods.find((period) => period.number === number)?.label ?? number;
    if (transfers.length === 0 && !canMove) {
        return null;
    }
    const accountSelect = (name: string, label: string, error?: string) => (
        <Field id={name} label={label} error={error}>
            <Select id={name} name={name} required defaultValue="">
                <option value="">Choose an account…</option>
                {accounts.map((account) => (
                    <option key={account.id} value={account.id}>
                        {account.label}
                    </option>
                ))}
            </Select>
        </Field>
    );
    const monthSelect = (name: string, label: string, error?: string) => (
        <Field id={name} label={label} error={error}>
            <Select id={name} name={name} required defaultValue="">
                <option value="">Month…</option>
                {periods.map((period) => (
                    <option key={period.number} value={period.number}>
                        {period.label}
                    </option>
                ))}
            </Select>
        </Field>
    );

    return (
        <Panel className="mt-3">
            <PanelHeader
                title="Budget transfers"
                description="Move budget between expense accounts or months. At most what the month holds and the account has not spent this year."
            />
            {transfers.length > 0 && (
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>From</TableHead>
                                <TableHead>To</TableHead>
                                <TableHead>Reason</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {transfers.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell>
                                        {row.from}
                                        <div className="text-xs text-muted-foreground">
                                            {month(row.fromPeriod)}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {row.to}
                                        {row.otherBudget?.direction ===
                                            'to' && (
                                            <div className="text-xs">
                                                in {row.otherBudget.name}
                                            </div>
                                        )}
                                        <div className="text-xs text-muted-foreground">
                                            {month(row.toPeriod)}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {row.reason}
                                        <div className="text-xs">
                                            {row.requestedBy}
                                            {row.decidedBy &&
                                                ` · decided by ${row.decidedBy}`}
                                            {row.decisionNote &&
                                                `: ${row.decisionNote}`}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={TRANSFER[row.status].tone}
                                        >
                                            {TRANSFER[row.status].label}
                                        </StatusBadge>
                                        {row.status === 'pending' &&
                                            decide &&
                                            !row.own && (
                                                <div className="mt-1 flex flex-wrap gap-1">
                                                    <Form
                                                        {...approveTransfer.form(
                                                            row.id,
                                                        )}
                                                        options={{
                                                            preserveScroll: true,
                                                        }}
                                                    >
                                                        {({ processing }) => (
                                                            <Button
                                                                size="sm"
                                                                type="submit"
                                                                disabled={
                                                                    processing
                                                                }
                                                            >
                                                                Approve
                                                            </Button>
                                                        )}
                                                    </Form>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            setRejecting(
                                                                (value) =>
                                                                    value ===
                                                                    row.id
                                                                        ? null
                                                                        : row.id,
                                                            )
                                                        }
                                                    >
                                                        Reject
                                                    </Button>
                                                </div>
                                            )}
                                        {rejecting === row.id && (
                                            <Form
                                                {...rejectTransfer.form(row.id)}
                                                options={{
                                                    preserveScroll: true,
                                                }}
                                                className="mt-1 flex gap-1"
                                            >
                                                {({ processing }) => (
                                                    <>
                                                        <Input
                                                            name="note"
                                                            required
                                                            maxLength={500}
                                                            placeholder="Why"
                                                            aria-label="Why it is rejected"
                                                            className="h-8 w-40"
                                                        />
                                                        <Button
                                                            size="sm"
                                                            type="submit"
                                                            variant="outline"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            Reject
                                                        </Button>
                                                    </>
                                                )}
                                            </Form>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.amountMinor} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}
            {canMove && (
                <PanelBody className="border-t">
                    <Form
                        {...transfer.form(budgetId)}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        className="grid gap-3 sm:grid-cols-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                {accountSelect(
                                    'from_account_id',
                                    'From account',
                                    errors.from_account_id ?? errors.budget,
                                )}
                                {monthSelect(
                                    'from_period',
                                    'From month',
                                    errors.from_period,
                                )}
                                <Field
                                    id="transfer-amount"
                                    label="Amount"
                                    error={errors.amount}
                                >
                                    <Input
                                        id="transfer-amount"
                                        name="amount"
                                        type="number"
                                        min="0"
                                        step={step}
                                        required
                                    />
                                </Field>
                                {otherBudgets.length > 0 && (
                                    <Field
                                        id="to_budget_id"
                                        label="To budget (optional)"
                                        error={errors.to_budget_id}
                                    >
                                        <Select
                                            id="to_budget_id"
                                            name="to_budget_id"
                                            defaultValue=""
                                        >
                                            <option value="">
                                                This budget
                                            </option>
                                            {otherBudgets.map((other) => (
                                                <option
                                                    key={other.id}
                                                    value={other.id}
                                                >
                                                    {other.name}
                                                </option>
                                            ))}
                                        </Select>
                                    </Field>
                                )}
                                {accountSelect(
                                    'to_account_id',
                                    'To account',
                                    errors.to_account_id,
                                )}
                                {monthSelect(
                                    'to_period',
                                    'To month',
                                    errors.to_period,
                                )}
                                <Field
                                    id="transfer-reason"
                                    label="Reason"
                                    error={errors.reason}
                                >
                                    <Input
                                        id="transfer-reason"
                                        name="reason"
                                        required
                                        maxLength={500}
                                    />
                                </Field>
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        Move budget
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </PanelBody>
            )}
        </Panel>
    );
}

const STATUS: Record<Props['budget']['status'], { label: string; tone: Tone }> =
    {
        draft: { label: 'Draft', tone: 'neutral' },
        submitted: { label: 'Waiting for approval', tone: 'warning' },
        approved: { label: 'Approved', tone: 'success' },
    };

/**
 * Where the budget stands in approval, and the next step for whoever may take it.
 */
function BudgetStatus({
    budget,
    approval,
    manage,
}: {
    budget: Props['budget'];
    approval: Props['approval'];
    manage: boolean;
}) {
    const [closing, setClosing] = useState<'return' | 'revise' | null>(null);
    const when = (at: string | null) =>
        at ? `, ${new Date(at).toLocaleString()}` : '';

    return (
        <Panel className="mb-3">
            <PanelBody className="grid gap-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="text-sm">
                        <StatusBadge tone={STATUS[budget.status].tone}>
                            {STATUS[budget.status].label}
                        </StatusBadge>{' '}
                        <span className="text-muted-foreground">
                            {budget.status === 'approved'
                                ? budget.approvedBy
                                    ? `by ${budget.approvedBy}${when(budget.approvedAt)}. It counts for budget control.`
                                    : 'It counts for budget control.'
                                : budget.status === 'submitted'
                                  ? `Submitted by ${budget.submittedBy ?? 'someone'}${when(budget.submittedAt)}. It counts for budget control once someone else approves it.`
                                  : 'It counts for budget control once submitted and approved.'}
                        </span>
                        {budget.statusNote && budget.status === 'draft' && (
                            <div className="mt-1 text-amber-800">
                                Note: {budget.statusNote}
                            </div>
                        )}
                    </div>
                    <div className="flex flex-wrap gap-1">
                        {manage && budget.status === 'draft' && (
                            <Form {...submit.form(budget.id)}>
                                {({ processing }) => (
                                    <Button
                                        size="sm"
                                        type="submit"
                                        disabled={processing}
                                    >
                                        <Send className="size-4" aria-hidden />
                                        Submit for approval
                                    </Button>
                                )}
                            </Form>
                        )}
                        {approval.canDecide && (
                            <>
                                <Form {...approve.form(budget.id)}>
                                    {({ processing }) => (
                                        <Button
                                            size="sm"
                                            type="submit"
                                            disabled={processing}
                                        >
                                            <Check
                                                className="size-4"
                                                aria-hidden
                                            />
                                            Approve
                                        </Button>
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
                                    Return to draft
                                </Button>
                            </>
                        )}
                        {manage &&
                            approval.enabled &&
                            budget.status === 'approved' && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setClosing((value) =>
                                            value === 'revise'
                                                ? null
                                                : 'revise',
                                        )
                                    }
                                >
                                    <Pencil className="size-4" aria-hidden />
                                    Reopen as draft
                                </Button>
                            )}
                    </div>
                </div>
                {closing && (
                    <Form
                        {...(closing === 'return'
                            ? returnMethod.form(budget.id)
                            : revise.form(budget.id))}
                        className="flex flex-wrap items-end gap-2"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Field
                                    id="budget-reason"
                                    label={
                                        closing === 'return'
                                            ? 'What to change'
                                            : 'Why it is reopened'
                                    }
                                    error={errors.reason ?? errors.budget}
                                    hint={
                                        closing === 'revise'
                                            ? 'Until it is approved again it does not count for budget control.'
                                            : undefined
                                    }
                                    className="min-w-64 flex-1"
                                >
                                    <Input
                                        id="budget-reason"
                                        name="reason"
                                        required
                                        maxLength={500}
                                    />
                                </Field>
                                <Button type="submit" disabled={processing}>
                                    {closing === 'return'
                                        ? 'Return to draft'
                                        : 'Reopen as draft'}
                                </Button>
                            </>
                        )}
                    </Form>
                )}
            </PanelBody>
        </Panel>
    );
}

/**
 * Where the budget sits among its versions, and making a revision (replaces
 * it once approved) or a forecast (actuals so far, this budget for the rest).
 */
function Versions({
    budget,
    manage,
}: {
    budget: Props['budget'];
    manage: boolean;
}) {
    const [making, setMaking] = useState<'revision' | 'forecast' | null>(null);
    const replaced = budget.later.some(
        (later) => later.version === 'revised' && later.status === 'approved',
    );
    const canMake =
        manage && budget.status === 'approved' && budget.version !== 'forecast';
    if (!budget.revises && budget.later.length === 0 && !canMake) {
        return null;
    }

    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Versions"
                description={
                    budget.version === 'forecast'
                        ? 'A forecast is for reports only: it never controls spending.'
                        : replaced
                          ? 'Replaced by an approved revision: it no longer controls spending.'
                          : 'A revision is a copy to change; once approved it replaces this budget for budget control, and this one is kept.'
                }
            />
            <PanelBody className="grid gap-3 text-sm">
                {budget.revises && (
                    <p>
                        Made from{' '}
                        <Link
                            href={show(budget.revises.id)}
                            className="text-primary hover:underline"
                        >
                            {budget.revises.name}
                        </Link>
                        .
                    </p>
                )}
                {budget.later.length > 0 && (
                    <ul className="grid gap-1">
                        {budget.later.map((later) => (
                            <li key={later.id}>
                                {VERSION[later.version]}:{' '}
                                <Link
                                    href={show(later.id)}
                                    className="text-primary hover:underline"
                                >
                                    {later.name}
                                </Link>{' '}
                                <span className="text-muted-foreground">
                                    ({STATUS[later.status].label.toLowerCase()})
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
                {canMake && (
                    <div className="flex flex-wrap gap-1">
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                setMaking((value) =>
                                    value === 'revision' ? null : 'revision',
                                )
                            }
                        >
                            <CopyPlus className="size-4" aria-hidden />
                            New revision
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                setMaking((value) =>
                                    value === 'forecast' ? null : 'forecast',
                                )
                            }
                        >
                            New forecast
                        </Button>
                    </div>
                )}
                {making && (
                    <Form
                        {...(making === 'revision'
                            ? revision.form(budget.id)
                            : forecast.form(budget.id))}
                        className="flex flex-wrap items-end gap-2"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Field
                                    id="version-name"
                                    label={
                                        making === 'revision'
                                            ? 'Name of the revision'
                                            : 'Name of the forecast'
                                    }
                                    error={errors.name ?? errors.budget}
                                    hint={
                                        making === 'forecast'
                                            ? 'Months already over take what was posted; the rest keep this budget.'
                                            : undefined
                                    }
                                    className="min-w-64 flex-1"
                                >
                                    <Input
                                        id="version-name"
                                        name="name"
                                        required
                                        maxLength={100}
                                        defaultValue={
                                            making === 'revision'
                                                ? `${budget.name} revised`
                                                : `${budget.name} forecast`
                                        }
                                    />
                                </Field>
                                <Button type="submit" disabled={processing}>
                                    {making === 'revision'
                                        ? 'Make revision'
                                        : 'Make forecast'}
                                </Button>
                            </>
                        )}
                    </Form>
                )}
            </PanelBody>
        </Panel>
    );
}
