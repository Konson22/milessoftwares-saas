import { Form, Head, usePage } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { CurrencySelect } from '@/components/currency-select';
import { Field, Select } from '@/components/field';
import { useMoney } from '@/lib/use-money';
import {
    approve,
    ask,
    cancel,
    pay,
    receipt,
    reject,
    resubmit,
    reverse,
    store,
} from '@/routes/expenses';
import { store as storePolicy } from '@/routes/expenses/policies';
import { store as storeCategory } from '@/routes/expenses/categories';
import {
    end,
    generate,
    pause,
    resume,
    store as storeSchedule,
} from '@/routes/expenses/schedules';

type Expense = {
    id: string;
    reference: string | null;
    category: string;
    description: string;
    payee: string | null;
    amountMinor: number;
    requestedMinor: number;
    approvedMinor: number | null;
    paidMinor: number;
    currency: string;
    paidFrom: string;
    incurredOn: string;
    status: string | null;
    paymentStatus: string | null;
    level: string | null;
    selfAuthorised: boolean;
    mine: boolean;
    paidByMe: boolean;
    recordedBy: string | null;
    approvedBy: string | null;
    paidBy: string | null;
    decisionNote: string | null;
    hasReceipt: boolean;
    noReceiptReason: string | null;
    history: {
        action: string;
        amountMinor: number | null;
        note: string | null;
        by: string | null;
        at: string;
    }[];
};

type Policy = {
    currency: string;
    cashier_limit_minor: number;
    cashier_daily_minor: number | null;
    manager_limit_minor: number | null;
    receipt_required: boolean;
};

const LEVELS: Record<string, string> = {
    cashier: 'self-authorised',
    manager: 'needs a manager',
    admin: 'needs the business owner',
};

function stage(expense: Expense): string {
    if (expense.paidFrom !== 'cash') {
        return expense.status === 'rejected' ? 'refused' : 'recorded';
    }
    if (expense.paymentStatus === 'reversed') return 'paid, then reversed';
    if (expense.paymentStatus === 'paid') return 'paid from the drawer';
    switch (expense.status) {
        case 'pending':
            return `waiting · ${LEVELS[expense.level ?? 'manager'] ?? ''}`;
        case 'clarification':
            return 'question asked';
        case 'approved':
            return 'approved, not paid yet';
        case 'rejected':
            return 'refused';
        case 'cancelled':
            return 'cancelled';
        default:
            return expense.status ?? '';
    }
}

