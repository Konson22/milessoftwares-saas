import { Head, Link, useForm } from '@inertiajs/react';
import { Tags } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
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
import type { Option } from '@/lib/procurement';
import { Check, SelectField, TextField } from '@/components/fields';
import { store, update } from '@/routes/categories';
import { index as suppliers } from '@/routes/suppliers';

type Category = {
    id: string;
    name: string;
    path: string;
    parentId: string | null;
    code: string | null;
    kind: string;
    kindLabel: string;
    description: string | null;
    active: boolean;
    needsReview: boolean;
    suppliers: number;
    sensitive: boolean;
};

type Props = {
    categories: Category[];
    kinds: Option[];
    canManage: boolean;
};

/**
 * Procurement categories (ADR-0041 D7): the organization's own tree of
 * categories and subcategories. Suppliers are linked to the categories
 * they serve; a sourcing event names what it buys.
 */
export default function Categories({ categories, kinds, canManage }: Props) {
    const [editing, setEditing] = useState<Category | 'new' | null>(null);
    const review = categories.filter((c) => c.needsReview).length;

    return (
        <>
            <Head title="Categories" />
            <PageHeader
                title="Procurement categories"
                description="What your organization buys, in categories and subcategories. Suppliers are listed under the categories they serve."
                actions={
                    canManage ? (
                        <Button onClick={() => setEditing('new')}>
                            Add a category
                        </Button>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                {review > 0 && (
                    <p className="text-sm text-muted-foreground">
                        {review} categories came from suppliers' earlier
                        free-text entries; check their names and place them
                        under the right category.
                    </p>
                )}
                {editing && canManage && (
                    <CategoryForm
                        category={editing === 'new' ? null : editing}
                        categories={categories}
                        kinds={kinds}
                        onDone={() => setEditing(null)}
                    />
                )}
                <Panel>
                    {categories.length === 0 ? (
                        <EmptyState icon={Tags} title="No categories yet">
                            Add the kinds of goods, services and works you buy:
                            ICT equipment, office supplies, WASH, fuel,
                            consultancy…
                        </EmptyState>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Category</TableHead>
                                    <TableHead>Kind</TableHead>
                                    <TableHead className="text-right">
                                        Suppliers
                                    </TableHead>
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {categories.map((c) => (
                                    <TableRow key={c.id}>
                                        <TableCell>
                                            <span
                                                className={
                                                    c.parentId
                                                        ? 'pl-6'
                                                        : 'font-medium'
                                                }
                                            >
                                                {c.parentId ? c.name : c.path}
                                            </span>
                                            {c.code && (
                                                <span className="ml-2 text-xs text-muted-foreground">
                                                    {c.code}
                                                </span>
                                            )}
                                            {!c.active && (
                                                <StatusBadge
                                                    tone="neutral"
                                                    className="ml-2"
                                                >
                                                    Inactive
                                                </StatusBadge>
                                            )}
                                            {c.sensitive && (
                                                <StatusBadge
                                                    tone="info"
                                                    className="ml-2"
                                                >
                                                    Sensitive
                                                </StatusBadge>
                                            )}
                                            {c.needsReview && (
                                                <StatusBadge
                                                    tone="warning"
                                                    className="ml-2"
                                                >
                                                    To review
                                                </StatusBadge>
                                            )}
                                        </TableCell>
                                        <TableCell>{c.kindLabel}</TableCell>
                                        <TableCell className="text-right">
                                            {c.suppliers > 0 ? (
                                                <Link
                                                    href={
                                                        suppliers({
                                                            query: {
                                                                category: c.id,
                                                                status: 'all',
                                                            },
                                                        }).url
                                                    }
                                                    className="hover:underline"
                                                >
                                                    {c.suppliers}
                                                </Link>
                                            ) : (
                                                0
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {canManage && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setEditing(c)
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
            </div>
        </>
    );
}

function CategoryForm({
    category,
    categories,
    kinds,
    onDone,
}: {
    category: Category | null;
    categories: Category[];
    kinds: Option[];
    onDone: () => void;
}) {
    const form = useForm({
        name: category?.name ?? '',
        parent_id: category?.parentId ?? '',
        code: category?.code ?? '',
        kind: category?.kind ?? 'goods',
        description: category?.description ?? '',
        active: category?.active ?? true,
        sensitive: category?.sensitive ?? false,
    });
    const errors = form.errors as Record<string, string>;
    const parents = categories
        .filter((c) => c.parentId === null && c.id !== category?.id)
        .map((c) => ({ value: c.id, label: c.name }));

    return (
        <Panel>
            <PanelHeader
                title={category ? `Change ${category.name}` : 'New category'}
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
                        if (category) {
                            form.put(update(category.id).url, options);
                        } else {
                            form.post(store().url, options);
                        }
                    }}
                >
                    <div className="grid gap-3 sm:grid-cols-4">
                        <TextField
                            label="Name"
                            value={form.data.name}
                            onChange={(v) => form.setData('name', v)}
                            error={errors.name}
                        />
                        <SelectField
                            label="Within"
                            value={form.data.parent_id}
                            onChange={(v) => form.setData('parent_id', v)}
                            options={parents}
                            empty="Top level"
                            error={errors.parent_id}
                        />
                        <SelectField
                            label="Kind"
                            value={form.data.kind}
                            onChange={(v) => form.setData('kind', v)}
                            options={kinds}
                        />
                        <TextField
                            label="Code (optional)"
                            value={form.data.code}
                            onChange={(v) => form.setData('code', v)}
                        />
                    </div>
                    <TextField
                        label="Description (optional)"
                        value={form.data.description}
                        onChange={(v) => form.setData('description', v)}
                    />
                    <Check
                        label="In use"
                        checked={form.data.active}
                        onChange={(v) => form.setData('active', v)}
                    />
                    <Check
                        label="Sensitive (medicines, medical devices, quality-critical goods): never bought or auctioned on price alone"
                        checked={form.data.sensitive}
                        onChange={(v) => form.setData('sensitive', v)}
                    />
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
