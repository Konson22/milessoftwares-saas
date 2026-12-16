import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/page-header';
import { Panel } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Combobox, type ComboOption } from '@/components/combobox';
import { Field, Select } from '@/components/field';
import { FormActions, FormSection } from '@/components/form-section';
import { formatMoney } from '@/lib/money';
import { show, update } from '@/routes/billing';
import { index as invoices, store as storeInvoice } from '@/routes/invoices';
import {
    index as quotations,
    store as storeQuotation,
} from '@/routes/quotations';

type Line = {
    description: string;
    unit: string;
    quantity: string;
    unit_price: string;
};

type Item = {
    label: string;
    unit: string;
    priceMinor: number;
    currency: string;
    kind: 'fuel' | 'service' | 'item';
};

const KIND_LABEL: Record<Item['kind'], string> = {
    fuel: 'Fuel',
    service: 'Service',
    item: 'Item',
};

type Props = {
    type: 'quotation' | 'invoice';
    document: { id: string; number: string } | null;
    defaults: {
        customer_id: string;
        currency: string;
        issue_date: string;
        due_date: string | null;
        valid_until: string | null;
        tax_percent?: string;
        reference?: string;
        notes?: string;
        lines?: Line[];
    };
    customers: { id: string; name: string; phone: string | null }[];
    currencies: { code: string; name: string }[];
    items: Item[];
};

const blank = (): Line => ({
    description: '',
    unit: '',
    quantity: '1',
    unit_price: '',
});

/** Decimal arithmetic in thousandths/cents, like the server. */
function lineMinor(line: Line): number {
    const qty = Number(line.quantity);
    const price = Number(line.unit_price);
    if (!Number.isFinite(qty) || !Number.isFinite(price)) {
        return 0;
    }

    return Math.round(
        (Math.round(qty * 1000) * Math.round(price * 100)) / 1000,
    );
}

