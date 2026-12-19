import { Form, Head, Link } from '@inertiajs/react';
import { Banknote, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
import { DocumentsTable } from '@/components/documents-table';
import { Field, Select } from '@/components/field';
import { LinesEditor } from '@/components/lines-editor';
import type {
    AccountOption,
    DimensionOptions,
} from '@/components/lines-editor';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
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
import { useCan } from '@/lib/access';
import { sourceLabel, useAmountStep, useMoney } from '@/lib/format';
import { create as newBill, show as showBill } from '@/routes/bills';
import { show as showJournal } from '@/routes/journals';
import { create as pay } from '@/routes/payment-requests';
import { apply as applyCredit } from '@/routes/supplier-credits';
import { apply as applyPayment } from '@/routes/supplier-payments';
import { statement, update } from '@/routes/suppliers';
import { store as storeDebitNote } from '@/routes/suppliers/debit-notes';

type OpenBill = { id: string; number: string; outstandingMinor: number };

type Props = {
    supplier: {
        id: string;
        name: string;
        email: string | null;
        phone: string | null;
        paymentTermsDays: number | null;
        bank: string | null;
        accountName: string | null;
        accountNumber: string | null;
        withholdingRateId: string | null;
        source: string | null;
        outstandingMinor: number;
    };
    openBills: OpenBill[];
    accounts: AccountOption[];
    dimensions: DimensionOptions;
    today: string;
    withholdingRates: { id: string; label: string }[];
    bills: {
        id: string;
        number: string;
        source: string;
        billDate: string;
        dueOn: string | null;
        totalMinor: number;
        outstandingMinor: number;
        status: string;
    }[];
    payments: {
        id: string;
        number: string;
        paidOn: string;
        amountMinor: number;
        account: string | null;
        reference: string | null;
        journalId: string;
        onAccountMinor: number;
    }[];
    credits: {
        id: string;
        number: string;
        creditedOn: string;
        billId: string | null;
        billNumber: string | null;
        totalMinor: number;
        unappliedMinor: number;
        reason: string;
        journalId: string | null;
    }[];
};

/**
 * One supplier: bills, payments, credits and what is owed.
 */
export default function ShowSupplier({
    supplier,
    bills,
    payments,
    credits,
    openBills,
    accounts,
    dimensions,
    today,
    withholdingRates,
}: Props) {
    const can = useCan();
    const money = useMoney();
    const canManage = can('finance.bills.manage');
    // Paying is a separate duty: a payment request, approved and disbursed.
    const canPay = can('finance.payments.prepare');
    const [editing, setEditing] = useState(false);
    const [debiting, setDebiting] = useState(false);

    return (
        <>
            <Head title={supplier.name} />
            <PageHeader
                title={supplier.name}
                badges={
                    supplier.source && (
                        <StatusBadge tone="info">
                            From {sourceLabel(supplier.source)}
                        </StatusBadge>
                    )
                }
                description={`Owed: ${money(supplier.outstandingMinor)}${supplier.paymentTermsDays !== null ? ` · Pays in ${supplier.paymentTermsDays} days` : ''}${supplier.phone ? ` · ${supplier.phone}` : ''}${supplier.email ? ` · ${supplier.email}` : ''}`}
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link href={statement(supplier.id)}>Statement</Link>
                        </Button>
                        {canManage && (
                            <Button
                                variant="outline"
                                onClick={() => setDebiting((value) => !value)}
                            >
                                Debit note
                            </Button>
                        )}
                        {(canManage || canPay) && (
                            <>
                                {canManage && (
                                    <>
                                        <Button
                                            variant="outline"
                                            onClick={() =>
                                                setEditing((value) => !value)
                                            }
                                        >
                                            <Pencil
                                                className="size-4"
                                                aria-hidden
                                            />
                                            Edit
                                        </Button>
                                        <Button variant="outline" asChild>
                                            <Link
                                                href={newBill({
                                                    query: {
                                                        supplier: supplier.id,
                                                    },
                                                })}
                                            >
                                                <Plus
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                                New bill
                                            </Link>
                                        </Button>
                                    </>
                                )}
                                {canPay && (
                                    <Button asChild>
                                        <Link
                                            href={pay({
                                                query: {
                                                    kind: 'supplier',
                                                    supplier: supplier.id,
                                                },
                                            })}
                                        >
                                            <Banknote
                                                className="size-4"
                                                aria-hidden
                                            />
                                            Request payment
                                        </Link>
                                    </Button>
                                )}
                            </>
                        )}
                    </>
                }
            />

            {debiting && (
                <Panel className="mb-3">
                    <PanelHeader
                        title="Debit note"
                        description="What you claim back from the supplier (returns, overcharges): taken off a bill, or left on account. It is booked against the accounts you choose."
                    />
                    <PanelBody>
                        <Form
                            {...storeDebitNote.form(supplier.id)}
                            onSuccess={() => setDebiting(false)}
                            className="grid gap-3"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <LinesEditor
                                        accounts={accounts}
                                        mode="amount"
                                        errors={errors}
                                        dimensions={dimensions}
                                    />
                                    <div className="grid gap-3 sm:grid-cols-4">
                                        <Field
                                            id="dn-date"
                                            label="Date"
                                            error={errors.credited_on}
                                        >
                                            <Input
                                                id="dn-date"
                                                name="credited_on"
                                                type="date"
                                                required
                                                defaultValue={today}
                                            />
                                        </Field>
                                        <Field
                                            id="dn-bill"
                                            label="Take off bill"
                                            error={errors.bill_id}
                                        >
                                            <Select
                                                id="dn-bill"
                                                name="bill_id"
                                                defaultValue=""
                                            >
                                                <option value="">
                                                    None: leave on account
                                                </option>
                                                {openBills.map((bill) => (
                                                    <option
                                                        key={bill.id}
                                                        value={bill.id}
                                                    >
                                                        {bill.number} (
                                                        {money(
                                                            bill.outstandingMinor,
                                                        )}
                                                        )
                                                    </option>
                                                ))}
                                            </Select>
                                        </Field>
                                        <Field
                                            id="dn-reason"
                                            label="Reason"
                                            error={
                                                errors.reason ?? errors.lines
                                            }
                                            className="sm:col-span-2"
                                        >
                                            <Input
                                                id="dn-reason"
                                                name="reason"
                                                required
                                                maxLength={255}
                                            />
                                        </Field>
                                    </div>
                                    <div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Record debit note
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}

            {editing && (
                <Panel className="mb-3">
                    <PanelHeader title="Edit supplier" />
                    <PanelBody>
                        <Form
                            {...update.form(supplier.id)}
                            onSuccess={() => setEditing(false)}
                            className="grid gap-3 sm:grid-cols-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <Field
                                        id="name"
                                        label="Name"
                                        error={errors.name}
                                        className="sm:col-span-2"
                                    >
                                        <Input
                                            id="name"
                                            name="name"
                                            defaultValue={supplier.name}
                                            required
                                        />
                                    </Field>
                                    <Field
                                        id="email"
                                        label="Email"
                                        error={errors.email}
                                    >
                                        <Input
                                            id="email"
                                            name="email"
                                            type="email"
                                            defaultValue={supplier.email ?? ''}
                                        />
                                    </Field>
                                    <Field
                                        id="phone"
                                        label="Phone"
                                        error={errors.phone}
                                    >
                                        <Input
                                            id="phone"
                                            name="phone"
                                            defaultValue={supplier.phone ?? ''}
                                        />
                                    </Field>
                                    <Field
                                        id="payment_terms_days"
                                        label="Payment terms (days)"
                                        error={errors.payment_terms_days}
                                    >
                                        <Input
                                            id="payment_terms_days"
                                            name="payment_terms_days"
                                            type="number"
                                            min="0"
                                            max="365"
                                            defaultValue={
                                                supplier.paymentTermsDays ?? ''
                                            }
                                        />
                                    </Field>
                                    <Field
                                        id="bank"
                                        label="Bank"
                                        error={errors.bank}
                                    >
                                        <Input
                                            id="bank"
                                            name="bank"
                                            defaultValue={supplier.bank ?? ''}
                                        />
                                    </Field>
                                    <Field
                                        id="account_name"
                                        label="Account name"
                                        error={errors.account_name}
                                    >
                                        <Input
                                            id="account_name"
                                            name="account_name"
                                            defaultValue={
                                                supplier.accountName ?? ''
                                            }
                                        />
                                    </Field>
                                    <Field
                                        id="account_number"
                                        label="Account number"
                                        hint={
                                            supplier.accountNumber
                                                ? `On file: ${supplier.accountNumber}. Leave blank to keep it.`
                                                : undefined
                                        }
                                        error={errors.account_number}
                                    >
                                        <Input
                                            id="account_number"
                                            name="account_number"
                                            autoComplete="off"
                                        />
                                    </Field>
                                    {withholdingRates.length > 0 && (
                                        <Field
                                            id="withholding_rate_id"
                                            label="Usual withholding"
                                            error={errors.withholding_rate_id}
                                        >
                                            <Select
                                                id="withholding_rate_id"
                                                name="withholding_rate_id"
                                                defaultValue={
                                                    supplier.withholdingRateId ??
                                                    ''
                                                }
                                            >
                                                <option value="">None</option>
                                                {withholdingRates.map(
                                                    (rate) => (
                                                        <option
                                                            key={rate.id}
                                                            value={rate.id}
                                                        >
                                                            {rate.label}
                                                        </option>
                                                    ),
                                                )}
                                            </Select>
                                        </Field>
                                    )}
                                    <div className="sm:col-span-4">
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Save
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}

            <Panel className="mb-3">
                <PanelHeader title="Bills" />
                <DocumentsTable
                    rows={bills.map((bill) => ({
                        ...bill,
                        party: supplier.name,
                        date: bill.billDate,
                    }))}
                    partyLabel="Supplier"
                    href={(id) => showBill(id)}
                    empty="No bills from this supplier."
                    showParty={false}
                />
            </Panel>

            <Panel>
                <PanelHeader title="Payments" />
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Number</TableHead>
                            <TableHead>Date</TableHead>
                            <TableHead>Paid from</TableHead>
                            <TableHead>Reference</TableHead>
                            <TableHead className="text-right">Amount</TableHead>
                            <TableHead className="text-right">
                                On account
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {payments.length === 0 && (
                            <TableEmpty colSpan={6}>
                                No payments yet.
                            </TableEmpty>
                        )}
                        {payments.map((payment) => (
                            <TableRow key={payment.id}>
                                <TableCell className="font-mono text-xs">
                                    <Link
                                        href={showJournal(payment.journalId)}
                                        className="text-primary hover:underline"
                                    >
                                        {payment.number}
                                    </Link>
                                </TableCell>
                                <TableCell className="tabular-nums">
                                    {payment.paidOn}
                                </TableCell>
                                <TableCell>{payment.account}</TableCell>
                                <TableCell className="text-muted-foreground">
                                    {payment.reference ?? '—'}
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount minor={payment.amountMinor} />
                                </TableCell>
                                <TableCell className="text-right">
                                    <Amount
                                        minor={payment.onAccountMinor}
                                        blankZero
                                    />
                                    {canManage &&
                                        payment.onAccountMinor > 0 &&
                                        openBills.length > 0 && (
                                            <ApplyForm
                                                form={applyPayment.form(
                                                    payment.id,
                                                )}
                                                bills={openBills}
                                            />
                                        )}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Panel>

            {credits.length > 0 && (
                <Panel className="mt-3">
                    <PanelHeader
                        title="Credits and debit notes"
                        description="Goods returned or amounts claimed back: taken off a bill; any rest stays on account until set against another."
                    />
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Number</TableHead>
                                <TableHead>Date</TableHead>
                                <TableHead>Bill</TableHead>
                                <TableHead>Reason</TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                                <TableHead className="text-right">
                                    On account
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {credits.map((credit) => (
                                <TableRow key={credit.id}>
                                    <TableCell className="font-mono text-xs">
                                        {credit.journalId ? (
                                            <Link
                                                href={showJournal(
                                                    credit.journalId,
                                                )}
                                                className="text-primary hover:underline"
                                            >
                                                {credit.number}
                                            </Link>
                                        ) : (
                                            credit.number
                                        )}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {credit.creditedOn}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {credit.billId ? (
                                            <Link
                                                href={showBill(credit.billId)}
                                                className="hover:underline"
                                            >
                                                {credit.billNumber}
                                            </Link>
                                        ) : (
                                            '—'
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {credit.reason}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={credit.totalMinor} />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount
                                            minor={credit.unappliedMinor}
                                            blankZero
                                        />
                                        {canManage &&
                                            credit.unappliedMinor > 0 &&
                                            openBills.length > 0 && (
                                                <ApplyForm
                                                    form={applyCredit.form(
                                                        credit.id,
                                                    )}
                                                    bills={openBills}
                                                />
                                            )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Panel>
            )}
        </>
    );
}

/** Sets an amount on account against one of the supplier's open bills. */
function ApplyForm({
    form,
    bills,
}: {
    form: { action: string; method: 'post' };
    bills: OpenBill[];
}) {
    const step = useAmountStep(null);

    return (
        <Form
            {...form}
            className="mt-1 flex flex-wrap items-start justify-end gap-1 print:hidden"
        >
            {({ errors, processing }) => (
                <>
                    <Select
                        name="bill_id"
                        aria-label="Bill"
                        required
                        defaultValue=""
                        className="h-8 w-36"
                    >
                        <option value="">Bill…</option>
                        {bills.map((bill) => (
                            <option key={bill.id} value={bill.id}>
                                {bill.number}
                            </option>
                        ))}
                    </Select>
                    <Input
                        name="amount"
                        type="number"
                        min="0"
                        step={step}
                        required
                        aria-label="Amount"
                        className="h-8 w-24"
                    />
                    <Button size="sm" variant="outline" disabled={processing}>
                        Set against
                    </Button>
                    {(errors.amount ?? errors.bill_id) && (
                        <p className="w-full text-right text-xs text-destructive">
                            {errors.amount ?? errors.bill_id}
                        </p>
                    )}
                </>
            )}
        </Form>
    );
}
