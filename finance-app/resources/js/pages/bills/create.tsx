import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import { CurrencyFields } from '@/components/currency-fields';
import type { CurrencyOption } from '@/components/currency-fields';
import { Field, Select } from '@/components/field';
import { LinesEditor } from '@/components/lines-editor';
import type {
    AccountOption,
    DimensionOptions,
    TaxCodeOption,
} from '@/components/lines-editor';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { useMoney } from '@/lib/format';
import { store } from '@/routes/bills';

type Corrects = {
    id: string;
    number: string;
    note: string | null;
    billDate: string;
    dueOn: string | null;
    supplierReference: string | null;
    memo: string | null;
    currency: string | null;
    rate: string | null;
    tax: string;
    lines: {
        accountId: string;
        description: string;
        amount: string;
        taxCodeId: string;
        dims: Record<string, string>;
    }[];
};

type Props = {
    approval: { thresholdMinor: number | null } | null;
    corrects: Corrects | null;
    suppliers: { id: string; name: string }[];
    supplierId: string | null;
    accounts: AccountOption[];
    taxCodes: TaxCodeOption[];
    dimensions: DimensionOptions;
    currencies: CurrencyOption[];
    today: string;
};

/**
 * A bill entered by hand: rent, utilities, services, purchases outside the
 * products.
 */
export default function CreateBill({
    approval,
    corrects,
    suppliers,
    supplierId,
    accounts,
    taxCodes,
    dimensions,
    currencies,
    today,
}: Props) {
    const [currency, setCurrency] = useState(corrects?.currency ?? '');
    const money = useMoney();

    return (
        <>
            <Head title="New bill" />
            <PageHeader
                title="New bill"
                description="For costs your products do not send: rent, utilities, services. Each line goes to the account you choose."
            />
            {corrects ? (
                <p className="mb-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    Correcting {corrects.number}
                    {corrects.note && `: ${corrects.note}`}. The corrected bill
                    goes through approval again.
                </p>
            ) : (
                approval && (
                    <p className="mb-3 rounded-md border px-3 py-2 text-sm text-muted-foreground">
                        {approval.thresholdMinor === null
                            ? 'Bills wait for someone else to approve them'
                            : `Bills of ${money(approval.thresholdMinor)} or more wait for someone else to approve them`}{' '}
                        before they are recorded, owed or paid.
                    </p>
                )
            )}
            <Panel>
                <PanelBody>
                    {suppliers.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Add a supplier first (Payables → Suppliers).
                        </p>
                    ) : (
                        <Form {...store.form()} className="grid gap-3">
                            {({ errors, processing }) => (
                                <>
                                    {corrects && (
                                        <input
                                            type="hidden"
                                            name="corrects"
                                            value={corrects.id}
                                        />
                                    )}
                                    {errors.corrects && (
                                        <p className="text-sm text-destructive">
                                            {errors.corrects}
                                        </p>
                                    )}
                                    <div className="grid gap-3 sm:grid-cols-4">
                                        <Field
                                            id="supplier_id"
                                            label="Supplier"
                                            error={errors.supplier_id}
                                            className="sm:col-span-2"
                                        >
                                            <Select
                                                id="supplier_id"
                                                name="supplier_id"
                                                defaultValue={supplierId ?? ''}
                                                required
                                            >
                                                <option value="">
                                                    Choose a supplier…
                                                </option>
                                                {suppliers.map((supplier) => (
                                                    <option
                                                        key={supplier.id}
                                                        value={supplier.id}
                                                    >
                                                        {supplier.name}
                                                    </option>
                                                ))}
                                            </Select>
                                        </Field>
                                        <Field
                                            id="supplier_reference"
                                            label="Their invoice number"
                                            error={errors.supplier_reference}
                                        >
                                            <Input
                                                id="supplier_reference"
                                                name="supplier_reference"
                                                maxLength={64}
                                                defaultValue={
                                                    corrects?.supplierReference ??
                                                    ''
                                                }
                                            />
                                        </Field>
                                        <div />
                                        <Field
                                            id="bill_date"
                                            label="Bill date"
                                            error={errors.bill_date}
                                        >
                                            <Input
                                                id="bill_date"
                                                name="bill_date"
                                                type="date"
                                                defaultValue={
                                                    corrects?.billDate ?? today
                                                }
                                                required
                                            />
                                        </Field>
                                        <Field
                                            id="due_on"
                                            label="Due"
                                            error={errors.due_on}
                                        >
                                            <Input
                                                id="due_on"
                                                name="due_on"
                                                type="date"
                                                defaultValue={
                                                    corrects?.dueOn ?? ''
                                                }
                                            />
                                        </Field>
                                        <Field
                                            id="memo"
                                            label="Memo"
                                            error={errors.memo}
                                            className="sm:col-span-2"
                                        >
                                            <Input
                                                id="memo"
                                                name="memo"
                                                maxLength={255}
                                                defaultValue={
                                                    corrects?.memo ?? ''
                                                }
                                            />
                                        </Field>
                                        <CurrencyFields
                                            currencies={currencies}
                                            value={currency}
                                            onChange={setCurrency}
                                            errors={errors}
                                            defaultRate={corrects?.rate}
                                        />
                                    </div>
                                    <LinesEditor
                                        accounts={accounts}
                                        mode="amount"
                                        errors={errors}
                                        taxCodes={taxCodes}
                                        dimensions={dimensions}
                                        currency={currency || null}
                                        initial={corrects?.lines}
                                    />
                                    {taxCodes.length === 0 && (
                                        <div className="grid gap-3 sm:grid-cols-4">
                                            <Field
                                                id="tax"
                                                label="Tax"
                                                error={errors.tax}
                                                hint="Leave blank when there is none. Add tax codes to record tax per line."
                                            >
                                                <Input
                                                    id="tax"
                                                    name="tax"
                                                    inputMode="decimal"
                                                    defaultValue={
                                                        corrects?.tax ?? ''
                                                    }
                                                />
                                            </Field>
                                        </div>
                                    )}
                                    {errors.budget_override && (
                                        <Field
                                            id="budget_override"
                                            label="Why spending over budget is allowed"
                                            error={errors.budget_override}
                                            hint="Only someone who sets budgets can allow it. The reason is kept in the audit trail."
                                            className="max-w-xl"
                                        >
                                            <Input
                                                id="budget_override"
                                                name="budget_override"
                                                maxLength={500}
                                            />
                                        </Field>
                                    )}
                                    <div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Record bill
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    )}
                </PanelBody>
            </Panel>
        </>
    );
}
