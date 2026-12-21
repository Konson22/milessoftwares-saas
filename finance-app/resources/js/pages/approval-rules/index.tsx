import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import { Field } from '@/components/field';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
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
import { useAmountStep } from '@/lib/format';
import { settings as billSettings } from '@/routes/bill-approvals';
import {
    approval as budgetApproval,
    control as budgetControl,
} from '@/routes/budgets';
import { settings as journalSettings } from '@/routes/journal-approvals';
import { settings as paymentSettings } from '@/routes/payment-requests';
import { settings as pettyCashSettings } from '@/routes/petty-cash';
import { levels as levelsRoute, segregation } from '@/routes/approval-rules';
import { adjustmentApproval } from '@/routes/reconciliation';

type Level = { from: string; approvers: number };

type Props = {
    canChange: boolean;
    journals: { enabled: boolean; threshold: string };
    payments: { threshold: string; review: boolean };
    pettyCash: { max: string };
    segregation: boolean;
    budgets: { control: boolean; approval: boolean };
    bankAdjustmentApproval: boolean;
    bills: { enabled: boolean; threshold: string };
    levels: {
        journal: Level[];
        payment: Level[];
        bill: Level[];
        max: number;
    };
    history: {
        id: string;
        at: string;
        by: string | null;
        rules: string;
        before: string;
        after: string;
    }[];
};

/**
 * When journals and payments need a second person. Kept apart from the lists
 * of what is waiting, so setting the rules does not mean seeing the money.
 * Without finance.approvals.configure the page is read only (auditors).
 */
export default function ApprovalRules({
    canChange,
    journals,
    payments,
    pettyCash,
    segregation: strictSegregation,
    budgets,
    bankAdjustmentApproval,
    bills,
    levels,
    history,
}: Props) {
    return (
        <>
            <Head title="Approval rules" />
            <PageHeader
                title="Approval rules"
                description={
                    canChange
                        ? 'What needs a second person before it reaches the books. Changes do not affect anything already waiting.'
                        : 'What needs a second person before it reaches the books. You can see these rules but not change them.'
                }
            />
            <AlwaysOn />
            <PaymentRules setting={payments} canChange={canChange} />
            <JournalRules setting={journals} canChange={canChange} />
            <LevelRules
                subject="payment"
                title="Payment approvers"
                levels={levels.payment}
                max={levels.max}
                canChange={canChange}
            />
            <LevelRules
                subject="journal"
                title="Journal approvers"
                levels={levels.journal}
                max={levels.max}
                canChange={canChange}
            />
            <BillRules setting={bills} canChange={canChange} />
            <LevelRules
                subject="bill"
                title="Bill approvers"
                levels={levels.bill}
                max={levels.max}
                canChange={canChange}
            />
            <BudgetRules setting={budgets} canChange={canChange} />
            <SegregationRules
                strict={strictSegregation}
                canChange={canChange}
            />
            <PettyCashRules setting={pettyCash} canChange={canChange} />
            <BankRules on={bankAdjustmentApproval} canChange={canChange} />
            <History history={history} />
        </>
    );
}

/**
 * The controls no setting turns off, owners included.
 */
function AlwaysOn() {
    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Always on"
                description="These apply to everyone, organization owners included, and cannot be turned off."
            />
            <PanelBody>
                <ul className="grid list-disc gap-1 pl-5 text-sm">
                    <li>
                        Money leaves a bank only through a payment request, from
                        the approval limit up. That includes tax settlements,
                        journals and reversals that take money out of a bank,
                        and outgoing statement lines.
                    </li>
                    <li>
                        Nobody reviews or approves their own payment request, or
                        approves one they reviewed.
                    </li>
                    <li>
                        Nobody disburses a payment they prepared, reviewed or
                        approved.
                    </li>
                    <li>
                        Nobody approves their own journal, or a recurring
                        journal they set up or last changed.
                    </li>
                    <li>
                        A request is never edited: to change it, withdraw it and
                        raise another.
                    </li>
                    <li>
                        Cash and petty cash accounts never pay out more than
                        they hold. Only a fund's custodian pays from it; someone
                        else checks its vouchers and counts its cash.
                    </li>
                </ul>
            </PanelBody>
        </Panel>
    );
}

