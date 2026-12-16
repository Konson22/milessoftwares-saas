import { Head, router, usePage } from '@inertiajs/react';
import { UserCheck } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { useConfirm } from '@/components/dialogs';
import { Check, SelectField, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import { end, index, store } from '@/routes/assignments';
import {
    store as storeCategory,
    update as updateCategory,
} from '@/routes/categories';

type Option = { value: string; label: string };

type Assignment = {
    id: string;
    sheet: { id: string; label: string };
    type: string;
    typeLabel: string;
    label: string;
    startsOn: string;
    endsOn: string | null;
    note: string | null;
    ended: boolean;
    by: string;
};

type ScheduleRow = {
    id: string;
    sheet: string;
    responsibility: string;
    responsibilityLabel: string;
    times: number;
    paused: boolean;
    today: string[];
};

type Category = {
    id: string;
    name: string;
    description: string | null;
    active: boolean;
    starter: boolean;
};

type Props = {
    filters: { sheet: string | null; ended: boolean };
    assignments: Assignment[];
    schedules: ScheduleRow[];
    sheets: Option[];
    types: Option[];
    targets: Record<string, Option[]>;
    categories: Category[];
};

/**
 * Who log sheets are for (ADR-0037 A9). An assignment narrows who an
 * expected entry is for; who may write is still the logbook's access.
 */
export default function Assignments({
    filters,
    assignments,
    schedules,
    sheets,
    types,
    targets,
    categories,
}: Props) {
    const confirm = useConfirm();
    const filter = (patch: Partial<Props['filters']>) =>
        router.get(
            index().url,
            {
                sheet: (patch.sheet ?? filters.sheet) || undefined,
                ended: (patch.ended ?? filters.ended) ? 1 : undefined,
            },
            { preserveState: true, preserveScroll: true },
        );

    return (
        <>
            <Head title="Assignments" />
            <PageHeader
                title="Assignments"
                description="Who each log sheet is for: people, departments, positions, the custodians or operators of its assets, or assets and shifts. A schedule's responsibility turns them into expected entries."
            />
            <div className="mb-4 flex flex-wrap items-end gap-3">
                <SelectField
                    label="Log sheet"
                    value={filters.sheet ?? ''}
                    onChange={(sheet) => filter({ sheet })}
                    options={sheets}
                    empty="Every log sheet"
                    className="w-80"
                />
                <Check
                    label="Show ended assignments"
                    checked={filters.ended}
                    onChange={(ended) => filter({ ended })}
                />
            </div>
            <div className="mb-4">
                <Toggle label="Assign a log sheet">
                    {(close) => (
                        <AssignForm
                            sheets={sheets}
                            types={types}
                            targets={targets}
                            initialSheet={filters.sheet ?? ''}
                            onDone={close}
                        />
                    )}
                </Toggle>
            </div>
            <Panel className="mb-6">
                <PanelHeader title={`Assignments (${assignments.length})`} />
                {assignments.length === 0 ? (
                    <EmptyState icon={UserCheck} title="No assignments">
                        Without assignments a schedule expects one entry from
                        anyone who writes on the sheet, as before.
                    </EmptyState>
                ) : (
                    <ul className="divide-y">
                        {assignments.map((a) => (
                            <li
                                key={a.id}
                                className="flex flex-wrap items-start justify-between gap-2 px-4 py-3 text-sm"
                            >
                                <div>
                                    <p className="font-medium">{a.label}</p>
                                    <p className="text-muted-foreground">
                                        {a.sheet.label} · {a.typeLabel} · from{' '}
                                        {a.startsOn}
                                        {a.endsOn ? ` to ${a.endsOn}` : ''} · by{' '}
                                        {a.by}
                                    </p>
                                    {a.note && (
                                        <p className="text-muted-foreground">
                                            {a.note}
                                        </p>
                                    )}
                                </div>
                                {a.ended ? (
                                    <span className="text-muted-foreground">
                                        Ended
                                    </span>
                                ) : (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={async () => {
                                            const ok = await confirm({
                                                title: `End this assignment?`,
                                                message: `${a.sheet.label} will no longer be expected from ${a.label} from today. The assignment stays in the history.`,
                                                confirmLabel: 'End assignment',
                                            });
                                            if (ok) {
                                                router.post(
                                                    end(a.id).url,
                                                    {},
                                                    { preserveScroll: true },
                                                );
                                            }
                                        }}
                                    >
                                        End
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
            <Panel className="mb-6">
                <PanelHeader title="What the schedules expect today" />
                {schedules.length === 0 ? (
                    <p className="px-4 py-3 text-sm text-muted-foreground">
                        No running schedules
                        {filters.sheet ? ' on this log sheet' : ''}.
                    </p>
                ) : (
                    <ul className="divide-y">
                        {schedules.map((s) => (
                            <li key={s.id} className="px-4 py-3 text-sm">
                                <p className="font-medium">
                                    {s.sheet}
                                    {s.paused && (
                                        <span className="font-normal text-muted-foreground">
                                            {' '}
                                            (paused)
                                        </span>
                                    )}
                                </p>
                                <p className="text-muted-foreground">
                                    {s.responsibilityLabel}
                                    {s.times > 1
                                        ? ` · ${s.times} times a day`
                                        : ''}
                                </p>
                                <p className="mt-1">
                                    {s.today.length === 0
                                        ? 'Nothing expected: nobody or nothing is assigned for this responsibility.'
                                        : `${s.today.length * s.times} expected ${s.today.length * s.times === 1 ? 'entry' : 'entries'}: ${s.today.join('; ')}`}
                                </p>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
            <Categories categories={categories} />
        </>
    );
}

function AssignForm({
    sheets,
    types,
    targets,
    initialSheet,
    onDone,
}: {
    sheets: Option[];
    types: Option[];
    targets: Record<string, Option[]>;
    initialSheet: string;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        sheet: initialSheet,
        target_type: 'user',
        target_id: '',
        starts_on: '',
        ends_on: '',
        note: '',
    });
    const set = (patch: Partial<typeof data>) => setData({ ...data, ...patch });
    const needsTarget = !['custodian', 'operator'].includes(data.target_type);

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                if (data.sheet === '') {
                    return;
                }
                router.post(
                    store(data.sheet).url,
                    {
                        target_type: data.target_type,
                        target_id: needsTarget ? data.target_id : null,
                        starts_on: data.starts_on || null,
                        ends_on: data.ends_on || null,
                        note: data.note || null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="Log sheet"
                value={data.sheet}
                onChange={(sheet) => set({ sheet })}
                options={sheets}
                empty="Choose a log sheet"
            />
            <SelectField
                label="For"
                value={data.target_type}
                onChange={(target_type) => set({ target_type, target_id: '' })}
                options={types}
                error={errors.target_type}
            />
            {needsTarget && (
                <SelectField
                    label="Which"
                    value={data.target_id}
                    onChange={(target_id) => set({ target_id })}
                    options={targets[data.target_type] ?? []}
                    empty="Choose"
                    error={errors.target_id}
                />
            )}
            <TextField
                label="From"
                type="date"
                value={data.starts_on}
                onChange={(starts_on) => set({ starts_on })}
                hint="Empty: from today."
                error={errors.starts_on}
            />
            <TextField
                label="Until (optional)"
                type="date"
                value={data.ends_on}
                onChange={(ends_on) => set({ ends_on })}
                error={errors.ends_on}
            />
            <TextField
                label="Note (optional)"
                value={data.note}
                onChange={(note) => set({ note })}
                className="sm:col-span-2"
            />
            <div className="sm:col-span-2">
                <Button type="submit" disabled={data.sheet === ''}>
                    Assign
                </Button>
            </div>
        </form>
    );
}

function Categories({ categories }: { categories: Category[] }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [name, setName] = useState('');
    const [editing, setEditing] = useState<string | null>(null);
    const [draft, setDraft] = useState({ name: '', active: true });

    return (
        <Panel>
            <PanelHeader title="Logsheet categories" />
            <p className="px-4 pt-3 text-sm text-muted-foreground">
                Categories organise and filter logsheets and log sheets. Rename
                or hide one; logsheets keep the category they have.
            </p>
            <form
                className="flex flex-wrap items-end gap-3 px-4 py-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    router.post(
                        storeCategory().url,
                        { name },
                        {
                            preserveScroll: true,
                            onSuccess: () => setName(''),
                        },
                    );
                }}
            >
                <TextField
                    label="New category"
                    value={name}
                    onChange={setName}
                    error={editing === null ? errors.name : undefined}
                    className="w-72"
                />
                <Button type="submit" disabled={name.trim() === ''}>
                    Add
                </Button>
            </form>
            <ul className="divide-y border-t">
                {categories.map((c) => (
                    <li key={c.id} className="px-4 py-2 text-sm">
                        {editing === c.id ? (
                            <form
                                className="flex flex-wrap items-end gap-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    router.put(
                                        updateCategory(c.id).url,
                                        draft,
                                        {
                                            preserveScroll: true,
                                            onSuccess: () => setEditing(null),
                                        },
                                    );
                                }}
                            >
                                <TextField
                                    label="Name"
                                    value={draft.name}
                                    onChange={(n) =>
                                        setDraft({ ...draft, name: n })
                                    }
                                    error={errors.name}
                                    className="w-72"
                                />
                                <Check
                                    label="In use"
                                    checked={draft.active}
                                    onChange={(active) =>
                                        setDraft({ ...draft, active })
                                    }
                                />
                                <Button type="submit" size="sm">
                                    Save
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setEditing(null)}
                                >
                                    Cancel
                                </Button>
                            </form>
                        ) : (
                            <div className="flex items-center justify-between gap-2">
                                <span
                                    className={
                                        c.active ? '' : 'text-muted-foreground'
                                    }
                                >
                                    {c.name}
                                    {!c.active && ' (hidden)'}
                                </span>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => {
                                        setDraft({
                                            name: c.name,
                                            active: c.active,
                                        });
                                        setEditing(c.id);
                                    }}
                                >
                                    Change
                                </Button>
                            </div>
                        )}
                    </li>
                ))}
            </ul>
        </Panel>
    );
}
