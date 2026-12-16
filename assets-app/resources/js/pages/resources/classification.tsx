import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Badge, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { SpecFieldDef } from '@/components/spec-fields-editor';
import { SpecFieldsEditor, toRows } from '@/components/spec-fields-editor';
import { Toggle } from '@/components/work';
import * as resources from '@/routes/resources';
import * as categories from '@/routes/resources/categories';
import * as classification from '@/routes/resources/classification';
import * as subcategories from '@/routes/resources/subcategories';

type Sub = {
    id: string;
    name: string;
    code: string | null;
    description: string | null;
    fields: SpecFieldDef[];
    maintenanceIntervalDays: number | null;
    active: boolean;
    assets: number;
};

type Category = {
    id: string;
    name: string;
    code: string | null;
    icon: string | null;
    description: string | null;
    active: boolean;
    fields: SpecFieldDef[];
    subcategories: Sub[];
};

/**
 * Categories and subcategories (ADR-0040 O2, brief §9–§10). A subcategory
 * inherits its category's specification fields and adds its own; assets
 * keep the definitions they were registered with.
 */
export default function Classification({
    categories: rows,
}: {
    categories: Category[];
}) {
    return (
        <>
            <Head title="Categories and subcategories" />
            <PageHeader
                title="Categories and subcategories"
                description="Category → subcategory → individual assets. Specification fields set on a category apply to all its subcategories; a subcategory adds its own. Changing fields never changes assets already registered."
                actions={
                    <div className="flex flex-wrap gap-2">
                        <ActionButton
                            url={classification.preset().url}
                            label="Add the ICT category set"
                            variant="outline"
                            confirm="Add the example ICT categories and subcategories (ICT, network, printing, furniture, cooling, electrical, communication, power, security, vehicles)? Existing ones of the same name are left as they are."
                        />
                        <Button asChild variant="outline">
                            <Link href={resources.templates().url}>
                                Registration presets
                            </Link>
                        </Button>
                    </div>
                }
            />
            <div className="grid gap-4">
                {rows.map((c) => (
                    <Panel key={c.id}>
                        <PanelHeader
                            title={`${c.name}${c.code ? ` · ${c.code}` : ''}`}
                            description={c.description ?? undefined}
                        />
                        <PanelBody className="grid gap-3">
                            <div className="flex flex-wrap items-center gap-2 text-sm">
                                {!c.active && <Badge>Inactive</Badge>}
                                <span className="text-muted-foreground">
                                    {c.fields.length} category field(s):{' '}
                                    {c.fields.map((f) => f.label).join(', ') ||
                                        'none'}
                                </span>
                                <Toggle
                                    label="Category fields"
                                    variant="outline"
                                >
                                    {(done) => (
                                        <CategoryFields
                                            category={c}
                                            onDone={done}
                                        />
                                    )}
                                </Toggle>
                                <ActionButton
                                    url={categories.update(c.id).url}
                                    method="post"
                                    label={c.active ? 'Deactivate' : 'Activate'}
                                    variant="outline"
                                    data={{
                                        _method: 'put',
                                        name: c.name,
                                        active: c.active ? 0 : 1,
                                    }}
                                    confirm={
                                        c.active
                                            ? `Deactivate ${c.name}? Its assets keep it; no new asset can choose it.`
                                            : undefined
                                    }
                                />
                            </div>
                            <ul className="divide-y rounded-md border">
                                {c.subcategories.map((s) => (
                                    <li
                                        key={s.id}
                                        className="grid gap-1 px-3 py-2 text-sm"
                                    >
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium">
                                                {s.name}
                                            </span>
                                            {s.code && (
                                                <span className="text-muted-foreground">
                                                    {s.code}
                                                </span>
                                            )}
                                            {!s.active && (
                                                <Badge>Inactive</Badge>
                                            )}
                                            <span className="text-muted-foreground">
                                                {s.assets} asset(s) ·{' '}
                                                {s.fields.length} own field(s)
                                                {s.maintenanceIntervalDays
                                                    ? ` · service every ${s.maintenanceIntervalDays} days`
                                                    : ''}
                                            </span>
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            <Toggle
                                                label="Change"
                                                variant="outline"
                                            >
                                                {(done) => (
                                                    <SubForm
                                                        categoryId={c.id}
                                                        sub={s}
                                                        onDone={done}
                                                    />
                                                )}
                                            </Toggle>
                                            {s.assets === 0 && (
                                                <ActionButton
                                                    url={
                                                        subcategories.destroy(
                                                            s.id,
                                                        ).url
                                                    }
                                                    method="delete"
                                                    label="Remove"
                                                    variant="outline"
                                                    confirm={`Remove ${s.name}? No asset uses it.`}
                                                />
                                            )}
                                        </div>
                                    </li>
                                ))}
                                <li className="px-3 py-2">
                                    <Toggle
                                        label="Add a subcategory"
                                        variant="outline"
                                    >
                                        {(done) => (
                                            <SubForm
                                                categoryId={c.id}
                                                onDone={done}
                                            />
                                        )}
                                    </Toggle>
                                </li>
                            </ul>
                        </PanelBody>
                    </Panel>
                ))}
            </div>
        </>
    );
}