function PaymentRules({
    setting,
    canChange,
}: {
    setting: Props['payments'];
    canChange: boolean;
}) {
    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Payments"
                description="Apply to every payment request."
            />
            <PanelBody>
                <Form {...paymentSettings.form()}>
                    {({ processing, errors }) => (
                        <fieldset disabled={!canChange} className="grid gap-3">
                            <div className="grid gap-2 text-sm">
                                <Rule
                                    name="payment_review"
                                    checked={setting.review}
                                    label="Review before approval"
                                    hint="A reviewer checks each request before it reaches an approver."
                                />
                            </div>
                            <Field
                                id="payment-threshold"
                                label="Approval limit"
                                error={errors.threshold}
                                hint="Smaller payments need no approval. Blank: every payment does."
                                className="max-w-64"
                            >
                                <Input
                                    id="payment-threshold"
                                    name="threshold"
                                    inputMode="decimal"
                                    defaultValue={setting.threshold}
                                    className="text-right tabular-nums"
                                />
                            </Field>
                            {canChange && (
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        Save payment rules
                                    </Button>
                                </div>
                            )}
                        </fieldset>
                    )}
                </Form>
            </PanelBody>
        </Panel>
    );
}

/**
 * How many different people approve, by amount. With no level, one does.
 */
function LevelRules({
    subject,
    title,
    levels,
    max,
    canChange,
}: {
    subject: 'journal' | 'payment' | 'bill';
    title: string;
    levels: Level[];
    max: number;
    canChange: boolean;
}) {
    // Each row keeps its key, so removing one leaves the others' typing alone.
    const [rows, setRows] = useState(() =>
        levels.map((level, key) => ({ ...level, key })),
    );
    const [nextKey, setNextKey] = useState(levels.length);
    const step = useAmountStep();

    return (
        <Panel className="mb-3">
            <PanelHeader
                title={title}
                description="From an amount up (in the books' currency), how many different people must approve. Below the first level, or with none, one approval is enough. The number is fixed when something is submitted."
            />
            <PanelBody>
                <Form {...levelsRoute.form(subject)}>
                    {({ processing, errors }) => {
                        const error = (key: string) =>
                            (errors as Record<string, string | undefined>)[key];

                        return (
                            <fieldset
                                disabled={!canChange}
                                className="grid gap-3"
                            >
                                {rows.map((row, i) => (
                                    <div
                                        key={row.key}
                                        className="flex flex-wrap items-end gap-3"
                                    >
                                        <Field
                                            id={`${subject}-level-${i}-from`}
                                            label="From"
                                            error={
                                                error(`levels.${i}.from`) ??
                                                error(`levels.${i}`)
                                            }
                                            className="max-w-48"
                                        >
                                            <Input
                                                id={`${subject}-level-${i}-from`}
                                                name={`levels[${i}][from]`}
                                                type="number"
                                                min="0"
                                                step={step}
                                                defaultValue={row.from}
                                                className="text-right tabular-nums"
                                            />
                                        </Field>
                                        <Field
                                            id={`${subject}-level-${i}-approvers`}
                                            label="Approvers"
                                            error={error(
                                                `levels.${i}.approvers`,
                                            )}
                                            className="max-w-32"
                                        >
                                            <Input
                                                id={`${subject}-level-${i}-approvers`}
                                                name={`levels[${i}][approvers]`}
                                                type="number"
                                                min="1"
                                                max={max}
                                                defaultValue={row.approvers}
                                                className="text-right tabular-nums"
                                            />
                                        </Field>
                                        {canChange && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() =>
                                                    setRows(
                                                        rows.filter(
                                                            (_, j) => j !== i,
                                                        ),
                                                    )
                                                }
                                            >
                                                Remove
                                            </Button>
                                        )}
                                    </div>
                                ))}
                                {rows.length === 0 && (
                                    <p className="text-sm text-muted-foreground">
                                        One approval for every amount.
                                    </p>
                                )}
                                {error('levels') && (
                                    <p
                                        role="alert"
                                        className="text-xs text-destructive"
                                    >
                                        {error('levels')}
                                    </p>
                                )}
                                {canChange && (
                                    <div className="flex gap-2">
                                        {rows.length < 10 && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() => {
                                                    setRows([
                                                        ...rows,
                                                        {
                                                            from: '',
                                                            approvers: 2,
                                                            key: nextKey,
                                                        },
                                                    ]);
                                                    setNextKey(nextKey + 1);
                                                }}
                                            >
                                                Add level
                                            </Button>
                                        )}
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Save {title.toLowerCase()}
                                        </Button>
                                    </div>
                                )}
                            </fieldset>
                        );
                    }}
                </Form>
            </PanelBody>
        </Panel>
    );
}

