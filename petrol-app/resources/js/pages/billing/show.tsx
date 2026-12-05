import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { Download, ImageUp, Pencil, Printer } from 'lucide-react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { ModalButton, useConfirm } from '@/components/dialogs';
import { Field, Select } from '@/components/field';
import {
    Letterhead,
    LetterheadFooter,
    type LetterheadData,
} from '@/components/letterhead';
import { formatMoney } from '@/lib/money';
import {
    convert,
    decline,
    edit,
    issue,
    pdf,
    print,
    send,
    show,
    voidMethod,
} from '@/routes/billing';
import { store as pay } from '@/routes/billing/payments';
import { show as customerPage } from '@/routes/customers';
import { index as invoices } from '@/routes/invoices';
import {
    pdf as receiptPdf,
    print as receiptPrint,
} from '@/routes/payment-receipts';
import { index as quotations } from '@/routes/quotations';
import { index as settingsPage } from '@/routes/settings';
import {
    DocumentStatus,
    methodLabel,
    shortDate,
    type BillingRow,
    type ReceiptRow,
} from './shared';

type Props = {
    document: BillingRow & {
        subtotalMinor: number;
        taxMinor: number;
        taxPercent: number;
        notes: string | null;
        reference: string | null;
        validUntil: string | null;
        voidReason: string | null;
        customer: { id: string; name: string; phone: string | null };
        lines: {
            id: string;
            description: string;
            unit: string | null;
            quantity: string;
            unitPriceMinor: number;
            amountMinor: number;
        }[];
        payments: ReceiptRow[];
        quotation: { id: string; number: string } | null;
        invoice: { id: string; number: string } | null;
    };
    methods: { id: string; name: string; kind: string }[];
    openShift: boolean;
    canManage: boolean;
    letterhead: LetterheadData;
    canBrand: boolean;
};

