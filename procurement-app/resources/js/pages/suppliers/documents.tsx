import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { ActionButton } from '@/components/actions';
import { Check, SelectField, TextField } from '@/components/fields';
import { formatDate } from '@/lib/procurement';
import type { Option } from '@/lib/procurement';
import { standard } from '@/routes/supplier-documents';
import { store, update } from '@/routes/supplier-documents/types';
import { show as supplier } from '@/routes/suppliers';

type DocType = {
    id: string;
    name: string;
    description: string | null;
    required: boolean;
    expires: boolean;
    categoryId: string | null;
    active: boolean;
};

type Props = {
    types: DocType[];
    expiring: {
        id: string;
        supplierId: string;
        supplier: string;
        type: string;
        expiresOn: string | null;
        state: string;
        status: string;
    }[];
    categories: Option[];
    expiringDays: number;
    canManage: boolean;
};

/**
 * Supplier compliance documents (ADR-0041 D8): what the organization asks
 * suppliers for, and which documents have expired or expire soon.
 */
export default function SupplierDocuments({
    types,
    expiring,
    categories,
    expiringDays,
    canManage,
}: Props) {
    const [editing, setEditing] = useState<DocType | 'new' | null>(null);
    const categoryName = (id: string | null) =>
        categories.find((c) => c.value === id)?.label;

    return (
        <>
            <Head title="Supplier documents" />
            <PageHeader
                title="Supplier documents"
                description="The documents you ask suppliers for. Required ones must be verified and in date for a supplier to be complete."
                actions={
                    canManage ? (
                        <div className="flex gap-2">
                            <ActionButton
                                url={standard().url}
                                label="Add the standard documents"
                                variant="outline"
                            />
                            <Button onClick={() => setEditing('new')}>
                                Add a document
                            </Button>
                        </div>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                {editing && canManage && (
                    <TypeForm
                        type={editing === 'new' ? null : editing}
                        categories={categories}
                        onDone={() => setEditing(null)}
                    />
                )}
                <Panel>
                    <PanelHeader title="Documents asked of suppliers" />
                    {types.length === 0 ? (
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                None yet. Add the standard set, then choose
                                which are required.
                            </p>
                        </PanelBody>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Document</TableHead>
                                    <TableHead>Asked of</TableHead>
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {types.map((t) => (
                                    <TableRow key={t.id}>
                                        <TableCell>
                                            <span className="font-medium">
                                                {t.name}
                                            </span>
                                            <span className="ml-2 text-xs text-muted-foreground">
                                                {[
                                                    t.required
                                                        ? 'required'
                                                        : 'optional',
                                                    t.expires
                                                        ? 'has an expiry date'
                                                        : null,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </span>
                                            {!t.active && (
                                                <StatusBadge
                                                    tone="neutral"
                                                    className="ml-2"
                                                >
                                                    Not asked any more
                                                </StatusBadge>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            {categoryName(t.categoryId) ??
                                                'Every supplier'}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {canManage && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        setEditing(t)
                                                    }
                                                >
                                                    Change
                                                </Button>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </Panel>
                <Panel>
                    <PanelHeader
                        title="Expired or expiring"
                        description={`Current documents that have expired or expire within ${expiringDays} days.`}
                    />
                    {expiring.length === 0 ? (
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                Nothing is expiring.
                            </p>
                        </PanelBody>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Supplier</TableHead>
                                    <TableHead>Document</TableHead>
                                    <TableHead>Expires</TableHead>
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {expiring.map((d) => (
                                    <TableRow key={d.id}>
                                        <TableCell>
                                            <Link
                                                href={supplier(d.supplierId)}
                                                className="font-medium hover:underline"
                                            >
                                                {d.supplier}
                                            </Link>
                                        </TableCell>
                                        <TableCell>{d.type}</TableCell>
                                        <TableCell>
                                            {formatDate(d.expiresOn)}
                                        </TableCell>
                                        <TableCell>
                                            <StatusBadge
                                                tone={
                                                    d.state === 'expired'
                                                        ? 'danger'
                                                        : 'warning'
                                                }
                                            >
                                                {d.state === 'expired'
                                                    ? 'Expired'
                                                    : 'Expiring soon'}
                                            </StatusBadge>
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

function TypeForm({
    type,
    categories,
    onDone,
}: {
    type: DocType | null;
    categories: Option[];
    onDone: () => void;
}) {
    const form = useForm({
        name: type?.name ?? '',
        description: type?.description ?? '',
        required: type?.required ?? false,
        expires: type?.expires ?? false,
        category_id: type?.categoryId ?? '',
        active: type?.active ?? true,
    });
    const errors = form.errors as Record<string, string>;

    return (
        <Panel>
            <PanelHeader
                title={type ? `Change ${type.name}` : 'New document'}
            />
            <PanelBody>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: onDone,
                        };
                        if (type) {
                            form.put(update(type.id).url, options);
                        } else {
                            form.post(store().url, options);
                        }
                    }}
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        <TextField
                            label="Name"
                            value={form.data.name}
                            onChange={(v) => form.setData('name', v)}
                            error={errors.name}
                        />
                        <SelectField
                            label="Asked of"
                            value={form.data.category_id}
                            onChange={(v) => form.setData('category_id', v)}
                            options={categories}
                            empty="Every supplier"
                            error={errors.category_id}
                        />
                    </div>
                    <TextField
                        label="Description (optional)"
                        value={form.data.description}
                        onChange={(v) => form.setData('description', v)}
                    />
                    <div className="flex flex-wrap gap-6">
                        <Check
                            label="Required"
                            checked={form.data.required}
                            onChange={(v) => form.setData('required', v)}
                        />
                        <Check
                            label="Has an expiry date"
                            checked={form.data.expires}
                            onChange={(v) => form.setData('expires', v)}
                        />
                        <Check
                            label="Still asked"
                            checked={form.data.active}
                            onChange={(v) => form.setData('active', v)}
                        />
                    </div>
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            Save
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