function CategoryFields({
    category,
    onDone,
}: {
    category: Category;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [rows, setRows] = useState(toRows(category.fields));
    const [code, setCode] = useState(category.code ?? '');
    const [icon, setIcon] = useState(category.icon ?? '');

    return (
        <form
            className="grid w-full gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                router.put(
                    categories.fields(category.id).url,
                    { fields: rows, code, icon },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <div className="grid gap-3 sm:grid-cols-3">
                <TextField
                    label="Category code"
                    value={code}
                    onChange={setCode}
                    error={errors.code}
                />
                <TextField
                    label="Icon name"
                    value={icon}
                    onChange={setIcon}
                    hint="A lucide icon name, such as laptop"
                />
            </div>
            <SpecFieldsEditor rows={rows} onChange={setRows} errors={errors} />
            <div>
                <Button type="submit">Save category fields</Button>
            </div>
        </form>
    );
}

function SubForm({
    categoryId,
    sub,
    onDone,
}: {
    categoryId: string;
    sub?: Sub;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        name: sub?.name ?? '',
        code: sub?.code ?? '',
        description: sub?.description ?? '',
        maintenance_interval_days: sub?.maintenanceIntervalDays
            ? String(sub.maintenanceIntervalDays)
            : '',
        active: sub?.active ?? true,
    });
    const [rows, setRows] = useState(toRows(sub?.fields ?? []));
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid w-full gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                const payload = {
                    ...data,
                    category_id: categoryId,
                    fields: rows,
                };
                const options = { preserveScroll: true, onSuccess: onDone };
                if (sub) {
                    router.put(
                        subcategories.update(sub.id).url,
                        payload,
                        options,
                    );
                } else {
                    router.post(subcategories.store().url, payload, options);
                }
            }}
        >
            <div className="grid gap-3 sm:grid-cols-3">
                <TextField
                    label="Name"
                    value={data.name}
                    onChange={(name) => set({ name })}
                    error={errors.name}
                />
                <TextField
                    label="Code"
                    value={data.code}
                    onChange={(code) => set({ code })}
                />
                <TextField
                    label="Service every (days)"
                    inputMode="numeric"
                    value={data.maintenance_interval_days}
                    onChange={(maintenance_interval_days) =>
                        set({ maintenance_interval_days })
                    }
                    error={errors.maintenance_interval_days}
                />
            </div>
            <TextArea
                label="Description"
                value={data.description}
                onChange={(description) => set({ description })}
                rows={2}
            />
            <SpecFieldsEditor rows={rows} onChange={setRows} errors={errors} />
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={data.active}
                    onChange={(e) => set({ active: e.target.checked })}
                />
                In use (new assets may choose it)
            </label>
            <div>
                <Button type="submit">Save subcategory</Button>
            </div>
        </form>
    );
}
