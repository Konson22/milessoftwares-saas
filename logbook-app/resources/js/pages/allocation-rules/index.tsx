import { Head, router, usePage } from '@inertiajs/react';
import { Scale } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import * as rulesRoutes from '@/routes/allocation-rules';

type Rule = {
    id: string;
    name: string;
    categoryId: string;
    category: string | null;
    subcategoryId: string | null;
    subcategory: string | null;
    scopeType: string;
    scopeId: string | null;
    scope: string;
    positionId: string | null;
    maxActive: number;
    allowExceptions: boolean;
    effectiveFrom: string;
    effectiveTo: string | null;
    version: number;
    notes: string | null;
    inForce: boolean;
};

type Props = {
    rules: Rule[];
    categories: Option[];
    subcategories: (Option & { categoryId: string })[];
    departments: Option[];
    branches: Option[];
    positions: Option[];
    can: { manage: boolean };
};

const SCOPES: Option[] = [
    { value: 'organization', label: 'Whole organization' },
    { value: 'branch', label: 'One branch' },
    { value: 'department', label: 'One department' },
];

/**
 * Allocation rules (ADR-0039 phase A, brief §13): how many assets of a
 * category one employee may hold at once. The count covers every branch.
 * A change is a new version from a later day; older versions stay listed.
 */
