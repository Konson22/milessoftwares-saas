import { Form, Head, Link, usePage } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { CurrencySelect } from '@/components/currency-select';
import { Field, Select } from '@/components/field';
import { formatMoney } from '@/lib/money';
import { useMoney } from '@/lib/use-money';
import { show as showDocument } from '@/routes/billing';
import { create as newInvoice } from '@/routes/invoices';
import { print as receiptPrint } from '@/routes/payment-receipts';
import { create as newQuotation } from '@/routes/quotations';
import { show as showSale } from '@/routes/sales';
import { limit } from '@/routes/customers';
import { store as pay } from '@/routes/customers/payments';

type Props = {
    customer: {
        id: string;
        name: string;
        kind: string;
        phone: string | null;
        creditLimitMinor: number;
        balanceMinor: number;
        active: boolean;
        needsReview: boolean;
    };
    canManage: boolean;
    entries: {
        id: string;
        kind: string;
        number: string | null;
        documentId: string | null;
        amountMinor: number;
        currency: string | null;
        at: string;
    }[];
    sales: {
        id: string;
        number: string;
        litres: string;
        totalMinor: number;
        status: string;
    }[];
    methods: { id: string; name: string; kind: string }[];
    openShift: boolean;
    canCollect: boolean;
};

export default function CustomerShow({
    customer,
    entries,
    sales,
    methods,
    openShift,
    canCollect,
    canManage,
}: Props) {
    const money = useMoney();
    const { currency } = usePage().props;

    return (
        <>
            <Head title={customer.name} />
            <PageHeader
                title={customer.name}
                description={`${customer.kind}. Owes ${money(customer.balanceMinor)} of ${money(customer.creditLimitMinor)}.`}
                actions={
                    canCollect ? (
                        <div className="flex gap-2">
                            <Button variant="outline" asChild>
                                <Link
                                    href={newQuotation({
                                        query: { customer: customer.id },
                                    })}
                                >
                                    New quotation
                                </Link>
                            </Button>
                            <Button asChild>
                                <Link
                                    href={newInvoice({
                                        query: { customer: customer.id },
                                    })}
                                >
                                    New invoice
                                </Link>
                            </Button>
                        </div>
                    ) : undefined
                }
            />
            <p className="mb-4 text-sm text-muted-foreground">
                {customer.kind}. Owes {money(customer.balanceMinor)} of a{' '}
                {money(customer.creditLimitMinor)} limit.
            </p>
            {(customer.needsReview || canManage) && (
                <Panel
                    className={
                        customer.needsReview
                            ? 'mb-4 border-amber-300 bg-amber-50'
                            : 'mb-4'
                    }
                >
                    <PanelHeader
                        title={
                            customer.needsReview
                                ? 'Added at the pump'
                                : 'Credit limit'
                        }
                        description={
                            customer.needsReview
                                ? 'An attendant typed this customer in while billing. Their bills go through and are flagged on the shift until you set a credit limit.'
                                : undefined
                        }
                    />
                    {canManage && (
                        <PanelBody>
                            <Form
                                {...limit.form(customer.id)}
                                options={{ preserveScroll: true }}
                                className="flex flex-wrap items-end gap-2"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <Field
                                            id="credit_limit"
                                            label="Credit limit"
                                            error={errors.credit_limit}
                                        >
                                            <Input
                                                id="credit_limit"
                                                name="credit_limit"
                                                inputMode="decimal"
                                                defaultValue={(
                                                    customer.creditLimitMinor /
                                                    100
                                                ).toFixed(2)}
                                                required
                                            />
                                        </Field>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {customer.needsReview
                                                ? 'Set limit and approve'
                                                : 'Save limit'}
                                        </Button>
                                    </>
                                )}
                            </Form>
                        </PanelBody>
                    )}
                </Panel>
            )}
            <Panel className="mb-4">
                <PanelHeader title="Ledger" />
                <PanelBody>
                    <ul className="text-sm">
                        {entries.map((entry) => (
                            <li key={entry.id} className="flex flex-wrap gap-2">
                                <span className="capitalize">{entry.kind}</span>
                                {entry.documentId &&
                                entry.kind !== 'payment' ? (
                                    <Link
                                        href={showDocument(entry.documentId)}
                                        className="underline"
                                    >
                                        {entry.number}
                                    </Link>
                                ) : (
                                    entry.number && <span>{entry.number}</span>
                                )}
                                <span className="tabular-nums">
                                    {entry.currency
                                        ? formatMoney(
                                              entry.amountMinor,
                                              entry.currency,
                                          )
                                        : money(entry.amountMinor)}
                                </span>
                                {entry.kind === 'payment' && (
                                    <a
                                        href={receiptPrint.url(entry.id)}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="underline"
                                    >
                                        Receipt
                                    </a>
                                )}
                            </li>
                        ))}
                    </ul>
                </PanelBody>
            </Panel>
            <Panel className="mb-4">
                <PanelHeader title="Sales at this station" />
                <PanelBody>
                    <ul className="text-sm">
                        {sales.map((sale) => (
                            <li key={sale.id}>
                                <Link
                                    href={showSale(sale.id)}
                                    className="underline"
                                >
                                    {sale.number}
                                </Link>{' '}
                                {sale.litres} L {money(sale.totalMinor)}
                            </li>
                        ))}
                    </ul>
                </PanelBody>
            </Panel>
            {canCollect && (
                <Panel>
                    <PanelHeader
                        title="Collect a payment"
                        description={
                            openShift
                                ? 'Cash needs the open shift.'
                                : 'Open a shift before taking cash.'
                        }
                    />
                    <PanelBody>
                        <Form
                            {...pay.form(customer.id)}
                            className="grid gap-3 md:grid-cols-3"
                        >
                            <Field id="currency" label="Currency">
                                <CurrencySelect
                                    id="currency"
                                    defaultValue={currency}
                                />
                            </Field>
                            <Field id="amount" label="Amount">
                                <Input
                                    id="amount"
                                    name="amount"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                            <Field id="method_id" label="Method">
                                <Select
                                    id="method_id"
                                    name="method_id"
                                    required
                                    placeholder="Method"
                                    options={methods.map((row) => ({
                                        value: row.id,
                                        label: row.name,
                                    }))}
                                />
                            </Field>
                            <Field id="reference" label="Reference">
                                <Input id="reference" name="reference" />
                            </Field>
                            <Button type="submit">Record payment</Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
        </>
    );
}