export default function BillingShow({
    document: doc,
    methods,
    openShift,
    canManage,
    letterhead,
    canBrand,
}: Props) {
    const { errors } = usePage().props as { errors: Record<string, string> };
    const confirm = useConfirm();
    const isInvoice = doc.type === 'invoice';
    const money = (minor: number) => formatMoney(minor, doc.currency);
    const post = (url: string) =>
        router.post(url, {}, { preserveScroll: true });

    const quoteOpen = !isInvoice && ['draft', 'sent'].includes(doc.status);
    const payable = isInvoice && ['issued', 'partly_paid'].includes(doc.status);
    const voidable =
        isInvoice &&
        (doc.status === 'draft' ||
            (doc.status === 'issued' && doc.paidMinor === 0));

    return (
        <>
            <Head
                title={`${isInvoice ? 'Invoice' : 'Quotation'} ${doc.number}`}
            />
            <PageHeader
                title={`${isInvoice ? 'Invoice' : 'Quotation'} ${doc.number}`}
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" asChild>
                            <a
                                href={print.url(doc.id)}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <Printer className="size-4" aria-hidden />
                                Print
                            </a>
                        </Button>
                        <Button variant="outline" asChild>
                            <a href={pdf.url(doc.id)}>
                                <Download className="size-4" aria-hidden />
                                PDF
                            </a>
                        </Button>
                        {canBrand && (
                            <Button variant="outline" asChild>
                                <a
                                    href={settingsPage.url({
                                        query: { section: 'documents' },
                                    })}
                                >
                                    <ImageUp className="size-4" aria-hidden />
                                    {letterhead.logo
                                        ? 'Change logo'
                                        : 'Upload logo'}
                                </a>
                            </Button>
                        )}
                        {canManage && doc.editable && (
                            <Button variant="outline" asChild>
                                <Link href={edit(doc.id)}>
                                    <Pencil className="size-4" aria-hidden />
                                    Edit
                                </Link>
                            </Button>
                        )}
                    </div>
                }
            />

            <div className="mb-4 flex flex-wrap items-center gap-2 text-sm">
                <DocumentStatus status={doc.status} overdue={doc.overdue} />
                <Link
                    href={customerPage(doc.customer.id)}
                    className="font-medium underline-offset-2 hover:underline"
                >
                    {doc.customer.name}
                </Link>
                {doc.customer.phone && (
                    <span className="text-muted-foreground">
                        {doc.customer.phone}
                    </span>
                )}
                <span className="text-muted-foreground">
                    · {shortDate(doc.issueDate)}
                </span>
            </div>

            {errors.document && (
                <p className="mb-3 border border-red-200 bg-red-50 p-2 text-sm text-red-700">
                    {errors.document}
                </p>
            )}

            {canManage &&
                (quoteOpen ||
                    (isInvoice && doc.status === 'draft') ||
                    voidable) && (
                    <div className="mb-4 flex flex-wrap items-center gap-2 border bg-card p-3">
                        {!isInvoice && doc.status === 'draft' && (
                            <Button
                                variant="outline"
                                onClick={() => post(send.url(doc.id))}
                            >
                                Mark as sent
                            </Button>
                        )}
                        {quoteOpen && (
                            <>
                                <Button
                                    onClick={() => post(convert.url(doc.id))}
                                >
                                    Accepted: make invoice
                                </Button>
                                <ModalButton
                                    label="Declined"
                                    title={`Quotation ${doc.number} declined`}
                                    variant="outline"
                                    size="default"
                                    maxWidth="md"
                                >
                                    {(close) => (
                                        <ReasonForm
                                            action={decline.form(doc.id)}
                                            label="Why did the customer decline? (optional)"
                                            button="Mark declined"
                                            required={false}
                                            onDone={close}
                                        />
                                    )}
                                </ModalButton>
                            </>
                        )}
                        {isInvoice && doc.status === 'draft' && (
                            <Button
                                onClick={async () => {
                                    const ok = await confirm({
                                        title: `Issue invoice ${doc.number}?`,
                                        message: `${money(doc.totalMinor)} is added to what ${doc.customer.name} owes. After this the invoice can no longer be edited, only voided while nothing is paid.`,
                                        confirmLabel: 'Issue invoice',
                                    });
                                    if (ok) {
                                        post(issue.url(doc.id));
                                    }
                                }}
                            >
                                Issue invoice
                            </Button>
                        )}
                        {voidable && (
                            <ModalButton
                                label="Void"
                                title={`Void invoice ${doc.number}`}
                                variant="destructive"
                                size="default"
                                maxWidth="md"
                            >
                                {(close) => (
                                    <ReasonForm
                                        action={voidMethod.form(doc.id)}
                                        label="Why is this invoice voided?"
                                        button="Void invoice"
                                        hint={
                                            doc.status === 'issued'
                                                ? `${money(doc.totalMinor)} is taken off ${doc.customer.name}’s account. The number stays, marked void.`
                                                : 'The draft keeps its number, marked void.'
                                        }
                                        required
                                        destructive
                                        onDone={close}
                                    />
                                )}
                            </ModalButton>
                        )}
                        <p className="text-xs text-muted-foreground">
                            {isInvoice && doc.status === 'draft'
                                ? 'Issuing adds the total to what the customer owes.'
                                : quoteOpen
                                  ? 'Accepting drafts an invoice with these lines.'
                                  : 'Voiding takes the charge off the customer’s account.'}
                        </p>
                    </div>
                )}

            {/* The document as it prints: same letterhead, lines and totals. */}
            <article className="mx-auto w-full max-w-[210mm] border bg-white p-6 text-sm text-slate-800 shadow-[6px_6px_0_0_var(--border)] sm:p-10">
                <Letterhead
                    data={letterhead}
                    title={isInvoice ? 'Invoice' : 'Quotation'}
                    number={doc.number}
                    facts={[
                        ['Date', shortDate(doc.issueDate)],
                        ...(isInvoice && doc.dueDate
                            ? ([['Due', shortDate(doc.dueDate)]] as [
                                  string,
                                  string,
                              ][])
                            : []),
                        ...(!isInvoice && doc.validUntil
                            ? ([['Valid until', shortDate(doc.validUntil)]] as [
                                  string,
                                  string,
                              ][])
                            : []),
                        ...(doc.reference
                            ? ([['Reference', doc.reference]] as [
                                  string,
                                  string,
                              ][])
                            : []),
                        ['Currency', doc.currency],
                    ]}
                />

                <div className="mt-4">
                    <p className="text-[10px] tracking-widest text-muted-foreground uppercase">
                        {isInvoice ? 'Bill to' : 'Prepared for'}
                    </p>
                    <Link
                        href={customerPage(doc.customer.id)}
                        className="text-base font-bold underline-offset-2 hover:underline"
                    >
                        {doc.customer.name}
                    </Link>
                    {doc.customer.phone && (
                        <p className="text-muted-foreground">
                            {doc.customer.phone}
                        </p>
                    )}
                </div>

                <div className="mt-5 overflow-x-auto">
                    <table className="w-full">
                        <thead>
                            <tr className="bg-[#0f2a4a] text-left text-[11px] tracking-wide text-white uppercase">
                                <th className="w-10 px-2 py-2 font-semibold">
                                    #
                                </th>
                                <th className="px-2 py-2 font-semibold">
                                    Description
                                </th>
                                <th className="px-2 py-2 text-right font-semibold">
                                    Qty
                                </th>
                                <th className="px-2 py-2 text-right font-semibold">
                                    Unit price
                                </th>
                                <th className="px-2 py-2 text-right font-semibold">
                                    Amount
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {doc.lines.map((line, index) => (
                                <tr
                                    key={line.id}
                                    className="border-b border-slate-200"
                                >
                                    <td className="px-2 py-2 align-top">
                                        {index + 1}
                                    </td>
                                    <td className="px-2 py-2 align-top">
                                        {line.description}
                                    </td>
                                    <td className="px-2 py-2 text-right align-top whitespace-nowrap tabular-nums">
                                        {line.quantity}
                                        {line.unit ? ` ${line.unit}` : ''}
                                    </td>
                                    <td className="px-2 py-2 text-right align-top whitespace-nowrap tabular-nums">
                                        {money(line.unitPriceMinor)}
                                    </td>
                                    <td className="px-2 py-2 text-right align-top whitespace-nowrap tabular-nums">
                                        {money(line.amountMinor)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <dl className="mt-3 ml-auto grid max-w-xs gap-1">
                    <Total label="Subtotal" value={money(doc.subtotalMinor)} />
                    {doc.taxMinor > 0 && (
                        <Total
                            label={`Tax (${doc.taxPercent}%)`}
                            value={money(doc.taxMinor)}
                        />
                    )}
                    <Total label="Total" value={money(doc.totalMinor)} strong />
                    {isInvoice && doc.paidMinor > 0 && (
                        <Total label="Paid" value={money(doc.paidMinor)} />
                    )}
                    {payable && (
                        <Total
                            label="Balance due"
                            value={money(doc.balanceMinor)}
                            strong
                        />
                    )}
                </dl>

                {doc.notes && (
                    <p className="mt-5 border border-slate-200 bg-slate-50 p-3 whitespace-pre-line">
                        {doc.notes}
                    </p>
                )}
                {doc.voidReason && (
                    <p className="mt-3 text-red-700">
                        Voided: {doc.voidReason}
                    </p>
                )}
                <LetterheadFooter data={letterhead} />
            </article>

            <div className="mx-auto mt-3 flex w-full max-w-[210mm] flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
                {doc.quotation && (
                    <span>
                        From quotation{' '}
                        <Link
                            href={show(doc.quotation.id)}
                            className="underline"
                        >
                            {doc.quotation.number}
                        </Link>
                    </span>
                )}
                {doc.invoice && (
                    <span>
                        Invoiced as{' '}
                        <Link href={show(doc.invoice.id)} className="underline">
                            {doc.invoice.number}
                        </Link>
                    </span>
                )}
                {!letterhead.logo && !canBrand && (
                    <span>
                        No logo yet: the owner adds it in Settings → Logo &
                        letterhead.
                    </span>
                )}
                <Link
                    href={isInvoice ? invoices() : quotations()}
                    className="underline"
                >
                    All {isInvoice ? 'invoices' : 'quotations'}
                </Link>
            </div>

            {isInvoice && (doc.payments.length > 0 || payable) && (
                <div className="mt-4 grid gap-4 lg:grid-cols-3">
                    <Panel className="lg:col-span-2">
                        <PanelHeader title="Payments and receipts" />
                        <PanelBody className="p-0">
                            {doc.payments.length === 0 ? (
                                <p className="p-3 text-sm text-muted-foreground">
                                    Nothing paid yet.
                                </p>
                            ) : (
                                <table className="w-full text-sm">
                                    <tbody>
                                        {doc.payments.map((payment) => (
                                            <tr
                                                key={payment.id}
                                                className="border-b last:border-0"
                                            >
                                                <td className="px-3 py-2 font-medium">
                                                    {payment.number}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {shortDate(payment.at)}
                                                </td>
                                                <td className="px-3 py-2 capitalize">
                                                    {methodLabel(
                                                        payment.method,
                                                    )}
                                                </td>
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {formatMoney(
                                                        payment.amountMinor,
                                                        payment.currency,
                                                    )}
                                                </td>
                                                <td className="px-3 py-2 text-right whitespace-nowrap">
                                                    <a
                                                        href={receiptPrint.url(
                                                            payment.id,
                                                        )}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="mr-3 underline"
                                                    >
                                                        Print
                                                    </a>
                                                    <a
                                                        href={receiptPdf.url(
                                                            payment.id,
                                                        )}
                                                        className="underline"
                                                    >
                                                        PDF
                                                    </a>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            )}
                        </PanelBody>
                    </Panel>

                    {canManage && payable && (
                        <Panel>
                            <PanelHeader
                                title="Record a payment"
                                description={
                                    openShift
                                        ? `In ${doc.currency}. Cash goes into the open shift.`
                                        : `In ${doc.currency}. Open a shift before taking cash.`
                                }
                            />
                            <PanelBody>
                                <Form
                                    {...pay.form(doc.id)}
                                    options={{ preserveScroll: true }}
                                    resetOnSuccess
                                    className="grid gap-3"
                                >
                                    {({ errors: formErrors, processing }) => (
                                        <>
                                            <Field
                                                id="amount"
                                                label="Amount"
                                                error={formErrors.amount}
                                            >
                                                <Input
                                                    id="amount"
                                                    name="amount"
                                                    inputMode="decimal"
                                                    required
                                                    defaultValue={(
                                                        doc.balanceMinor / 100
                                                    ).toFixed(2)}
                                                />
                                            </Field>
                                            <Field
                                                id="method_id"
                                                label="Method"
                                                error={formErrors.method_id}
                                            >
                                                <Select
                                                    id="method_id"
                                                    name="method_id"
                                                    required
                                                    placeholder="Method"
                                                    options={methods.map(
                                                        (row) => ({
                                                            value: row.id,
                                                            label: row.name,
                                                        }),
                                                    )}
                                                />
                                            </Field>
                                            <Field
                                                id="reference"
                                                label="Reference"
                                                hint="Bank or mobile money reference."
                                            >
                                                <Input
                                                    id="reference"
                                                    name="reference"
                                                />
                                            </Field>
                                            <Button
                                                type="submit"
                                                disabled={processing}
                                            >
                                                Record payment
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </PanelBody>
                        </Panel>
                    )}
                </div>
            )}
        </>
    );
}

function ReasonForm({
    action,
    label,
    button,
    hint,
    required,
    destructive = false,
    onDone,
}: {
    action: { action: string; method: 'post' };
    label: string;
    button: string;
    hint?: string;
    required: boolean;
    destructive?: boolean;
    onDone: () => void;
}) {
    return (
        <Form
            {...action}
            options={{ preserveScroll: true }}
            onSuccess={onDone}
            className="grid gap-4"
        >
            {({ errors, processing }) => (
                <>
                    <Field
                        id="reason"
                        label={label}
                        hint={hint}
                        error={errors.reason}
                    >
                        <Input
                            id="reason"
                            name="reason"
                            required={required}
                            autoFocus
                        />
                    </Field>
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onDone}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant={destructive ? 'destructive' : 'default'}
                            disabled={processing}
                        >
                            {button}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

function Total({
    label,
    value,
    strong = false,
}: {
    label: string;
    value: string;
    strong?: boolean;
}) {
    return (
        <div
            className={
                strong
                    ? 'flex justify-between border-t pt-1 font-semibold'
                    : 'flex justify-between'
            }
        >
            <dt className={strong ? '' : 'text-muted-foreground'}>{label}</dt>
            <dd className="tabular-nums">{value}</dd>
        </div>
    );
}