export default function AllocationRules(props: Props) {
    const { rules, can } = props;
    const current = rules.filter((r) => r.effectiveTo === null);
    const history = rules.filter((r) => r.effectiveTo !== null);

    return (
        <>
            <Head title="Allocation rules" />
            <PageHeader
                title="Allocation rules"
                description="Limits on how many assets of a category one employee holds at once, counted across every branch. Issuing over a limit is refused unless an approved policy exception covers it."
            />
            {can.manage && (
                <Panel>
                    <PanelHeader title="New rule" />
                    <PanelBody>
                        <RuleForm {...props} />
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                <PanelHeader title="Rules in force and planned" />
                {current.length === 0 ? (
                    <PanelBody>
                        <EmptyState icon={Scale} title="No allocation rules">
                            Without a rule, any number of assets may be issued
                            to one person.
                        </EmptyState>
                    </PanelBody>
                ) : (
                    <RuleTable rows={current} {...props} />
                )}
            </Panel>
            {history.length > 0 && (
                <Panel>
                    <PanelHeader title="Earlier versions" />
                    <RuleTable rows={history} {...props} readOnly />
                </Panel>
            )}
            <Panel>
                <PanelBody>
                    <p className="text-sm text-muted-foreground">
                        When several rules match a person, the most specific
                        decides: a department rule before a branch rule before
                        an organization rule; a rule for their position before
                        one for everyone; then the lowest limit. Shared-use
                        custody does not count against a personal limit.
                    </p>
                </PanelBody>
            </Panel>
        </>
    );
}

function RuleTable({
    rows,
    readOnly,
    ...props
}: Props & { rows: Rule[]; readOnly?: boolean }) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead className="text-left text-muted-foreground">
                    <tr>
                        <th className="px-4 py-2 font-medium">Rule</th>
                        <th className="px-4 py-2 font-medium">Category</th>
                        <th className="px-4 py-2 font-medium">Applies to</th>
                        <th className="px-4 py-2 font-medium">Limit</th>
                        <th className="px-4 py-2 font-medium">Dates</th>
                        <th className="px-4 py-2 font-medium" />
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r) => (
                        <tr key={r.id} className="border-t align-top">
                            <td className="px-4 py-2">
                                <div className="font-medium">{r.name}</div>
                                <div className="text-xs text-muted-foreground">
                                    Version {r.version}
                                </div>
                            </td>
                            <td className="px-4 py-2">
                                {r.category}
                                {r.subcategory && ` › ${r.subcategory}`}
                            </td>
                            <td className="px-4 py-2">
                                {r.scope}
                                {r.positionId && (
                                    <div className="text-xs text-muted-foreground">
                                        Position:{' '}
                                        {props.positions.find(
                                            (p) => p.value === r.positionId,
                                        )?.label ?? 'one position'}
                                    </div>
                                )}
                            </td>
                            <td className="px-4 py-2">
                                <span className="font-medium">
                                    {r.maxActive}
                                </span>{' '}
                                at once
                                <div className="mt-1">
                                    <Badge
                                        tone={
                                            r.allowExceptions
                                                ? 'info'
                                                : 'warning'
                                        }
                                    >
                                        {r.allowExceptions
                                            ? 'Exceptions allowed'
                                            : 'No exceptions'}
                                    </Badge>
                                </div>
                            </td>
                            <td className="px-4 py-2 whitespace-nowrap">
                                {r.effectiveFrom} → {r.effectiveTo ?? 'open'}
                                {r.inForce && (
                                    <div className="mt-1">
                                        <Badge tone="success">In force</Badge>
                                    </div>
                                )}
                            </td>
                            <td className="px-4 py-2">
                                {!readOnly && props.can.manage && (
                                    <div className="flex flex-wrap gap-2">
                                        <Toggle label="New version">
                                            {(done) => (
                                                <RuleForm
                                                    {...props}
                                                    revise={r}
                                                    onDone={done}
                                                />
                                            )}
                                        </Toggle>
                                        <ActionButton
                                            url={rulesRoutes.end(r.id).url}
                                            label="End"
                                            variant="outline"
                                            confirm={`End "${r.name}" today? Assets already issued stay with their holders.`}
                                        />
                                    </div>
                                )}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function RuleForm({
    categories,
    subcategories,
    departments,
    branches,
    positions,
    revise,
    onDone,
}: Props & { revise?: Rule; onDone?: () => void }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        category_id: revise?.categoryId ?? '',
        subcategory_id: revise?.subcategoryId ?? '',
        name: revise?.name ?? '',
        scope_type: revise?.scopeType ?? 'organization',
        scope_id: revise?.scopeId ?? '',
        position_id: revise?.positionId ?? '',
        max_active: String(revise?.maxActive ?? 1),
        allow_exceptions: revise?.allowExceptions ?? true,
        effective_from: '',
        notes: revise?.notes ?? '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                const options = {
                    preserveScroll: true,
                    onSuccess: () => onDone?.(),
                };
                if (revise) {
                    router.put(
                        rulesRoutes.revise(revise.id).url,
                        data,
                        options,
                    );
                } else {
                    router.post(rulesRoutes.store().url, data, options);
                }
            }}
        >
            {!revise && (
                <SelectField
                    label="Asset category"
                    value={data.category_id}
                    onChange={(category_id) => set({ category_id })}
                    options={categories}
                    empty="Choose…"
                    error={errors.category_id}
                />
            )}
            <SelectField
                label="Subcategory (optional)"
                value={data.subcategory_id}
                onChange={(subcategory_id) => set({ subcategory_id })}
                options={subcategories.filter(
                    (x) => x.categoryId === data.category_id,
                )}
                empty="The whole category"
                error={errors.subcategory_id}
            />
            <TextField
                label="Name"
                value={data.name}
                onChange={(name) => set({ name })}
                hint="For example: One laptop per employee."
                error={errors.name}
            />
            <SelectField
                label="Applies to"
                value={data.scope_type}
                onChange={(scope_type) => set({ scope_type, scope_id: '' })}
                options={SCOPES}
                error={errors.scope_type}
            />
            {data.scope_type !== 'organization' && (
                <SelectField
                    label={
                        data.scope_type === 'branch' ? 'Branch' : 'Department'
                    }
                    value={data.scope_id}
                    onChange={(scope_id) => set({ scope_id })}
                    options={
                        data.scope_type === 'branch' ? branches : departments
                    }
                    empty="Choose…"
                    error={errors.scope_id}
                />
            )}
            <SelectField
                label="Position (optional)"
                value={data.position_id}
                onChange={(position_id) => set({ position_id })}
                options={positions}
                empty="Everyone in scope"
                error={errors.position_id}
            />
            <TextField
                label="Most held at once"
                type="number"
                min="0"
                value={data.max_active}
                onChange={(max_active) => set({ max_active })}
                error={errors.max_active}
            />
            <TextField
                label={revise ? 'New version starts on' : 'Starts on'}
                type="date"
                value={data.effective_from}
                onChange={(effective_from) => set({ effective_from })}
                hint={
                    revise
                        ? 'After the current version started.'
                        : 'Today if left empty.'
                }
                error={errors.effective_from}
            />
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={data.allow_exceptions}
                    onChange={(e) =>
                        set({ allow_exceptions: e.target.checked })
                    }
                />
                Policy exceptions may be asked for
            </label>
            <TextArea
                label="Notes (optional)"
                value={data.notes}
                onChange={(notes) => set({ notes })}
                className="md:col-span-2"
            />
            {errors.rule && (
                <p className="text-sm text-destructive md:col-span-2">
                    {errors.rule}
                </p>
            )}
            <div className="md:col-span-2">
                <Button type="submit">
                    {revise ? 'Save as a new version' : 'Add rule'}
                </Button>
            </div>
        </form>
    );
}
