import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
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
import { ActionButton } from '@/components/actions';
import {
    Check,
    Detail,
    Errors,
    SelectField,
    Status,
    TextArea,
    TextField,
} from '@/components/fields';
import type { Option } from '@/lib/procurement';
import {
    activate,
    callOff,
    store,
    terminate,
    update,
} from '@/routes/frameworks';
import { show as showOrder } from '@/routes/orders';

type Agreement = {
    id: string;
    number: string;
    title: string;
    status: string;
    statusReason: string | null;
    supplierId: string;
    supplier: string;
    categoryId: string | null;
    currency: string;
    terms: string | null;
    startsOn: string | null;
    endsOn: string | null;
    ceiling: string | null;
    used: string;
    createdBy: string | null;
    activatedBy: string | null;
    mayActivate: boolean;
};

type Item = {
    id: string;
    lineNo: number;
    kind: string;
    itemType: string;
    description: string;
    specification: string | null;
    unit: string | null;
    unitPrice: string;
    attributes: Record<string, string>;
    parentItemId: string | null;
    recommended: boolean;
};

type Props = {
    agreement: Agreement;
    items: Item[];
    orders: {
        id: string;
        number: string;
        status: string;
        total: string;
        date: string | null;
    }[];
    requisitions: Option[];
    suppliers: Option[];
    categories: Option[];
    currencies: string[];
    itemTypes: string[];
    can: { manage: boolean; order: boolean };
};

/**
 * One framework agreement (ADR-0044 Phase 6): its priced range (products,
 * accessories, services, the recommended package and configuration
 * attributes), its call-off orders and what is left under its ceiling.
 */
