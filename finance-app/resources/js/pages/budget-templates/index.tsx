import { Form, Head } from '@inertiajs/react';
import { Target } from 'lucide-react';
import { useState } from 'react';
import { Field, Select } from '@/components/field';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { apply, store, version } from '@/routes/budget-templates';

type Option = { id: string; label: string };
type Line = {
    accountId: string;
    account: string;
    category: string;
    share: number;
    indirect: boolean;
};
type Template = {
    id: string;
    name: string;
    version: number;
    active: boolean;
    donor: string | null;
    donorId: string | null;
    indirectLimit: number | null;
    notes: string | null;
    lines: Line[];
};
type Props = {
    templates: Template[];
    accounts: Option[];
    donors: { id: string; name: string }[];
    years: Option[];
    scopes: { kind: string; label: string; options: Option[] }[];
};

/**
 * The template's fields and its category rows. Shares are percentages and
 * must make 100.
 */
function TemplateFields({
    prefix,
    start,
    accounts,
    donors,
    errors,
    fixedName,
}: {
    prefix: string;
    start?: Template;
    accounts: Option[];
    donors: Props['donors'];
    errors: Record<string, string>;
    fixedName?: boolean;
}) {
    const [rows, setRows] = useState<Line[]>(
        start?.lines ?? [
            {
                accountId: '',
                account: '',
                category: '',
                share: 0,
                indirect: false,
            },
        ],
    );

    return (
        <div className="grid gap-3">
            <div className="grid gap-3 sm:grid-cols-4">
                <Field id={`${prefix}-name`} label="Name" error={errors.name}>
                    <Input
                        id={`${prefix}-name`}
                        name="name"
                        required
                        maxLength={100}
                        defaultValue={start?.name}
                        readOnly={fixedName}
                    />
                </Field>
                <Field
                    id={`${prefix}-donor`}
                    label="Donor"
                    error={errors.donor_id}
                >
                    <Select
                        id={`${prefix}-donor`}
                        name="donor_id"
                        defaultValue={start?.donorId ?? ''}
                    >
                        <option value="">Any donor</option>
                        {donors.map((donor) => (
                            <option key={donor.id} value={donor.id}>
                                {donor.name}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field
                    id={`${prefix}-limit`}
                    label="Indirect costs at most (%)"
                    error={errors.indirect_limit}
                >
                    <Input
                        id={`${prefix}-limit`}
                        name="indirect_limit"
                        inputMode="decimal"
                        defaultValue={start?.indirectLimit ?? ''}
                    />
                </Field>
                <Field
                    id={`${prefix}-notes`}
                    label="Notes"
                    error={errors.notes}
                >
                    <Input
                        id={`${prefix}-notes`}
                        name="notes"
                        maxLength={2000}
                        defaultValue={start?.notes ?? ''}
                    />
                </Field>
            </div>
            {errors.lines && (
                <p className="text-sm text-destructive">{errors.lines}</p>
            )}
            {rows.map((row, i) => (
                <div
                    key={i}
                    className="grid items-end gap-3 sm:grid-cols-[2fr_2fr_8rem_auto_auto]"
                >
                    <Field
                        id={`${prefix}-a${i}`}
                        label={i === 0 ? 'Expense account' : ''}
                    >
                        <Select
                            id={`${prefix}-a${i}`}
                            name={`lines[${i}][account_id]`}
                            required
                            defaultValue={row.accountId}
                        >
                            <option value="">Choose…</option>
                            {accounts.map((account) => (
                                <option key={account.id} value={account.id}>
                                    {account.label}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field
                        id={`${prefix}-c${i}`}
                        label={i === 0 ? 'Donor category' : ''}
                    >
                        <Input
                            id={`${prefix}-c${i}`}
                            name={`lines[${i}][category]`}
                            required
                            maxLength={100}
                            defaultValue={row.category}
                        />
                    </Field>
                    <Field
                        id={`${prefix}-s${i}`}
                        label={i === 0 ? 'Share (%)' : ''}
                    >
                        <Input
                            id={`${prefix}-s${i}`}
                            name={`lines[${i}][share]`}
                            required
                            inputMode="decimal"
                            defaultValue={row.share || ''}
                        />
                    </Field>
                    <label className="flex items-center gap-2 pb-2 text-sm">
                        <input
                            type="hidden"
                            name={`lines[${i}][indirect]`}
                            value="0"
                        />
                        <input
                            type="checkbox"
                            name={`lines[${i}][indirect]`}
                            value="1"
                            defaultChecked={row.indirect}
                        />
                        Indirect
                    </label>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        disabled={rows.length === 1}
                        onClick={() => setRows(rows.filter((_, n) => n !== i))}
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
                        setRows([
                            ...rows,
                            {
                                accountId: '',
                                account: '',
                                category: '',
                                share: 0,
                                indirect: false,
                            },
                        ])
                    }
                >
                    Add category
                </Button>
            </div>
        </div>
    );
}

/**
 * Donor budget layouts, reusable and versioned. Using one makes a draft budget,
 * which then goes through the usual budget approval.
 */
export default function BudgetTemplates({
    templates,
    accounts,
    donors,
    years,
    scopes,
}: Props) {
    const [adding, setAdding] = useState(false);
    const [using, setUsing] = useState<string | null>(null);
    const [revising, setRevising] = useState<string | null>(null);

    return (
        <>
            <Head title="Budget templates" />
            <PageHeader
                title="Budget templates"
                description="A donor's budget categories as shares of a total, with an optional limit on indirect costs. Use one to start a budget for a year, project or grant. Changing a template makes a new version and keeps the old one."
                actions={
                    <Button onClick={() => setAdding(!adding)}>
                        New template
                    </Button>
                }
            />
            {adding && (
                <Panel className="mb-3">
                    <PanelHeader title="New template" />
                    <PanelBody>
                        <Form
                            {...store.form()}
                            onSuccess={() => setAdding(false)}
                            className="grid gap-3"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <TemplateFields
                                        prefix="new"
                                        accounts={accounts}
                                        donors={donors}
                                        errors={errors}
                                    />
                                    <div>
                                        <Button disabled={processing}>
                                            Save template
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            {templates.length === 0 && !adding && (
                <EmptyState icon={Target} title="No templates yet" />
            )}
            {templates.map((template) => (
                <Panel key={template.id} className="mb-3">
                    <PanelHeader
                        title={`${template.name} · version ${template.version}`}
                        actions={
                            <span className="flex items-center gap-2">
                                {!template.active && (
                                    <StatusBadge tone="neutral">
                                        Set aside
                                    </StatusBadge>
                                )}
                                {template.active && (
                                    <>
                                        <Button
                                            size="sm"
                                            onClick={() =>
                                                setUsing(
                                                    using === template.id
                                                        ? null
                                                        : template.id,
                                                )
                                            }
                                        >
                                            Use
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                setRevising(
                                                    revising === template.id
                                                        ? null
                                                        : template.id,
                                                )
                                            }
                                        >
                                            New version
                                        </Button>
                                    </>
                                )}
                            </span>
                        }
                    />
                    <PanelBody>
                        <p className="mb-2 text-sm text-muted-foreground">
                            {template.donor ?? 'Any donor'}
                            {template.indirectLimit !== null &&
                                ` · indirect costs at most ${template.indirectLimit}%`}
                        </p>
                        <ul className="text-sm">
                            {template.lines.map((line, i) => (
                                <li
                                    key={i}
                                    className="flex justify-between border-b py-1"
                                >
                                    <span>
                                        {line.category}{' '}
                                        <span className="text-muted-foreground">
                                            {line.account}
                                            {line.indirect && ' · indirect'}
                                        </span>
                                    </span>
                                    <span className="tabular-nums">
                                        {line.share}%
                                    </span>
                                </li>
                            ))}
                        </ul>
                        {using === template.id && (
                            <Form
                                {...apply.form(template.id)}
                                className="mt-3 grid gap-3 sm:grid-cols-5"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <Field
                                            id={`y-${template.id}`}
                                            label="Year"
                                            error={errors.fiscal_year_id}
                                        >
                                            <Select
                                                id={`y-${template.id}`}
                                                name="fiscal_year_id"
                                                required
                                            >
                                                {years.map((year) => (
                                                    <option
                                                        key={year.id}
                                                        value={year.id}
                                                    >
                                                        {year.label}
                                                    </option>
                                                ))}
                                            </Select>
                                        </Field>
                                        <Field
                                            id={`n-${template.id}`}
                                            label="Budget name"
                                            error={errors.name}
                                        >
                                            <Input
                                                id={`n-${template.id}`}
                                                name="name"
                                                required
                                                maxLength={100}
                                            />
                                        </Field>
                                        <Field
                                            id={`s-${template.id}`}
                                            label="For"
                                            error={errors.scope_id}
                                        >
                                            <Select
                                                id={`s-${template.id}`}
                                                name="scope_id"
                                                defaultValue=""
                                            >
                                                <option value="">
                                                    The whole organization
                                                </option>
                                                {scopes
                                                    .filter(
                                                        (scope) =>
                                                            scope.options
                                                                .length > 0,
                                                    )
                                                    .map((scope) => (
                                                        <optgroup
                                                            key={scope.kind}
                                                            label={scope.label}
                                                        >
                                                            {scope.options.map(
                                                                (option) => (
                                                                    <option
                                                                        key={
                                                                            option.id
                                                                        }
                                                                        value={
                                                                            option.id
                                                                        }
                                                                    >
                                                                        {
                                                                            option.label
                                                                        }
                                                                    </option>
                                                                ),
                                                            )}
                                                        </optgroup>
                                                    ))}
                                            </Select>
                                        </Field>
                                        <Field
                                            id={`t-${template.id}`}
                                            label="Total to spread"
                                            error={
                                                errors.total ?? errors.template
                                            }
                                        >
                                            <Input
                                                id={`t-${template.id}`}
                                                name="total"
                                                required
                                                inputMode="decimal"
                                            />
                                        </Field>
                                        <div className="self-end">
                                            <Button disabled={processing}>
                                                Make budget
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        )}
                        {revising === template.id && (
                            <Form
                                {...version.form(template.id)}
                                onSuccess={() => setRevising(null)}
                                className="mt-3 grid gap-3"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <TemplateFields
                                            prefix={`v-${template.id}`}
                                            start={template}
                                            accounts={accounts}
                                            donors={donors}
                                            errors={errors}
                                            fixedName
                                        />
                                        <div>
                                            <Button disabled={processing}>
                                                Save as new version
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        )}
                    </PanelBody>
                </Panel>
            ))}
        </>
    );
}