function BudgetRules({
    setting,
    canChange,
}: {
    setting: Props['budgets'];
    canChange: boolean;
}) {
    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Budget control"
                description="Keeps supplier bills and expense payment requests within the year's budget for each expense account."
            />
            <PanelBody>
                <Form {...budgetControl.form()}>
                    {({ processing, errors }) => (
                        <fieldset disabled={!canChange} className="grid gap-3">
                            <div className="grid gap-2 text-sm">
                                <Rule
                                    name="budget_control"
                                    checked={setting.control}
                                    label="Stop spending over budget"
                                    hint="A bill that would go over budget is refused unless someone who sets budgets allows it with a reason. An expense request over budget always needs approval, and the approver gives the reason. Every override is in the audit trail. Spending counts what is posted plus requests still waiting to be paid; a cost centre without its own budget uses the organization-wide one."
                                />
                            </div>
                            {errors.budget_control && (
                                <p
                                    role="alert"
                                    className="text-xs text-destructive"
                                >
                                    {errors.budget_control}
                                </p>
                            )}
                            {canChange && (
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        Save budget control
                                    </Button>
                                </div>
                            )}
                        </fieldset>
                    )}
                </Form>
                <Form {...budgetApproval.form()} className="mt-4 border-t pt-4">
                    {({ processing, errors }) => (
                        <fieldset disabled={!canChange} className="grid gap-3">
                            <div className="grid gap-2 text-sm">
                                <Rule
                                    name="budget_approval"
                                    checked={setting.approval}
                                    label="Budgets need someone else's approval"
                                    hint="A new budget is a draft until it is submitted and someone else approves it. Only approved budgets count for budget control and the dashboard. An approved budget is revised back to draft to change it. Budgets that already exist stay approved."
                                />
                            </div>
                            {errors.budget_approval && (
                                <p
                                    role="alert"
                                    className="text-xs text-destructive"
                                >
                                    {errors.budget_approval}
                                </p>
                            )}
                            {canChange && (
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        Save budget approval
                                    </Button>
                                </div>
                            )}
                        </fieldset>
                    )}
                </Form>
            </PanelBody>
        </Panel>
    );
}

function BankRules({ on, canChange }: { on: boolean; canChange: boolean }) {
    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Bank reconciliation"
                description="Entries made from bank statement lines that match nothing in the books, such as bank charges and interest."
            />
            <PanelBody>
                <Form {...adjustmentApproval.form()}>
                    {({ processing, errors }) => (
                        <fieldset disabled={!canChange} className="grid gap-3">
                            <div className="grid gap-2 text-sm">
                                <Rule
                                    name="bank_adjustment_approval"
                                    checked={on}
                                    label="Entries from bank statements need someone else's approval"
                                    hint="Whoever reconciles proposes the entry (also through bank rules); a journal approver, not the proposer, posts or rejects it. Until then the line stays unmatched."
                                />
                            </div>
                            {errors.bank_adjustment_approval && (
                                <p
                                    role="alert"
                                    className="text-xs text-destructive"
                                >
                                    {errors.bank_adjustment_approval}
                                </p>
                            )}
                            {canChange && (
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        Save bank reconciliation rule
                                    </Button>
                                </div>
                            )}
                        </fieldset>
                    )}
                </Form>
            </PanelBody>
        </Panel>
    );
}

function SegregationRules({
    strict,
    canChange,
}: {
    strict: boolean;
    canChange: boolean;
}) {
    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Separation of duties"
                description="Always on: nobody reviews or approves their own request, approves what they reviewed, or pays out what they approved. Strict also stops whoever prepared a request below the approval limit, or prepared, reviewed or approved a payroll, from paying it out."
            />
            <PanelBody>
                <Form {...segregation.form()}>
                    {({ processing }) => (
                        <fieldset
                            disabled={!canChange}
                            className="flex flex-wrap items-center gap-3"
                        >
                            <input type="hidden" name="strict" value="0" />
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    name="strict"
                                    value="1"
                                    defaultChecked={strict}
                                />
                                Strict separation of duties
                            </label>
                            {canChange && (
                                <Button type="submit" disabled={processing}>
                                    Save
                                </Button>
                            )}
                        </fieldset>
                    )}
                </Form>
            </PanelBody>
        </Panel>
    );
}

function PettyCashRules({
    setting,
    canChange,
}: {
    setting: Props['pettyCash'];
    canChange: boolean;
}) {
    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Petty cash"
                description="The organization's petty cash policy: the most one voucher may be."
            />
            <PanelBody>
                <Form {...pettyCashSettings.form()}>
                    {({ processing, errors }) => (
                        <fieldset
                            disabled={!canChange}
                            className="flex flex-wrap items-end gap-3"
                        >
                            <Field
                                id="petty-cash-max"
                                label="Most one voucher may be"
                                error={errors.petty_cash_max}
                                hint="Blank: no voucher can be recorded until a limit is set."
                                className="max-w-64"
                            >
                                <Input
                                    id="petty-cash-max"
                                    name="petty_cash_max"
                                    inputMode="decimal"
                                    defaultValue={setting.max}
                                    className="text-right tabular-nums"
                                />
                            </Field>
                            {canChange && (
                                <Button type="submit" disabled={processing}>
                                    Save petty cash limit
                                </Button>
                            )}
                        </fieldset>
                    )}
                </Form>
            </PanelBody>
        </Panel>
    );
}