export default function FrameworkShow(props: Props) {
    const { agreement, items, orders, can } = props;
    const [editing, setEditing] = useState(false);
    const errors = usePage().props.errors as Record<string, string>;
    const parent = (id: string | null) => items.find((i) => i.id === id);

    return (
        <>
            <Head title={agreement.number} />
            <PageHeader
                title={`${agreement.number} · ${agreement.title}`}
                description={agreement.supplier}
                actions={
                    <div className="flex flex-wrap gap-2">
                        {can.manage &&
                            agreement.status === 'draft' &&
                            !editing && (
                                <Button
                                    variant="outline"
                                    onClick={() => setEditing(true)}
                                >
                                    Change
                                </Button>
                            )}
                        {can.manage && agreement.mayActivate && (
                            <ActionButton
                                url={activate(agreement.id).url}
                                label="Activate"
                            />
                        )}
                        {can.manage &&
                            ['draft', 'active'].includes(agreement.status) && (
                                <ActionButton
                                    url={terminate(agreement.id).url}
                                    label="End agreement"
                                    reason="Why is it ended?"
                                    variant="outline"
                                />
                            )}
                    </div>
                }
            />
            <div className="grid gap-6">
                <Errors
                    errors={
                        errors.agreement ? { agreement: errors.agreement } : {}
                    }
                />
                {editing ? (
                    <AgreementForm
                        agreement={agreement}
                        items={items}
                        suppliers={props.suppliers}
                        categories={props.categories}
                        currencies={props.currencies}
                        itemTypes={props.itemTypes}
                        onDone={() => setEditing(false)}
                    />
                ) : (
                    <>
                        <Panel>
                            <PanelBody className="grid gap-4">
                                <dl className="grid gap-4 sm:grid-cols-4">
                                    <Detail label="Status">
                                        <Status value={agreement.status} />
                                    </Detail>
                                    <Detail label="Period">
                                        {agreement.startsOn} –{' '}
                                        {agreement.endsOn}
                                    </Detail>
                                    <Detail label="Ordered / ceiling">
                                        {agreement.used} /{' '}
                                        {agreement.ceiling
                                            ? `${agreement.currency} ${agreement.ceiling}`
                                            : 'no ceiling'}
                                    </Detail>
                                    <Detail label="Prepared / activated by">
                                        {agreement.createdBy} /{' '}
                                        {agreement.activatedBy ?? '—'}
                                    </Detail>
                                </dl>
                                {agreement.statusReason && (
                                    <p className="text-sm">
                                        {agreement.statusReason}
                                    </p>
                                )}
                                {agreement.terms && (
                                    <p className="text-sm whitespace-pre-line">
                                        {agreement.terms}
                                    </p>
                                )}
                                {agreement.status === 'draft' &&
                                    !agreement.mayActivate && (
                                        <p className="text-sm text-muted-foreground">
                                            Someone other than who prepared it
                                            activates it.
                                        </p>
                                    )}
                            </PanelBody>
                        </Panel>
                        <Panel>
                            <PanelHeader title="Priced items" />
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>#</TableHead>
                                        <TableHead>Item</TableHead>
                                        <TableHead>Type</TableHead>
                                        <TableHead className="text-right">
                                            Unit price ({agreement.currency})
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {items.map((i) => (
                                        <TableRow key={i.id}>
                                            <TableCell>{i.lineNo}</TableCell>
                                            <TableCell>
                                                {i.description}
                                                {i.recommended && (
                                                    <span className="ml-2 text-xs text-muted-foreground">
                                                        recommended
                                                    </span>
                                                )}
                                                {i.parentItemId && (
                                                    <p className="text-xs text-muted-foreground">
                                                        For{' '}
                                                        {
                                                            parent(
                                                                i.parentItemId,
                                                            )?.description
                                                        }
                                                    </p>
                                                )}
                                                {Object.keys(i.attributes)
                                                    .length > 0 && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {Object.entries(
                                                            i.attributes,
                                                        )
                                                            .map(
                                                                ([k, v]) =>
                                                                    `${k}: ${v}`,
                                                            )
                                                            .join(' · ')}
                                                    </p>
                                                )}
                                            </TableCell>
                                            <TableCell className="capitalize">
                                                {i.itemType}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {i.unitPrice}{' '}
                                                {i.unit && `/ ${i.unit}`}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </Panel>
                    </>
                )}
                {can.order && agreement.status === 'active' && (
                    <CallOff
                        agreementId={agreement.id}
                        items={items}
                        requisitions={props.requisitions}
                    />
                )}
                <Panel>
                    <PanelHeader title="Call-off orders" />
                    {orders.length === 0 ? (
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                None yet.
                            </p>
                        </PanelBody>
                    ) : (
                        <Table>
                            <TableBody>
                                {orders.map((o) => (
                                    <TableRow key={o.id}>
                                        <TableCell>
                                            <Link
                                                href={showOrder(o.id).url}
                                                className="font-medium hover:underline"
                                            >
                                                {o.number}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            <Status value={o.status} />
                                        </TableCell>
                                        <TableCell>{o.date}</TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {o.total}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </Panel>
            </div>
        </>
    );
}

function CallOff({
    agreementId,
    items,
    requisitions,
}: {
    agreementId: string;
    items: Item[];
    requisitions: Option[];
}) {
    const form = useForm({
        requisition_id: '',
        // The recommended package comes pre-filled.
        lines: items.map((i) => ({
            framework_item_id: i.id,
            quantity: i.recommended ? '1' : '',
        })),
    });
    const errors = form.errors as Record<string, string>;

    return (
        <Panel>
            <PanelHeader
                title="Call off an order"
                description="For an approved requisition, at the agreement's prices. The order then goes through approval as usual."
            />
            <PanelBody>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.transform((data) => ({
                            ...data,
                            lines: data.lines.filter(
                                (l) => l.quantity.trim() !== '',
                            ),
                        }));
                        form.post(callOff(agreementId).url);
                    }}
                >
                    <SelectField
                        label="Requisition"
                        value={form.data.requisition_id}
                        onChange={(v) => form.setData('requisition_id', v)}
                        options={requisitions}
                        empty="Choose an approved requisition"
                        error={errors.requisition_id}
                    />
                    <Table>
                        <TableBody>
                            {items.map((item, index) => (
                                <TableRow key={item.id}>
                                    <TableCell>{item.description}</TableCell>
                                    <TableCell className="w-40">
                                        <Input
                                            inputMode="decimal"
                                            aria-label={`Quantity, ${item.description}`}
                                            value={
                                                form.data.lines[index].quantity
                                            }
                                            onChange={(e) => {
                                                const lines = [
                                                    ...form.data.lines,
                                                ];
                                                lines[index] = {
                                                    ...lines[index],
                                                    quantity: e.target.value,
                                                };
                                                form.setData('lines', lines);
                                            }}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {item.unitPrice}{' '}
                                        {item.unit && `/ ${item.unit}`}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                    <Errors
                        errors={Object.fromEntries(
                            Object.entries(errors).filter(
                                ([k]) => k !== 'requisition_id',
                            ),
                        )}
                    />
                    <div>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                form.data.requisition_id === ''
                            }
                        >
                            Draft the order
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}

type ItemRow = {
    description: string;
    item_type: string;
    unit: string;
    unit_price: string;
    specification: string;
    recommended: boolean;
    parent_line: string;
    attributes: string;
};

/** attributes are typed "power: 2 kW; head: 60 m". */
function parseAttributes(text: string): Record<string, string> {
    return Object.fromEntries(
        text
            .split(';')
            .map((pair) => pair.split(':').map((s) => s.trim()))
            .filter(([k, v]) => k && v),
    );
}

export function AgreementForm({
    agreement,
    items,
    suppliers,
    categories,
    currencies,
    itemTypes,
    onDone,
}: {
    agreement: Agreement | null;
    items: Item[];
    suppliers: Option[];
    categories: Option[];
    currencies: string[];
    itemTypes: string[];
    onDone: () => void;
}) {
    const blank: ItemRow = {
        description: '',
        item_type: 'product',
        unit: '',
        unit_price: '',
        specification: '',
        recommended: false,
        parent_line: '',
        attributes: '',
    };
    const form = useForm({
        title: agreement?.title ?? '',
        supplier_id: agreement?.supplierId ?? '',
        category_id: agreement?.categoryId ?? '',
        currency: agreement?.currency ?? currencies[0] ?? '',
        starts_on: agreement?.startsOn ?? '',
        ends_on: agreement?.endsOn ?? '',
        ceiling: agreement?.ceiling ?? '',
        terms: agreement?.terms ?? '',
        items:
            items.length > 0
                ? items.map((i) => ({
                      description: i.description,
                      item_type: i.itemType,
                      unit: i.unit ?? '',
                      unit_price: i.unitPrice,
                      specification: i.specification ?? '',
                      recommended: i.recommended,
                      parent_line: i.parentItemId
                          ? String(
                                items.find((p) => p.id === i.parentItemId)
                                    ?.lineNo ?? '',
                            )
                          : '',
                      attributes: Object.entries(i.attributes)
                          .map(([k, v]) => `${k}: ${v}`)
                          .join('; '),
                  }))
                : [blank],
    });
    const errors = form.errors as Record<string, string>;
    const setItem = (index: number, patch: Partial<ItemRow>) => {
        const rows = [...form.data.items];
        rows[index] = { ...rows[index], ...patch };
        form.setData('items', rows);
    };

    return (
        <Panel>
            <PanelHeader
                title={
                    agreement
                        ? `Change ${agreement.number}`
                        : 'New framework agreement'
                }
            />
            <PanelBody>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.transform((data) => ({
                            ...data,
                            items: data.items.map((i) => ({
                                ...i,
                                parent_line:
                                    i.parent_line === ''
                                        ? null
                                        : Number(i.parent_line),
                                attributes: parseAttributes(i.attributes),
                            })),
                        }));
                        if (agreement) {
                            form.put(update(agreement.id).url, {
                                preserveScroll: true,
                                onSuccess: onDone,
                            });
                        } else {
                            form.post(store().url);
                        }
                    }}
                >
                    <div className="grid gap-3 sm:grid-cols-4">
                        <TextField
                            label="Title"
                            value={form.data.title}
                            onChange={(v) => form.setData('title', v)}
                            error={errors.title}
                            className="sm:col-span-2"
                        />
                        <SelectField
                            label="Supplier"
                            value={form.data.supplier_id}
                            onChange={(v) => form.setData('supplier_id', v)}
                            options={suppliers}
                            empty="Choose"
                            error={errors.supplier_id}
                        />
                        <SelectField
                            label="Category"
                            value={form.data.category_id}
                            onChange={(v) => form.setData('category_id', v)}
                            options={categories}
                            empty="None"
                        />
                        <SelectField
                            label="Currency"
                            value={form.data.currency}
                            onChange={(v) => form.setData('currency', v)}
                            options={currencies.map((c) => ({
                                value: c,
                                label: c,
                            }))}
                        />
                        <TextField
                            label="Starts"
                            type="date"
                            value={form.data.starts_on}
                            onChange={(v) => form.setData('starts_on', v)}
                            error={errors.starts_on}
                        />
                        <TextField
                            label="Ends"
                            type="date"
                            value={form.data.ends_on}
                            onChange={(v) => form.setData('ends_on', v)}
                            error={errors.ends_on}
                        />
                        <TextField
                            label="Ceiling (optional)"
                            inputMode="decimal"
                            value={form.data.ceiling}
                            onChange={(v) => form.setData('ceiling', v)}
                            error={errors.ceiling}
                        />
                    </div>
                    <TextArea
                        label="Terms"
                        value={form.data.terms}
                        onChange={(v) => form.setData('terms', v)}
                        rows={2}
                    />
                    <div className="grid gap-3">
                        <p className="text-sm font-medium">Priced items</p>
                        {form.data.items.map((item, index) => (
                            <div
                                key={index}
                                className="grid gap-2 border-b pb-3 sm:grid-cols-6 sm:items-end"
                            >
                                <TextField
                                    label={`${index + 1}. Description`}
                                    value={item.description}
                                    onChange={(v) =>
                                        setItem(index, { description: v })
                                    }
                                    error={errors[`items.${index}.description`]}
                                    className="sm:col-span-2"
                                />
                                <SelectField
                                    label="Type"
                                    value={item.item_type}
                                    onChange={(v) =>
                                        setItem(index, { item_type: v })
                                    }
                                    options={itemTypes.map((t) => ({
                                        value: t,
                                        label: t,
                                    }))}
                                />
                                <TextField
                                    label="Unit"
                                    value={item.unit}
                                    onChange={(v) =>
                                        setItem(index, { unit: v })
                                    }
                                />
                                <TextField
                                    label="Unit price"
                                    inputMode="decimal"
                                    value={item.unit_price}
                                    onChange={(v) =>
                                        setItem(index, { unit_price: v })
                                    }
                                    error={errors[`items.${index}.unit_price`]}
                                />
                                <TextField
                                    label="For item # (optional)"
                                    inputMode="numeric"
                                    value={item.parent_line}
                                    onChange={(v) =>
                                        setItem(index, { parent_line: v })
                                    }
                                />
                                <TextField
                                    label="Attributes (power: 2 kW; head: 60 m)"
                                    value={item.attributes}
                                    onChange={(v) =>
                                        setItem(index, { attributes: v })
                                    }
                                    className="sm:col-span-3"
                                />
                                <Check
                                    label="Recommended package"
                                    checked={item.recommended}
                                    onChange={(v) =>
                                        setItem(index, { recommended: v })
                                    }
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={form.data.items.length === 1}
                                    onClick={() =>
                                        form.setData(
                                            'items',
                                            form.data.items.filter(
                                                (_, i) => i !== index,
                                            ),
                                        )
                                    }
                                >
                                    Remove
                                </Button>
                            </div>
                        ))}
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    form.setData('items', [
                                        ...form.data.items,
                                        blank,
                                    ])
                                }
                            >
                                Add an item
                            </Button>
                        </div>
                    </div>
                    <Errors
                        errors={errors.items ? { items: errors.items } : {}}
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            Save draft
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onDone}
                        >
                            Cancel
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}
