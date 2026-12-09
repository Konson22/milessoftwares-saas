import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ModalButton } from '@/components/dialogs';
import {
    Checkbox,
    DataTable,
    Field,
    Select,
    TextArea,
    TextInput,
} from '@/components/ui';
import { minutesLabel } from '@/lib/format';
import { appUrl } from '@/lib/url';
import type { ResourceTypeSummary, RuleKey, ValueOption } from '@/types';

type Row = ResourceTypeSummary & { resources: number };

type Options = {
    kinds: ValueOption[];
    capacityModes: ValueOption[];
    hoursModes: ValueOption[];
    policies: ValueOption[];
    ruleLabels: Record<RuleKey, string>;
    workspaceRules: Record<RuleKey, number>;
};

type Props = Options & { types: Row[] };

const RULE_KEYS: RuleKey[] = [
    'min_duration_minutes',
    'max_duration_minutes',
    'min_notice_minutes',
    'max_advance_days',
    'buffer_minutes',
];

function ruleValue(key: RuleKey, value: number): string {
    return key === 'max_advance_days' ? `${value} days` : minutesLabel(value);
}

function label(options: ValueOption[], value: string | null): string {
    return options.find((o) => o.value === value)?.label ?? '—';
}

export default function ResourceTypes({ types, ...options }: Props) {
    return (
        <>
            <Head title="Resource types" />
            <PageHeader
                title="Resource types"
                actions={
                    <ModalButton
                        label="Add type"
                        size="default"
                        maxWidth="2xl"
                        title="New resource type"
                    >
                        {(close) => (
                            <TypeForm options={options} close={close} />
                        )}
                    </ModalButton>
                }
            />
            <p className="mb-3 max-w-3xl text-sm text-muted-foreground">
                Types group what people book (meeting rooms, vehicles,
                equipment) and give new resources their defaults: how they are
                booked, how opening hours apply, booking rules and the details
                each one records.
            </p>
            <Panel>
                <DataTable>
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Kind</th>
                            <th>Booked as</th>
                            <th>Hours</th>
                            <th>Own rules</th>
                            <th className="text-right">Resources</th>
                            <th>Status</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {types.length === 0 && (
                            <tr>
                                <td
                                    colSpan={8}
                                    className="py-6 text-center text-muted-foreground"
                                >
                                    No types yet. Add one, for example
                                    &ldquo;Meeting room&rdquo; or
                                    &ldquo;Vehicle&rdquo;.
                                </td>
                            </tr>
                        )}
                        {types.map((t) => (
                            <tr key={t.id}>
                                <td>
                                    <span className="font-medium">
                                        {t.name}
                                    </span>{' '}
                                    <span className="text-xs text-muted-foreground">
                                        {t.code}
                                    </span>
                                    {t.description && (
                                        <p className="text-xs text-muted-foreground">
                                            {t.description}
                                        </p>
                                    )}
                                    {t.fields.length > 0 && (
                                        <p className="text-xs text-muted-foreground">
                                            Records:{' '}
                                            {t.fields
                                                .map((f) => f.label)
                                                .join(', ')}
                                        </p>
                                    )}
                                </td>
                                <td>{t.kindLabel}</td>
                                <td>
                                    {label(
                                        options.capacityModes,
                                        t.capacityMode,
                                    )}
                                </td>
                                <td>
                                    {label(options.hoursModes, t.hoursMode)}
                                </td>
                                <td className="text-xs">
                                    {RULE_KEYS.filter(
                                        (k) => t.rules[k] !== undefined,
                                    )
                                        .map(
                                            (k) =>
                                                `${options.ruleLabels[k]}: ${ruleValue(k, t.rules[k] as number)}`,
                                        )
                                        .join('; ') || '—'}
                                </td>
                                <td className="text-right tabular-nums">
                                    <Link
                                        href={appUrl(`/resources?type=${t.id}`)}
                                        className="hover:underline"
                                    >
                                        {t.resources}
                                    </Link>
                                </td>
                                <td>{t.isActive ? 'Active' : 'Retired'}</td>
                                <td className="text-right whitespace-nowrap">
                                    <ModalButton
                                        label="Edit"
                                        variant="outline"
                                        maxWidth="2xl"
                                        title={`Edit ${t.name}`}
                                    >
                                        {(close) => (
                                            <TypeForm
                                                type={t}
                                                options={options}
                                                close={close}
                                            />
                                        )}
                                    </ModalButton>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </DataTable>
            </Panel>
        </>
    );
}

type FieldRow = { key: string; label: string; type: 'text' | 'number' };

function TypeForm({
    type,
    options,
    close,
}: {
    type?: Row;
    options: Options;
    close: () => void;
}) {
    const form = useForm({
        name: type?.name ?? '',
        code: type?.code ?? '',
        kind: type?.kind ?? 'space',
        description: type?.description ?? '',
        capacity_mode: type?.capacityMode ?? 'exclusive',
        hours_mode: type?.hoursMode ?? 'within_hours',
        approval_policy: type?.approvalPolicy ?? '',
        rules: { ...(type?.rules ?? {}) } as Partial<
            Record<RuleKey, number | ''>
        >,
        fields: (type?.fields ?? []) as FieldRow[],
        is_active: type?.isActive ?? true,
    });
    const d = form.data;
    const errors = form.errors as Record<string, string>;
    const setField = (i: number, patch: Partial<FieldRow>) =>
        form.setData(
            'fields',
            d.fields.map((f, j) => (j === i ? { ...f, ...patch } : f)),
        );

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                const opts = { preserveScroll: true, onSuccess: close };
                if (type) {
                    form.put(appUrl(`/resource-types/${type.id}`), opts);
                } else {
                    form.post(appUrl('/resource-types'), opts);
                }
            }}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <Field label="Name" required error={errors.name}>
                    <TextInput
                        value={d.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        placeholder="e.g. Vehicle"
                        required
                        maxLength={80}
                    />
                </Field>
                <Field label="Code" required error={errors.code}>
                    <TextInput
                        value={d.code}
                        onChange={(e) =>
                            form.setData('code', e.target.value.toLowerCase())
                        }
                        placeholder="e.g. vehicle"
                        required
                        maxLength={30}
                    />
                </Field>
                <Field
                    label="Kind"
                    required
                    error={errors.kind}
                    hint={type ? 'Fixed once created.' : undefined}
                >
                    <Select
                        value={d.kind}
                        disabled={type !== undefined}
                        onChange={(e) =>
                            form.setData('kind', e.target.value as Row['kind'])
                        }
                    >
                        {options.kinds.map((k) => (
                            <option key={k.value} value={k.value}>
                                {k.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field
                    label="New resources are booked"
                    error={errors.capacity_mode}
                >
                    <Select
                        value={d.capacity_mode}
                        onChange={(e) =>
                            form.setData(
                                'capacity_mode',
                                e.target.value as Row['capacityMode'],
                            )
                        }
                    >
                        {options.capacityModes.map((m) => (
                            <option key={m.value} value={m.value}>
                                {m.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label="Opening hours" error={errors.hours_mode}>
                    <Select
                        value={d.hours_mode}
                        onChange={(e) =>
                            form.setData(
                                'hours_mode',
                                e.target.value as Row['hoursMode'],
                            )
                        }
                    >
                        {options.hoursModes.map((m) => (
                            <option key={m.value} value={m.value}>
                                {m.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label="Default approval" error={errors.approval_policy}>
                    <Select
                        value={d.approval_policy}
                        onChange={(e) =>
                            form.setData('approval_policy', e.target.value)
                        }
                    >
                        <option value="">Workspace default</option>
                        {options.policies.map((p) => (
                            <option key={p.value} value={p.value}>
                                {p.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field
                    label="Description"
                    className="sm:col-span-2"
                    error={errors.description}
                >
                    <TextArea
                        value={d.description}
                        onChange={(e) =>
                            form.setData('description', e.target.value)
                        }
                    />
                </Field>
            </div>

            <fieldset className="grid gap-2 border p-3">
                <legend className="px-1 text-xs font-medium">
                    Booking rules (empty: the workspace setting, in grey)
                </legend>
                <div className="grid gap-3 sm:grid-cols-2">
                    {RULE_KEYS.map((key) => (
                        <Field
                            key={key}
                            label={options.ruleLabels[key]}
                            error={errors[`rules.${key}`]}
                        >
                            <TextInput
                                type="number"
                                min={0}
                                value={d.rules[key] ?? ''}
                                placeholder={String(
                                    options.workspaceRules[key],
                                )}
                                onChange={(e) =>
                                    form.setData('rules', {
                                        ...d.rules,
                                        [key]: e.target.value
                                            ? Number(e.target.value)
                                            : '',
                                    })
                                }
                            />
                        </Field>
                    ))}
                </div>
            </fieldset>

            <fieldset className="grid gap-2 border p-3">
                <legend className="px-1 text-xs font-medium">
                    Details each resource records (plate number, model, floor…)
                </legend>
                {d.fields.map((f, i) => (
                    <div key={i} className="flex flex-wrap items-end gap-2">
                        <Field
                            label="Detail"
                            className="min-w-48 flex-1"
                            error={errors[`fields.${i}.label`]}
                        >
                            <TextInput
                                value={f.label}
                                maxLength={60}
                                onChange={(e) =>
                                    setField(i, { label: e.target.value })
                                }
                                required
                            />
                        </Field>
                        <Field label="Kind of value">
                            <Select
                                value={f.type}
                                onChange={(e) =>
                                    setField(i, {
                                        type: e.target.value as
                                            'text' | 'number',
                                    })
                                }
                            >
                                <option value="text">Text</option>
                                <option value="number">Number</option>
                            </Select>
                        </Field>
                        <button
                            type="button"
                            className="grid size-8 place-items-center border bg-white text-red-700 hover:bg-red-50"
                            onClick={() =>
                                form.setData(
                                    'fields',
                                    d.fields.filter((_, j) => j !== i),
                                )
                            }
                            aria-label={`Remove ${f.label || 'detail'}`}
                        >
                            <Trash2 className="size-4" />
                        </button>
                    </div>
                ))}
                <div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={d.fields.length >= 12}
                        onClick={() =>
                            form.setData('fields', [
                                ...d.fields,
                                { key: '', label: '', type: 'text' },
                            ])
                        }
                    >
                        <Plus className="size-4" /> Add detail
                    </Button>
                </div>
            </fieldset>

            <Checkbox
                label="Active (new resources can be created with this type)"
                checked={d.is_active}
                onChange={(e) => form.setData('is_active', e.target.checked)}
            />
            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={close}>
                    Cancel
                </Button>
                <Button type="submit" disabled={form.processing}>
                    Save
                </Button>
            </div>
        </form>
    );
}