export default function Expenses({
    expenses,
    categories,
    schedules = [],
    canManage,
    canApprove = false,
    canCategorise,
    canSetLimits = false,
    policies = [],
    idempotencyKey,
    openShift,
}: {
    expenses: Expense[];
    categories: {
        id: string;
        name: string;
        code: string;
        always_approve?: boolean;
    }[];
    canApprove?: boolean;
    canSetLimits?: boolean;
    policies?: Policy[];
    schedules?: {
        id: string;
        description: string;
        next_due_on: string;
        active: boolean;
        status?: string;
    }[];
    methods: { id: string; name: string; kind: string }[];
    openShift: boolean;
    canManage: boolean;
    canCategorise: boolean;
    idempotencyKey: string;
}) {
    const money = useMoney();
    const { errors, currency } = usePage().props;
    const limit = (minor: number | null, code: string) =>
        minor === null ? 'no limit' : `${money(minor)} ${code}`;

    return (
        <>
            <Head title="Expenses" />
            <PageHeader
                title="Expenses"
                description="A drawer expense within your limit is paid at once. Above it, a manager (or, above the manager limit, the business owner) approves it first; then the cashier pays it from the drawer."
            />
            {policies.length > 0 && (
                <Panel className="mb-4">
                    <PanelHeader title="Spending limits at this station" />
                    <PanelBody>
                        <ul className="grid gap-1 text-sm">
                            {policies.map((policy) => (
                                <li key={policy.currency}>
                                    {policy.currency}: cashier alone up to{' '}
                                    {money(policy.cashier_limit_minor)} per
                                    expense
                                    {policy.cashier_daily_minor !== null &&
                                        `, ${money(policy.cashier_daily_minor)} a day`}
                                    ; manager up to{' '}
                                    {limit(
                                        policy.manager_limit_minor,
                                        policy.currency,
                                    )}
                                    ; above that the business owner.
                                    {policy.receipt_required &&
                                        ' Receipt (or a reason) required.'}
                                </li>
                            ))}
                        </ul>
                        {canSetLimits && (
                            <Form
                                {...storePolicy.form()}
                                className="mt-3 grid gap-3 md:grid-cols-3"
                            >
                                <Field id="policy_currency" label="Currency">
                                    <CurrencySelect
                                        id="policy_currency"
                                        defaultValue={currency}
                                    />
                                </Field>
                                <Field id="policy_scope" label="Applies to">
                                    <Select
                                        id="policy_scope"
                                        name="scope"
                                        defaultValue="organization"
                                        options={[
                                            {
                                                value: 'organization',
                                                label: 'Every station',
                                            },
                                            {
                                                value: 'branch',
                                                label: 'This station only',
                                            },
                                        ]}
                                    />
                                </Field>
                                <Field
                                    id="cashier_limit"
                                    label="Cashier alone, per expense"
                                    error={errors.cashier_limit}
                                >
                                    <Input
                                        id="cashier_limit"
                                        name="cashier_limit"
                                        inputMode="decimal"
                                        required
                                    />
                                </Field>
                                <Field
                                    id="cashier_daily"
                                    label="Cashier alone, per day"
                                    error={errors.cashier_daily}
                                    hint="Blank: no daily cap"
                                >
                                    <Input
                                        id="cashier_daily"
                                        name="cashier_daily"
                                        inputMode="decimal"
                                    />
                                </Field>
                                <Field
                                    id="manager_limit"
                                    label="Branch manager, per expense"
                                    error={errors.manager_limit}
                                    hint="Blank: no limit; above it, the owner"
                                >
                                    <Input
                                        id="manager_limit"
                                        name="manager_limit"
                                        inputMode="decimal"
                                    />
                                </Field>
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="receipt_required"
                                        value="1"
                                    />
                                    Receipt or reason required
                                </label>
                                <Button type="submit">Save limits</Button>
                            </Form>
                        )}
                    </PanelBody>
                </Panel>
            )}
            <Panel className="mb-4">
                <PanelBody>
                    <ul className="grid gap-2 text-sm">
                        {expenses.map((expense) => (
                            <li key={expense.id} className="border-b pb-2">
                                <p>
                                    <span className="font-mono text-xs">
                                        {expense.reference ?? ''}
                                    </span>{' '}
                                    {expense.incurredOn} · {expense.category}:{' '}
                                    {expense.description}
                                    {expense.payee
                                        ? ` · ${expense.payee}`
                                        : ''}{' '}
                                    · {money(expense.requestedMinor)}{' '}
                                    {expense.currency}
                                    {expense.approvedMinor !== null &&
                                        expense.approvedMinor !==
                                            expense.requestedMinor &&
                                        ` (approved ${money(expense.approvedMinor)})`}{' '}
                                    ·{' '}
                                    {expense.paidFrom === 'cash'
                                        ? 'drawer'
                                        : expense.paidFrom}{' '}
                                    · <strong>{stage(expense)}</strong>
                                    {expense.selfAuthorised && (
                                        <span className="ml-1 border px-1 text-xs">
                                            self-authorised
                                        </span>
                                    )}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {expense.recordedBy &&
                                        `Asked by ${expense.recordedBy}`}
                                    {expense.approvedBy &&
                                        !expense.selfAuthorised &&
                                        ` · approved by ${expense.approvedBy}`}
                                    {expense.paidBy &&
                                        ` · paid by ${expense.paidBy}`}
                                    {expense.decisionNote &&
                                        ` · ${expense.decisionNote}`}
                                    {expense.noReceiptReason &&
                                        ` · no receipt: ${expense.noReceiptReason}`}
                                    {expense.hasReceipt && (
                                        <>
                                            {' · '}
                                            <a
                                                className="underline"
                                                href={receipt.url(expense.id)}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                receipt
                                            </a>
                                        </>
                                    )}
                                </p>
                                {expense.history.length > 1 && (
                                    <details className="text-xs text-muted-foreground">
                                        <summary>History</summary>
                                        <ul>
                                            {expense.history.map((step) => (
                                                <li key={step.at + step.action}>
                                                    {step.at
                                                        .slice(0, 16)
                                                        .replace('T', ' ')}{' '}
                                                    {step.action}
                                                    {step.amountMinor !==
                                                        null &&
                                                        ` ${money(step.amountMinor)}`}
                                                    {step.by && ` · ${step.by}`}
                                                    {step.note &&
                                                        ` · ${step.note}`}
                                                </li>
                                            ))}
                                        </ul>
                                    </details>
                                )}
                                <div className="mt-1 flex flex-wrap gap-2">
                                    {canApprove &&
                                        expense.status === 'pending' &&
                                        !expense.mine && (
                                            <>
                                                <Form
                                                    {...approve.form(
                                                        expense.id,
                                                    )}
                                                    className="flex gap-2"
                                                >
                                                    <Input
                                                        name="approved_amount"
                                                        placeholder="Amount (blank = all)"
                                                        aria-label="Approved amount"
                                                        inputMode="decimal"
                                                        className="w-36"
                                                    />
                                                    <Input
                                                        name="decision_note"
                                                        placeholder="Note (optional)"
                                                        aria-label="Approval note"
                                                    />
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                    >
                                                        Approve
                                                    </Button>
                                                </Form>
                                                <Form
                                                    {...ask.form(expense.id)}
                                                    className="flex gap-2"
                                                >
                                                    <Input
                                                        name="decision_note"
                                                        placeholder="Question"
                                                        aria-label="Question"
                                                        required
                                                    />
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                        variant="outline"
                                                    >
                                                        Ask
                                                    </Button>
                                                </Form>
                                            </>
                                        )}
                                    {canApprove &&
                                        (expense.status === 'pending' ||
                                            expense.status ===
                                                'clarification') &&
                                        !expense.mine && (
                                            <Form
                                                {...reject.form(expense.id)}
                                                className="flex gap-2"
                                            >
                                                <Input
                                                    name="decision_note"
                                                    placeholder="Why it is refused"
                                                    aria-label="Refusal note"
                                                    required
                                                />
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="outline"
                                                >
                                                    Refuse
                                                </Button>
                                            </Form>
                                        )}
                                    {expense.mine &&
                                        expense.status === 'clarification' && (
                                            <Form
                                                {...resubmit.form(expense.id)}
                                                className="flex gap-2"
                                            >
                                                <Input
                                                    name="answer"
                                                    placeholder="Your answer"
                                                    aria-label="Answer"
                                                    required
                                                />
                                                <Button type="submit" size="sm">
                                                    Send back
                                                </Button>
                                            </Form>
                                        )}
                                    {canManage &&
                                        expense.paidFrom === 'cash' &&
                                        expense.status === 'approved' &&
                                        expense.paymentStatus === 'unpaid' && (
                                            <Form {...pay.form(expense.id)}>
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    disabled={!openShift}
                                                >
                                                    Pay from drawer
                                                </Button>
                                            </Form>
                                        )}
                                    {(expense.mine || canApprove) &&
                                        expense.paidFrom === 'cash' &&
                                        [
                                            'pending',
                                            'clarification',
                                            'approved',
                                        ].includes(expense.status ?? '') &&
                                        expense.paymentStatus === 'unpaid' && (
                                            <Form {...cancel.form(expense.id)}>
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="ghost"
                                                >
                                                    Cancel
                                                </Button>
                                            </Form>
                                        )}
                                    {canApprove &&
                                        expense.paymentStatus === 'paid' &&
                                        expense.paidFrom === 'cash' &&
                                        !expense.mine &&
                                        !expense.paidByMe && (
                                            <Form
                                                {...reverse.form(expense.id)}
                                                className="flex gap-2"
                                            >
                                                <Input
                                                    name="reason"
                                                    placeholder="Why the payment is reversed"
                                                    aria-label="Reversal reason"
                                                    required
                                                />
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="outline"
                                                >
                                                    Reverse
                                                </Button>
                                            </Form>
                                        )}
                                </div>
                            </li>
                        ))}
                    </ul>
                </PanelBody>
            </Panel>
            {canManage && (
                <Panel>
                    <PanelHeader
                        title="Record"
                        description={
                            openShift
                                ? 'The drawer is open.'
                                : 'Open a shift before paying from the drawer.'
                        }
                    />
                    <PanelBody>
                        <Form
                            {...store.form()}
                            className="grid gap-3 md:grid-cols-2"
                        >
                            <input
                                type="hidden"
                                name="idempotency_key"
                                value={idempotencyKey}
                            />
                            <Field
                                id="category_id"
                                label="Category"
                                error={errors.category_id}
                                hint={
                                    categories.length === 0
                                        ? 'A company administrator adds categories first.'
                                        : undefined
                                }
                            >
                                <Select
                                    id="category_id"
                                    name="category_id"
                                    placeholder="Choose"
                                    options={categories.map((category) => ({
                                        value: category.id,
                                        label: category.name,
                                    }))}
                                />
                            </Field>
                            <Field
                                id="currency"
                                label="Currency"
                                error={errors.currency}
                            >
                                <CurrencySelect
                                    id="currency"
                                    defaultValue={currency}
                                />
                            </Field>
                            <Field
                                id="description"
                                label="Description"
                                error={errors.description}
                            >
                                <Input
                                    id="description"
                                    name="description"
                                    required
                                />
                            </Field>
                            <Field
                                id="amount"
                                label="Amount"
                                error={errors.amount}
                            >
                                <Input
                                    id="amount"
                                    name="amount"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                            <Field
                                id="paid_from"
                                label="Paid from"
                                error={errors.paid_from}
                            >
                                <Select
                                    id="paid_from"
                                    name="paid_from"
                                    defaultValue="cash"
                                    options={[
                                        { value: 'cash', label: 'Drawer' },
                                        { value: 'bank', label: 'Bank' },
                                    ]}
                                />
                            </Field>
                            <Field
                                id="payee"
                                label="Payee"
                                error={errors.payee}
                            >
                                <Input id="payee" name="payee" />
                            </Field>
                            <Field
                                id="receipt"
                                label="Receipt (photo or PDF)"
                                error={errors.receipt}
                            >
                                <Input
                                    id="receipt"
                                    name="receipt"
                                    type="file"
                                    accept="image/*,application/pdf"
                                />
                            </Field>
                            <Field
                                id="no_receipt_reason"
                                label="No receipt? Say why"
                                error={errors.no_receipt_reason}
                            >
                                <Input
                                    id="no_receipt_reason"
                                    name="no_receipt_reason"
                                />
                            </Field>
                            <Button type="submit">Save expense</Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            {canManage && (
                <Panel className="mt-4">
                    <PanelHeader
                        title="Recurring plan"
                        description="A plan is not an expense until a due date is generated."
                    />
                    <PanelBody>
                        {schedules.length > 0 && (
                            <ul className="mb-3 grid gap-2 text-sm">
                                {schedules.map((schedule) => (
                                    <li
                                        key={schedule.id}
                                        className="flex flex-wrap items-center gap-2"
                                    >
                                        <span>
                                            {schedule.description} · next{' '}
                                            {String(schedule.next_due_on).slice(
                                                0,
                                                10,
                                            )}
                                            {schedule.status === 'paused'
                                                ? ' · paused'
                                                : ''}
                                            {schedule.status === 'ended'
                                                ? ' · ended'
                                                : ''}
                                        </span>
                                        {schedule.status !== 'ended' &&
                                            schedule.active && (
                                                <Form
                                                    {...pause.form(schedule.id)}
                                                >
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                        variant="outline"
                                                    >
                                                        Pause
                                                    </Button>
                                                </Form>
                                            )}
                                        {schedule.status === 'paused' && (
                                            <Form {...resume.form(schedule.id)}>
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="outline"
                                                >
                                                    Resume
                                                </Button>
                                            </Form>
                                        )}
                                        {schedule.status !== 'ended' && (
                                            <Form {...end.form(schedule.id)}>
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="outline"
                                                >
                                                    End
                                                </Button>
                                            </Form>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                        <Form
                            {...storeSchedule.form()}
                            className="grid gap-3 md:grid-cols-2"
                        >
                            <Field
                                id="schedule_category_id"
                                label="Category"
                                error={errors.category_id}
                            >
                                <Select
                                    id="schedule_category_id"
                                    name="category_id"
                                    options={categories.map((category) => ({
                                        value: category.id,
                                        label: category.name,
                                    }))}
                                />
                            </Field>
                            <Field id="frequency" label="Frequency">
                                <Select
                                    id="frequency"
                                    name="frequency"
                                    defaultValue="monthly"
                                    options={[
                                        { value: 'daily', label: 'Daily' },
                                        { value: 'weekly', label: 'Weekly' },
                                        { value: 'monthly', label: 'Monthly' },
                                        {
                                            value: 'quarterly',
                                            label: 'Quarterly',
                                        },
                                        { value: 'yearly', label: 'Yearly' },
                                    ]}
                                />
                            </Field>
                            <Field
                                id="starts_on"
                                label="Starts"
                                error={errors.starts_on}
                            >
                                <Input
                                    id="starts_on"
                                    name="starts_on"
                                    type="date"
                                    required
                                />
                            </Field>
                            <Field
                                id="ends_on"
                                label="Ends"
                                error={errors.ends_on}
                            >
                                <Input
                                    id="ends_on"
                                    name="ends_on"
                                    type="date"
                                />
                            </Field>
                            <Field
                                id="schedule_amount"
                                label="Amount"
                                error={errors.amount}
                            >
                                <Input
                                    id="schedule_amount"
                                    name="amount"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                            <Field
                                id="schedule_description"
                                label="Description"
                                error={errors.description}
                            >
                                <Input
                                    id="schedule_description"
                                    name="description"
                                    required
                                />
                            </Field>
                            <Button type="submit">Save plan</Button>
                        </Form>
                        <Form {...generate.form()} className="mt-3">
                            <Button type="submit" variant="outline">
                                Generate due expenses
                            </Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            {canCategorise && (
                <Panel className="mt-4">
                    <PanelHeader
                        title="Categories"
                        description="Company administrators add categories. Stations record against them."
                    />
                    <PanelBody>
                        <Form
                            {...storeCategory.form()}
                            className="grid gap-3 md:grid-cols-2"
                        >
                            <Field
                                id="category_name"
                                label="Name"
                                error={errors.name}
                            >
                                <Input
                                    id="category_name"
                                    name="name"
                                    required
                                />
                            </Field>
                            <Field
                                id="category_code"
                                label="Code"
                                error={errors.code}
                            >
                                <Input
                                    id="category_code"
                                    name="code"
                                    required
                                />
                            </Field>
                            <Field id="default_type" label="Default type">
                                <Select
                                    id="default_type"
                                    name="default_type"
                                    defaultValue="once"
                                    options={[
                                        { value: 'once', label: 'One-time' },
                                        {
                                            value: 'recurring',
                                            label: 'Recurring',
                                        },
                                    ]}
                                />
                            </Field>
                            <Field
                                id="category_description"
                                label="Description"
                            >
                                <Input
                                    id="category_description"
                                    name="description"
                                />
                            </Field>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    name="always_approve"
                                    value="1"
                                />
                                Always needs a manager, whatever the amount
                            </label>
                            <Button type="submit">Add category</Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
        </>
    );
}
