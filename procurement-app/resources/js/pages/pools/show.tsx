import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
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
import { store, update } from '@/routes/pools';
import { decide, store as addMember } from '@/routes/pools/members';
import { show as supplier } from '@/routes/suppliers';

type Pool = {
    id: string;
    name: string;
    category_id: string | null;
    category: string | null;
    description: string | null;
    admission_criteria: string;
    status: string;
    required_document_types: string[];
    valid_until: string | null;
};

type Props = {
    enabled: boolean;
    pool: Pool;
    members: {
        id: string;
        supplierId: string;
        supplier: string;
        status: string;
        qualification: string;
        note: string | null;
        decisionNote: string | null;
        appliedAt: string | null;
        decidedAt: string | null;
        missing: string[];
    }[];
    suppliers: Option[];
    categories: Option[];
    documentTypes: Option[];
    canManage: boolean;
};

/** One supplier pool: its criteria and its members' applications (ADR-0044). */
export default function PoolShow({
    enabled,
    pool,
    members,
    suppliers,
    categories,
    documentTypes,
    canManage,
}: Props) {
    const [editing, setEditing] = useState(false);
    const errors = usePage().props.errors as Record<string, string>;
    const add = useForm({ supplier_id: '', note: '' });
    const manage = enabled && canManage;

    return (
        <>
            <Head title={pool.name} />
            <PageHeader
                title={pool.name}
                description={pool.category ?? undefined}
                actions={
                    manage && !editing ? (
                        <Button
                            variant="outline"
                            onClick={() => setEditing(true)}
                        >
                            Change
                        </Button>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                <Errors errors={errors} />
                {editing ? (
                    <PoolForm
                        pool={pool}
                        categories={categories}
                        documentTypes={documentTypes}
                        onDone={() => setEditing(false)}
                    />
                ) : (
                    <Panel>
                        <PanelBody className="grid gap-4">
                            <dl className="grid gap-4 sm:grid-cols-3">
                                <Detail label="Status">
                                    <Status value={pool.status} />
                                </Detail>
                                <Detail label="Open until">
                                    {pool.valid_until ?? 'No end date'}
                                </Detail>
                                <Detail label="Documents required">
                                    {documentTypes
                                        .filter((t) =>
                                            pool.required_document_types.includes(
                                                t.value,
                                            ),
                                        )
                                        .map((t) => t.label)
                                        .join(', ') || 'None'}
                                </Detail>
                            </dl>
                            <p className="text-sm whitespace-pre-line">
                                {pool.admission_criteria}
                            </p>
                        </PanelBody>
                    </Panel>
                )}
                <Panel>
                    <PanelHeader
                        title="Members and applications"
                        description="Admission needs the required documents verified and in date; a rejection or suspension needs a reason, which the supplier sees."
                    />
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Supplier</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>Qualification</TableHead>
                                <TableHead>Applied</TableHead>
                                <TableHead>Notes</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {members.map((m) => (
                                <TableRow key={m.id}>
                                    <TableCell>
                                        <Link
                                            href={supplier(m.supplierId).url}
                                            className="font-medium hover:underline"
                                        >
                                            {m.supplier}
                                        </Link>
                                    </TableCell>
                                    <TableCell>
                                        <Status value={m.status} />
                                    </TableCell>
                                    <TableCell>
                                        <Status value={m.qualification} />
                                    </TableCell>
                                    <TableCell>{m.appliedAt ?? '—'}</TableCell>
                                    <TableCell className="text-sm">
                                        {m.note}
                                        {m.decisionNote && (
                                            <p className="text-muted-foreground">
                                                {m.decisionNote}
                                            </p>
                                        )}
                                        {m.missing.length > 0 && (
                                            <p className="text-muted-foreground">
                                                Missing: {m.missing.join(', ')}
                                            </p>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {manage && (
                                            <Decide
                                                url={
                                                    decide([pool.id, m.id]).url
                                                }
                                                status={m.status}
                                            />
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                    {manage && pool.status === 'open' && (
                        <PanelBody>
                            <form
                                className="grid gap-3 sm:grid-cols-3 sm:items-end"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    add.post(addMember(pool.id).url, {
                                        preserveScroll: true,
                                        onSuccess: () => add.reset(),
                                    });
                                }}
                            >
                                <SelectField
                                    label="Record an application for"
                                    value={add.data.supplier_id}
                                    onChange={(v) =>
                                        add.setData('supplier_id', v)
                                    }
                                    options={suppliers}
                                    empty="Choose a supplier"
                                />
                                <TextField
                                    label="Note"
                                    value={add.data.note}
                                    onChange={(v) => add.setData('note', v)}
                                />
                                <div>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={
                                            add.processing ||
                                            add.data.supplier_id === ''
                                        }
                                    >
                                        Record application
                                    </Button>
                                </div>
                            </form>
                        </PanelBody>
                    )}
                </Panel>
            </div>
        </>
    );
}

function Decide({ url, status }: { url: string; status: string }) {
    const form = useForm({ decision: '', note: '' });
    const choices: Option[] = [
        ...(['applied', 'suspended'].includes(status)
            ? [{ value: 'admitted', label: 'Admit' }]
            : []),
        ...(status === 'applied'
            ? [{ value: 'rejected', label: 'Reject' }]
            : []),
        ...(status === 'admitted'
            ? [{ value: 'suspended', label: 'Suspend' }]
            : []),
    ];
    if (choices.length === 0) {
        return null;
    }

    return (
        <form
            className="flex flex-wrap items-end justify-end gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(url, { preserveScroll: true });
            }}
        >
            <SelectField
                label="Decision"
                value={form.data.decision}
                onChange={(v) => form.setData('decision', v)}
                options={choices}
                empty="Choose"
            />
            {form.data.decision !== '' && form.data.decision !== 'admitted' && (
                <TextField
                    label="Reason"
                    value={form.data.note}
                    onChange={(v) => form.setData('note', v)}
                    error={form.errors.note}
                />
            )}
            <Button
                type="submit"
                size="sm"
                disabled={form.processing || form.data.decision === ''}
            >
                Save
            </Button>
        </form>
    );
}

export function PoolForm({
    pool,
    categories,
    documentTypes,
    onDone,
}: {
    pool: Pool | null;
    categories: Option[];
    documentTypes: Option[];
    onDone: () => void;
}) {
    const form = useForm({
        name: pool?.name ?? '',
        category_id: pool?.category_id ?? '',
        description: pool?.description ?? '',
        admission_criteria: pool?.admission_criteria ?? '',
        required_document_types: pool?.required_document_types ?? [],
        status: pool?.status ?? 'open',
        valid_until: pool?.valid_until ?? '',
    });
    const errors = form.errors as Record<string, string>;

    return (
        <Panel>
            <PanelHeader title={pool ? `Change ${pool.name}` : 'New pool'} />
            <PanelBody>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (pool) {
                            form.put(update(pool.id).url, {
                                preserveScroll: true,
                                onSuccess: onDone,
                            });
                        } else {
                            form.post(store().url);
                        }
                    }}
                >
                    <Errors errors={errors.pool ? { pool: errors.pool } : {}} />
                    <div className="grid gap-3 sm:grid-cols-4">
                        <TextField
                            label="Name"
                            value={form.data.name}
                            onChange={(v) => form.setData('name', v)}
                            error={errors.name}
                        />
                        <SelectField
                            label="Category"
                            value={form.data.category_id}
                            onChange={(v) => form.setData('category_id', v)}
                            options={categories}
                            empty="Any"
                        />
                        <SelectField
                            label="Status"
                            value={form.data.status}
                            onChange={(v) => form.setData('status', v)}
                            options={[
                                {
                                    value: 'open',
                                    label: 'Open for applications',
                                },
                                { value: 'closed', label: 'Closed' },
                            ]}
                        />
                        <TextField
                            label="Open until"
                            type="date"
                            value={form.data.valid_until}
                            onChange={(v) => form.setData('valid_until', v)}
                        />
                    </div>
                    <TextArea
                        label="Description"
                        value={form.data.description}
                        onChange={(v) => form.setData('description', v)}
                        rows={2}
                    />
                    <TextArea
                        label="Admission criteria (published to suppliers)"
                        value={form.data.admission_criteria}
                        onChange={(v) => form.setData('admission_criteria', v)}
                        error={errors.admission_criteria}
                        rows={4}
                    />
                    <div className="grid gap-1">
                        <p className="text-sm font-medium">
                            Documents required
                        </p>
                        {documentTypes.map((t) => (
                            <Check
                                key={t.value}
                                label={t.label}
                                checked={form.data.required_document_types.includes(
                                    t.value,
                                )}
                                onChange={(on) =>
                                    form.setData(
                                        'required_document_types',
                                        on
                                            ? [
                                                  ...form.data
                                                      .required_document_types,
                                                  t.value,
                                              ]
                                            : form.data.required_document_types.filter(
                                                  (id) => id !== t.value,
                                              ),
                                    )
                                }
                            />
                        ))}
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