export default function BillingForm({
    type,
    document,
    defaults,
    customers,
    currencies,
    items,
}: Props) {
    const isInvoice = type === 'invoice';
    const noun = isInvoice ? 'invoice' : 'quotation';
    const form = useForm({
        customer_id: defaults.customer_id,
        customer_name: '',
        currency: defaults.currency,
        issue_date: defaults.issue_date,
        due_date: defaults.due_date ?? '',
        valid_until: defaults.valid_until ?? '',
        tax_percent: defaults.tax_percent ?? '',
        reference: defaults.reference ?? '',
        notes: defaults.notes ?? '',
        lines:
            defaults.lines && defaults.lines.length > 0
                ? defaults.lines
                : [blank()],
    });
    const { data, setData, errors, processing } = form;
    const [customerText, setCustomerText] = useState(
        () =>
            customers.find((customer) => customer.id === defaults.customer_id)
                ?.name ?? '',
    );
    const customerOptions: ComboOption[] = useMemo(
        () =>
            customers.map((customer) => ({
                value: customer.id,
                label: customer.name,
                hint: customer.phone ?? undefined,
            })),
        [customers],
    );
    const itemOptions: ComboOption[] = useMemo(
        () =>
            items.map((item) => ({
                value: `${item.kind}:${item.label}`,
                label: item.label,
                hint: KIND_LABEL[item.kind],
                meta: formatMoney(item.priceMinor, item.currency),
            })),
        [items],
    );

    /** Typing: an exact name selects that customer, anything else is a new one. */
    const typeCustomer = (text: string) => {
        setCustomerText(text);
        const same = customers.find(
            (customer) =>
                customer.name.trim().toLowerCase() ===
                text.trim().toLowerCase(),
        );
        setData((current) => ({
            ...current,
            customer_id: same?.id ?? '',
            customer_name: same ? '' : text.trim(),
        }));
    };
    const error = (key: string) =>
        (errors as Record<string, string | undefined>)[key];

    const setLine = (index: number, change: Partial<Line>) =>
        setData(
            'lines',
            data.lines.map((line, i) =>
                i === index ? { ...line, ...change } : line,
            ),
        );

    const pick = (index: number, label: string, value?: string) => {
        const item = items.find((row) =>
            value
                ? `${row.kind}:${row.label}` === value
                : row.label.toLowerCase() === label.trim().toLowerCase(),
        );
        if (!item) {
            setLine(index, { description: label });

            return;
        }
        setLine(index, {
            description: item.label,
            unit: item.unit,
            unit_price:
                item.currency === data.currency
                    ? (item.priceMinor / 100).toFixed(2)
                    : data.lines[index].unit_price,
        });
    };

    const subtotal = data.lines.reduce((sum, line) => sum + lineMinor(line), 0);
    const taxBps = Math.round(Number(data.tax_percent || 0) * 100);
    const tax = Math.round((subtotal * taxBps) / 10000);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const payload = (current: typeof data) => ({
            ...current,
            due_date: isInvoice ? current.due_date || null : undefined,
            valid_until: isInvoice ? undefined : current.valid_until || null,
        });
        form.transform(payload);
        if (document) {
            form.put(update.url(document.id));
        } else {
            form.post(isInvoice ? storeInvoice.url() : storeQuotation.url());
        }
    };

    const title = document
        ? `Edit ${noun} ${document.number}`
        : isInvoice
          ? 'New invoice'
          : 'New quotation';

    return (
        <>
            <Head title={title} />
            <PageHeader
                title={title}
                description={
                    isInvoice
                        ? 'Saved as a draft. Nothing reaches the customer’s account until you issue it.'
                        : 'A price offer. It changes no balance.'
                }
            />
            <form onSubmit={submit}>
                <Panel className="overflow-visible">
                    <FormSection
                        title="Customer and dates"
                        description="Pick a customer or type a new name; it is added when you save."
                        className="sm:grid-cols-2 xl:grid-cols-3"
                    >
                        <Field
                            id="customer_id"
                            label="Customer"
                            error={error('customer_id')}
                            required
                            className="sm:col-span-2"
                        >
                            <Combobox
                                id="customer_id"
                                text={customerText}
                                onTextChange={typeCustomer}
                                selected={data.customer_id}
                                options={customerOptions}
                                invalid={Boolean(error('customer_id'))}
                                placeholder="Search customers or type a new name"
                                onPick={(option) => {
                                    setCustomerText(option.label);
                                    setData((current) => ({
                                        ...current,
                                        customer_id: option.value,
                                        customer_name: '',
                                    }));
                                }}
                                onCreate={(text) => typeCustomer(text)}
                                createLabel={(text) => (
                                    <span>Add new customer “{text}”</span>
                                )}
                                emptyText="No customers yet: type a name."
                            />
                            {!data.customer_id && data.customer_name && (
                                <p className="text-xs text-muted-foreground">
                                    New customer “{data.customer_name}” is added
                                    when you save. Complete their details later
                                    under Customers.
                                </p>
                            )}
                        </Field>
                        <Field
                            id="currency"
                            label="Currency"
                            error={error('currency')}
                        >
                            <Select
                                id="currency"
                                value={data.currency}
                                onChange={(event) =>
                                    setData('currency', event.target.value)
                                }
                                options={currencies.map((currency) => ({
                                    value: currency.code,
                                    label: `${currency.code} · ${currency.name}`,
                                }))}
                            />
                        </Field>
                        <Field
                            id="issue_date"
                            label="Date"
                            error={error('issue_date')}
                            required
                        >
                            <Input
                                id="issue_date"
                                type="date"
                                required
                                value={data.issue_date}
                                onChange={(event) =>
                                    setData('issue_date', event.target.value)
                                }
                            />
                        </Field>
                        {isInvoice ? (
                            <Field
                                id="due_date"
                                label="Due date"
                                error={error('due_date')}
                            >
                                <Input
                                    id="due_date"
                                    type="date"
                                    value={data.due_date}
                                    onChange={(event) =>
                                        setData('due_date', event.target.value)
                                    }
                                />
                            </Field>
                        ) : (
                            <Field
                                id="valid_until"
                                label="Valid until"
                                error={error('valid_until')}
                            >
                                <Input
                                    id="valid_until"
                                    type="date"
                                    value={data.valid_until}
                                    onChange={(event) =>
                                        setData(
                                            'valid_until',
                                            event.target.value,
                                        )
                                    }
                                />
                            </Field>
                        )}
                        <Field
                            id="reference"
                            label="Customer reference"
                            hint="Their order (LPO) number, if any."
                            error={error('reference')}
                        >
                            <Input
                                id="reference"
                                value={data.reference}
                                onChange={(event) =>
                                    setData('reference', event.target.value)
                                }
                            />
                        </Field>
                    </FormSection>

                    <FormSection
                        title="Lines"
                        description="Search fuel, services and saved items for their price. A new name is remembered for next time."
                        className="gap-0"
                    >
                        {error('lines') && (
                            <p
                                role="alert"
                                className="mb-2 text-xs text-[var(--status-danger)]"
                            >
                                {error('lines')}
                            </p>
                        )}
                        <div className="hidden h-9 grid-cols-[1fr_7rem_6rem_8rem_8rem_2.5rem] items-center gap-2 border bg-muted px-2 text-xs font-semibold text-muted-foreground md:grid">
                            <span>Description</span>
                            <span>Quantity</span>
                            <span>Unit</span>
                            <span>Unit price</span>
                            <span className="text-right">Amount</span>
                            <span>
                                <span className="sr-only">Remove</span>
                            </span>
                        </div>
                        {data.lines.map((line, index) => (
                            <div
                                key={index}
                                className="grid grid-cols-2 gap-2 border border-t-0 p-2 first-of-type:border-t md:grid-cols-[1fr_7rem_6rem_8rem_8rem_2.5rem] md:items-start"
                            >
                                <div className="col-span-2 md:col-span-1">
                                    <Combobox
                                        id={`line-${index}`}
                                        text={line.description}
                                        onTextChange={(text) =>
                                            pick(index, text)
                                        }
                                        options={itemOptions}
                                        invalid={Boolean(
                                            error(`lines.${index}.description`),
                                        )}
                                        placeholder="Search products or type a new one"
                                        onPick={(option) =>
                                            pick(
                                                index,
                                                option.label,
                                                option.value,
                                            )
                                        }
                                        onCreate={(text) =>
                                            setLine(index, {
                                                description: text,
                                            })
                                        }
                                        createLabel={(text) => (
                                            <span>
                                                New item “{text}”, remembered
                                                when you save
                                            </span>
                                        )}
                                        emptyText="Type a product or service."
                                    />
                                    <LineError
                                        message={error(
                                            `lines.${index}.description`,
                                        )}
                                    />
                                </div>
                                <div>
                                    <Input
                                        aria-label="Quantity"
                                        inputMode="decimal"
                                        value={line.quantity}
                                        onChange={(event) =>
                                            setLine(index, {
                                                quantity: event.target.value,
                                            })
                                        }
                                    />
                                    <LineError
                                        message={error(
                                            `lines.${index}.quantity`,
                                        )}
                                    />
                                </div>
                                <Input
                                    aria-label="Unit"
                                    placeholder="L, pcs…"
                                    value={line.unit}
                                    onChange={(event) =>
                                        setLine(index, {
                                            unit: event.target.value,
                                        })
                                    }
                                />
                                <div>
                                    <Input
                                        aria-label="Unit price"
                                        inputMode="decimal"
                                        placeholder="0.00"
                                        value={line.unit_price}
                                        onChange={(event) =>
                                            setLine(index, {
                                                unit_price: event.target.value,
                                            })
                                        }
                                    />
                                    <LineError
                                        message={error(
                                            `lines.${index}.unit_price`,
                                        )}
                                    />
                                </div>
                                <p className="self-center text-right text-sm font-medium tabular-nums md:h-8 md:leading-8">
                                    {formatMoney(
                                        lineMinor(line),
                                        data.currency,
                                    )}
                                </p>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label="Remove line"
                                    disabled={data.lines.length === 1}
                                    onClick={() =>
                                        setData(
                                            'lines',
                                            data.lines.filter(
                                                (_, i) => i !== index,
                                            ),
                                        )
                                    }
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        ))}
                        <div className="mt-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={data.lines.length >= 50}
                                onClick={() =>
                                    setData('lines', [...data.lines, blank()])
                                }
                            >
                                <Plus className="size-4" aria-hidden />
                                Add line
                            </Button>
                        </div>

                        <div className="mt-3 ml-auto grid w-full max-w-sm gap-1.5 border bg-muted px-3 py-2 text-sm">
                            <Row label="Subtotal">
                                {formatMoney(subtotal, data.currency)}
                            </Row>
                            <div className="flex items-center justify-between gap-2">
                                <label
                                    htmlFor="tax_percent"
                                    className="text-muted-foreground"
                                >
                                    Tax %
                                </label>
                                <Input
                                    id="tax_percent"
                                    inputMode="decimal"
                                    placeholder="0"
                                    className="w-24 text-right"
                                    value={data.tax_percent}
                                    onChange={(event) =>
                                        setData(
                                            'tax_percent',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <LineError message={error('tax_percent')} />
                            <Row label="Tax">
                                {formatMoney(tax, data.currency)}
                            </Row>
                            <Row label="Total" strong>
                                {formatMoney(subtotal + tax, data.currency)}
                            </Row>
                        </div>
                    </FormSection>

                    <FormSection
                        title="Notes"
                        description="Printed on the document."
                    >
                        <Field
                            id="notes"
                            label="Notes"
                            hint="Payment terms, bank details, delivery notes."
                            error={error('notes')}
                        >
                            <textarea
                                id="notes"
                                rows={3}
                                className="w-full border border-input bg-card px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring"
                                value={data.notes}
                                onChange={(event) =>
                                    setData('notes', event.target.value)
                                }
                            />
                        </Field>
                    </FormSection>

                    <FormActions
                        note={
                            error('document') ? (
                                <span
                                    role="alert"
                                    className="text-[var(--status-danger)]"
                                >
                                    {error('document')}
                                </span>
                            ) : (
                                <span className="tabular-nums">
                                    {data.lines.length} line
                                    {data.lines.length === 1 ? '' : 's'} · total{' '}
                                    {formatMoney(subtotal + tax, data.currency)}
                                </span>
                            )
                        }
                    >
                        <Button variant="ghost" asChild>
                            <Link
                                href={
                                    document
                                        ? show(document.id)
                                        : isInvoice
                                          ? invoices()
                                          : quotations()
                                }
                            >
                                Cancel
                            </Link>
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing ? 'Saving…' : 'Save draft'}
                        </Button>
                    </FormActions>
                </Panel>
            </form>
        </>
    );
}

function Row({
    label,
    strong = false,
    children,
}: {
    label: string;
    strong?: boolean;
    children: string;
}) {
    return (
        <div
            className={
                strong
                    ? 'flex justify-between border-t pt-1 font-semibold'
                    : 'flex justify-between'
            }
        >
            <span className={strong ? '' : 'text-muted-foreground'}>
                {label}
            </span>
            <span className="tabular-nums">{children}</span>
        </div>
    );
}

function LineError({ message }: { message?: string }) {
    return message ? (
        <p role="alert" className="mt-0.5 text-xs text-[var(--status-danger)]">
            {message}
        </p>
    ) : null;
}