function JournalRules({
    setting,
    canChange,
}: {
    setting: Props['journals'];
    canChange: boolean;
}) {
    const step = useAmountStep();
    const [enabled, setEnabled] = useState(setting.enabled);

    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Journals"
                description="For manual and recurring journals. Journals from invoices, bills, payments, banking and products post as before."
            />
            <PanelBody>
                <Form {...journalSettings.form()}>
                    {({ processing, errors }) => (
                        <fieldset
                            disabled={!canChange}
                            className="flex flex-wrap items-end gap-3"
                        >
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <input
                                    type="hidden"
                                    name="journal_approval"
                                    value="0"
                                />
                                <input
                                    type="checkbox"
                                    name="journal_approval"
                                    value="1"
                                    checked={enabled}
                                    onChange={(event) =>
                                        setEnabled(event.target.checked)
                                    }
                                />
                                Manual journals need a second person's approval
                            </label>
                            {enabled && (
                                <Field
                                    id="journal-threshold"
                                    label="From this amount up"
                                    error={errors.threshold}
                                    hint="Blank: every manual journal"
                                >
                                    <Input
                                        id="journal-threshold"
                                        name="threshold"
                                        type="number"
                                        min="0"
                                        step={step}
                                        defaultValue={setting.threshold}
                                        className="w-40"
                                    />
                                </Field>
                            )}
                            {canChange && (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    disabled={processing}
                                >
                                    Save journal rules
                                </Button>
                            )}
                        </fieldset>
                    )}
                </Form>
            </PanelBody>
        </Panel>
    );
}

function BillRules({
    setting,
    canChange,
}: {
    setting: Props['bills'];
    canChange: boolean;
}) {
    const step = useAmountStep();
    const [enabled, setEnabled] = useState(setting.enabled);

    return (
        <Panel className="mb-3">
            <PanelHeader
                title="Bills"
                description="For supplier bills entered by hand. A bill waiting for approval is not in the books, payables or budgets and cannot be paid. Bills from products are recorded as before."
            />
            <PanelBody>
                <Form {...billSettings.form()}>
                    {({ processing, errors }) => (
                        <fieldset
                            disabled={!canChange}
                            className="flex flex-wrap items-end gap-3"
                        >
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <input
                                    type="hidden"
                                    name="bill_approval"
                                    value="0"
                                />
                                <input
                                    type="checkbox"
                                    name="bill_approval"
                                    value="1"
                                    checked={enabled}
                                    onChange={(event) =>
                                        setEnabled(event.target.checked)
                                    }
                                />
                                Bills need someone else's approval before they
                                are recorded
                            </label>
                            {enabled && (
                                <Field
                                    id="bill-threshold"
                                    label="From this amount up"
                                    error={errors.threshold}
                                    hint="Blank: every bill entered by hand"
                                >
                                    <Input
                                        id="bill-threshold"
                                        name="threshold"
                                        type="number"
                                        min="0"
                                        step={step}
                                        defaultValue={setting.threshold}
                                        className="w-40"
                                    />
                                </Field>
                            )}
                            {canChange && (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    disabled={processing}
                                >
                                    Save bill rules
                                </Button>
                            )}
                        </fieldset>
                    )}
                </Form>
            </PanelBody>
        </Panel>
    );
}

function History({ history }: { history: Props['history'] }) {
    return (
        <Panel>
            <PanelHeader
                title="Changes"
                description="The latest changes to these rules. Each payment request and held journal also keeps the rules that applied when it was raised."
            />
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>When</TableHead>
                        <TableHead>By</TableHead>
                        <TableHead>Rules</TableHead>
                        <TableHead>Before</TableHead>
                        <TableHead>After</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {history.length === 0 && (
                        <TableEmpty colSpan={5}>
                            No changes recorded yet.
                        </TableEmpty>
                    )}
                    {history.map((change) => (
                        <TableRow key={change.id}>
                            <TableCell className="tabular-nums">
                                {new Date(change.at).toLocaleString()}
                            </TableCell>
                            <TableCell>{change.by ?? '—'}</TableCell>
                            <TableCell>{change.rules}</TableCell>
                            <TableCell className="text-muted-foreground">
                                {change.before}
                            </TableCell>
                            <TableCell>{change.after}</TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </Panel>
    );
}

function Rule({
    name,
    checked,
    label,
    hint,
}: {
    name: string;
    checked: boolean;
    label: string;
    hint: string;
}) {
    return (
        <label className="flex items-start gap-2">
            <input type="hidden" name={name} value="0" />
            <input
                type="checkbox"
                name={name}
                value="1"
                defaultChecked={checked}
                className="mt-1"
            />
            <span>
                <span className="font-medium">{label}</span>
                <span className="block text-xs text-muted-foreground">
                    {hint}
                </span>
            </span>
        </label>
    );
}
