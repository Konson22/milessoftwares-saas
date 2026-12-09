import { Head, Link, useForm } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Checkbox,
    Field,
    Notice,
    Select,
    TextArea,
    TextInput,
} from '@/components/ui';
import { minutesLabel, WEEKDAYS } from '@/lib/format';
import { appUrl } from '@/lib/url';
import type { ResourceTypeSummary, RuleKey, ValueOption } from '@/types';

type ScheduleRow = {
    weekday: number;
    open: boolean;
    opens: string;
    closes: string;
};

type ResourceData = {
    id: number;
    resource_type_id: number;
    name: string;
    code: string;
    description: string | null;
    location: string | null;
    capacity_mode: 'exclusive' | 'pooled';
    quantity: number;
    seats: number | null;
    hours_mode: string;
    details: Record<string, string | number>;
    rules: Partial<Record<RuleKey, number>>;
    contact_name: string | null;
    contact_phone: string | null;
    contact_email: string | null;
    status: string;
    approval_policy: string;
    auto_approve_max_minutes: number | null;
    managers: string[];
    auto_approvers: string[];
    schedule: ScheduleRow[];
};

type TypeOption = ResourceTypeSummary & {
    effectiveRules: Record<RuleKey, number>;
};

type Props = {
    resource: ResourceData | null;
    initialType: number | null;
    types: TypeOption[];
    people: { id: string; name: string; role: string; canApprove: boolean }[];
    statuses: ValueOption[];
    policies: ValueOption[];
    capacityModes: ValueOption[];
    hoursModes: ValueOption[];
    ruleLabels: Record<RuleKey, string>;
    defaults: {
        approval_policy: string;
        working_days: number[];
        opens: string;
        closes: string;
    };
    canAdminister: boolean;
};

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

export default function ResourceForm({
    resource,
    initialType,
    types,
    people,
    statuses,
    policies,
    capacityModes,
    hoursModes,
    ruleLabels,
    defaults,
    canAdminister,
}: Props) {
    const firstType =
        types.find(
            (t) => t.id === (resource?.resource_type_id ?? initialType),
        ) ?? types[0];

    const form = useForm({
        resource_type_id: firstType?.id ?? 0,
        name: resource?.name ?? '',
        code: resource?.code ?? '',
        description: resource?.description ?? '',
        location: resource?.location ?? '',
        capacity_mode:
            resource?.capacity_mode ?? firstType?.capacityMode ?? 'exclusive',
        quantity: resource?.quantity ?? 1,
        seats: resource?.seats ?? ('' as number | ''),
        hours_mode:
            resource?.hours_mode ?? firstType?.hoursMode ?? 'within_hours',
        details: (resource?.details ?? {}) as Record<string, string | number>,
        rules: (resource?.rules ?? {}) as Partial<Record<RuleKey, number | ''>>,
        contact_name: resource?.contact_name ?? '',
        contact_phone: resource?.contact_phone ?? '',
        contact_email: resource?.contact_email ?? '',
        status: resource?.status ?? 'active',
        approval_policy:
            resource?.approval_policy ??
            firstType?.approvalPolicy ??
            defaults.approval_policy,
        auto_approve_max_minutes:
            resource?.auto_approve_max_minutes ?? ('' as number | ''),
        managers: resource?.managers ?? ([] as string[]),
        auto_approvers: resource?.auto_approvers ?? ([] as string[]),
        schedule:
            resource?.schedule ??
            WEEKDAYS.map((w) => ({
                weekday: w.value,
                open: defaults.working_days.includes(w.value),
                opens: defaults.opens,
                closes: defaults.closes,
            })),
    });
    const d = form.data;
    const errors = form.errors as Record<string, string>;
    const type = types.find((t) => t.id === d.resource_type_id) ?? firstType;
    // A resource keeps its kind: on edit, only types of the same kind.
    const choosable = resource
        ? types.filter((t) => t.kind === firstType?.kind)
        : types;
    const pooled = d.capacity_mode === 'pooled';

    const toggle = (key: 'managers' | 'auto_approvers', id: string) =>
        form.setData(
            key,
            d[key].includes(id)
                ? d[key].filter((x) => x !== id)
                : [...d[key], id],
        );
    const setRow = (i: number, patch: Partial<ScheduleRow>) =>
        form.setData(
            'schedule',
            d.schedule.map((r, j) => (j === i ? { ...r, ...patch } : r)),
        );
    const chooseType = (id: number) => {
        const t = types.find((x) => x.id === id);
        if (!t) {
            return;
        }
        form.setData((data) => ({
            ...data,
            resource_type_id: id,
            // New resources start from the type's defaults.
            ...(resource
                ? {}
                : {
                      capacity_mode: t.capacityMode,
                      hours_mode: t.hoursMode,
                      approval_policy:
                          t.approvalPolicy ?? defaults.approval_policy,
                  }),
        }));
    };

    if (!type) {
        return (
            <Notice>
                Create a resource type first.{' '}
                <Link href={appUrl('/resource-types')} className="underline">
                    Resource types
                </Link>
            </Notice>
        );
    }

    const back = resource
        ? appUrl(`/resources/${resource.id}`)
        : appUrl('/resources');

    return (
        <>
            <Head title={resource ? `Edit ${resource.name}` : 'Add resource'} />
            <PageHeader
                title={resource ? `Edit ${resource.name}` : 'Add resource'}
            />
            <form
                className="grid gap-3 xl:grid-cols-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (resource) {
                        form.put(appUrl(`/resources/${resource.id}`));
                    } else {
                        form.post(appUrl('/resources'));
                    }
                }}
            >
                <div className="grid content-start gap-3 xl:col-span-2">
                    <Panel>
                        <PanelHeader title="What it is" />
                        <PanelBody className="grid gap-3 sm:grid-cols-2">
                            <Field
                                label="Type"
                                required
                                error={errors.resource_type_id}
                                hint={type.description ?? type.kindLabel}
                            >
                                <Select
                                    value={d.resource_type_id}
                                    onChange={(e) =>
                                        chooseType(Number(e.target.value))
                                    }
                                >
                                    {choosable.map((t) => (
                                        <option key={t.id} value={t.id}>
                                            {t.name} ({t.kindLabel})
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            <Field label="Name" required error={errors.name}>
                                <TextInput
                                    value={d.name}
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                    required
                                    maxLength={120}
                                />
                            </Field>
                            <Field
                                label="Code"
                                required
                                error={errors.code}
                                hint="Short unique code, e.g. MCH or VEH-01"
                            >
                                <TextInput
                                    value={d.code}
                                    onChange={(e) =>
                                        form.setData(
                                            'code',
                                            e.target.value.toUpperCase(),
                                        )
                                    }
                                    required
                                    maxLength={30}
                                />
                            </Field>
                            <Field label="Location" error={errors.location}>
                                <TextInput
                                    value={d.location}
                                    onChange={(e) =>
                                        form.setData('location', e.target.value)
                                    }
                                />
                            </Field>
                            <Field
                                label="How it is booked"
                                error={errors.capacity_mode}
                                hint={
                                    resource
                                        ? 'Fixed once the resource exists.'
                                        : 'Several identical units: projectors, laptops, chairs.'
                                }
                            >
                                <Select
                                    value={d.capacity_mode}
                                    disabled={resource !== null}
                                    onChange={(e) =>
                                        form.setData(
                                            'capacity_mode',
                                            e.target.value as
                                                'exclusive' | 'pooled',
                                        )
                                    }
                                >
                                    {capacityModes.map((m) => (
                                        <option key={m.value} value={m.value}>
                                            {m.label}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            {pooled && (
                                <Field
                                    label="Number of units"
                                    required
                                    error={errors.quantity}
                                    hint={
                                        canAdminister
                                            ? undefined
                                            : 'Only an administrator changes the number of units.'
                                    }
                                >
                                    <TextInput
                                        type="number"
                                        min={1}
                                        max={10000}
                                        value={d.quantity}
                                        disabled={!canAdminister}
                                        onChange={(e) =>
                                            form.setData(
                                                'quantity',
                                                Number(e.target.value),
                                            )
                                        }
                                    />
                                </Field>
                            )}
                            {type.kind === 'space' && (
                                <Field
                                    label="Seats"
                                    error={errors.seats}
                                    hint="Requests for more people are refused."
                                >
                                    <TextInput
                                        type="number"
                                        min={1}
                                        value={d.seats}
                                        onChange={(e) =>
                                            form.setData(
                                                'seats',
                                                e.target.value
                                                    ? Number(e.target.value)
                                                    : '',
                                            )
                                        }
                                    />
                                </Field>
                            )}
                            {type.fields.map((f) => (
                                <Field
                                    key={f.key}
                                    label={f.label}
                                    error={errors[`details.${f.key}`]}
                                >
                                    <TextInput
                                        type={
                                            f.type === 'number'
                                                ? 'number'
                                                : 'text'
                                        }
                                        value={d.details[f.key] ?? ''}
                                        onChange={(e) =>
                                            form.setData('details', {
                                                ...d.details,
                                                [f.key]: e.target.value,
                                            })
                                        }
                                    />
                                </Field>
                            ))}
                            <Field
                                label="Description"
                                className="sm:col-span-2"
                                error={errors.description}
                            >
                                <TextArea
                                    value={d.description}
                                    onChange={(e) =>
                                        form.setData(
                                            'description',
                                            e.target.value,
                                        )
                                    }
                                />
                            </Field>
                            <Field
                                label="Contact person"
                                error={errors.contact_name}
                            >
                                <TextInput
                                    value={d.contact_name}
                                    onChange={(e) =>
                                        form.setData(
                                            'contact_name',
                                            e.target.value,
                                        )
                                    }
                                />
                            </Field>
                            <Field
                                label="Contact phone"
                                error={errors.contact_phone}
                            >
                                <TextInput
                                    value={d.contact_phone}
                                    onChange={(e) =>
                                        form.setData(
                                            'contact_phone',
                                            e.target.value,
                                        )
                                    }
                                />
                            </Field>
                            <Field
                                label="Contact e-mail"
                                error={errors.contact_email}
                            >
                                <TextInput
                                    type="email"
                                    value={d.contact_email}
                                    onChange={(e) =>
                                        form.setData(
                                            'contact_email',
                                            e.target.value,
                                        )
                                    }
                                />
                            </Field>
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title="Opening hours"
                            description="When the resource can be used, collected or returned."
                        />
                        <PanelBody className="grid gap-3">
                            <Field
                                label="How the hours apply"
                                error={errors.hours_mode}
                            >
                                <Select
                                    value={d.hours_mode}
                                    onChange={(e) =>
                                        form.setData(
                                            'hours_mode',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {hoursModes.map((m) => (
                                        <option key={m.value} value={m.value}>
                                            {m.label}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            {d.hours_mode !== 'always' && (
                                <div className="grid gap-1">
                                    {d.schedule.map((row, i) => (
                                        <div
                                            key={row.weekday}
                                            className="flex flex-wrap items-center gap-3 border-b py-1 last:border-0"
                                        >
                                            <Checkbox
                                                className="w-32"
                                                label={
                                                    WEEKDAYS[row.weekday - 1]
                                                        .long
                                                }
                                                checked={row.open}
                                                onChange={(e) =>
                                                    setRow(i, {
                                                        open: e.target.checked,
                                                    })
                                                }
                                            />
                                            <TextInput
                                                type="time"
                                                step={900}
                                                className="w-28"
                                                value={row.opens}
                                                disabled={!row.open}
                                                onChange={(e) =>
                                                    setRow(i, {
                                                        opens: e.target.value,
                                                    })
                                                }
                                                aria-label={`${WEEKDAYS[row.weekday - 1].long} opens`}
                                            />
                                            <span className="text-muted-foreground">
                                                to
                                            </span>
                                            <TextInput
                                                type="time"
                                                step={900}
                                                className="w-28"
                                                value={row.closes}
                                                disabled={!row.open}
                                                onChange={(e) =>
                                                    setRow(i, {
                                                        closes: e.target.value,
                                                    })
                                                }
                                                aria-label={`${WEEKDAYS[row.weekday - 1].long} closes`}
                                            />
                                            {(errors[`schedule.${i}.closes`] ||
                                                errors[
                                                    `schedule.${i}.opens`
                                                ]) && (
                                                <span className="text-xs text-red-700">
                                                    {errors[
                                                        `schedule.${i}.closes`
                                                    ] ??
                                                        errors[
                                                            `schedule.${i}.opens`
                                                        ]}
                                                </span>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title="Booking rules"
                            description="Leave a rule empty to use the type's value (shown in grey)."
                        />
                        <PanelBody className="grid gap-3 sm:grid-cols-2">
                            {RULE_KEYS.map((key) => (
                                <Field
                                    key={key}
                                    label={ruleLabels[key]}
                                    error={errors[`rules.${key}`]}
                                    hint={`Type: ${ruleValue(key, type.effectiveRules[key])}`}
                                >
                                    <TextInput
                                        type="number"
                                        min={0}
                                        value={d.rules[key] ?? ''}
                                        placeholder={String(
                                            type.effectiveRules[key],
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
                        </PanelBody>
                    </Panel>
                </div>

                <div className="grid content-start gap-3">
                    <Panel>
                        <PanelHeader title="Status and approval" />
                        <PanelBody className="grid gap-3">
                            {!canAdminister && (
                                <Notice>
                                    Only a system administrator can change the
                                    status, approval policy and managers.
                                </Notice>
                            )}
                            <Field label="Status" error={errors.status}>
                                <Select
                                    value={d.status}
                                    onChange={(e) =>
                                        form.setData('status', e.target.value)
                                    }
                                    disabled={!canAdminister}
                                >
                                    {statuses.map((s) => (
                                        <option key={s.value} value={s.value}>
                                            {s.label}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            <Field
                                label="Approval policy"
                                error={errors.approval_policy}
                            >
                                <Select
                                    value={d.approval_policy}
                                    onChange={(e) =>
                                        form.setData(
                                            'approval_policy',
                                            e.target.value,
                                        )
                                    }
                                    disabled={!canAdminister}
                                >
                                    {policies.map((p) => (
                                        <option key={p.value} value={p.value}>
                                            {p.label}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            {d.approval_policy === 'authorized' && (
                                <Field
                                    label="Automatic approval only up to (minutes)"
                                    hint="Leave empty for no limit. Longer requests wait for a manager."
                                    error={errors.auto_approve_max_minutes}
                                >
                                    <TextInput
                                        type="number"
                                        min={15}
                                        value={d.auto_approve_max_minutes}
                                        disabled={!canAdminister}
                                        onChange={(e) =>
                                            form.setData(
                                                'auto_approve_max_minutes',
                                                e.target.value
                                                    ? Number(e.target.value)
                                                    : '',
                                            )
                                        }
                                    />
                                </Field>
                            )}
                        </PanelBody>
                    </Panel>
                    <Panel>
                        <PanelHeader
                            title="Resource managers"
                            description="Receive and decide requests for this resource"
                        />
                        <PanelBody className="grid max-h-64 gap-1 overflow-y-auto">
                            {people
                                .filter((p) => p.canApprove)
                                .map((p) => (
                                    <Checkbox
                                        key={p.id}
                                        label={
                                            <span>
                                                {p.name}{' '}
                                                <span className="text-xs text-muted-foreground">
                                                    {p.role}
                                                </span>
                                            </span>
                                        }
                                        checked={d.managers.includes(p.id)}
                                        disabled={!canAdminister}
                                        onChange={() =>
                                            toggle('managers', p.id)
                                        }
                                    />
                                ))}
                        </PanelBody>
                    </Panel>
                    {d.approval_policy === 'authorized' && (
                        <Panel>
                            <PanelHeader
                                title="Approved automatically for"
                                description="Requests from these people are confirmed at once"
                            />
                            <PanelBody className="grid max-h-64 gap-1 overflow-y-auto">
                                {people.map((p) => (
                                    <Checkbox
                                        key={p.id}
                                        label={
                                            <span>
                                                {p.name}{' '}
                                                <span className="text-xs text-muted-foreground">
                                                    {p.role}
                                                </span>
                                            </span>
                                        }
                                        checked={d.auto_approvers.includes(
                                            p.id,
                                        )}
                                        disabled={!canAdminister}
                                        onChange={() =>
                                            toggle('auto_approvers', p.id)
                                        }
                                    />
                                ))}
                            </PanelBody>
                        </Panel>
                    )}
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {resource ? 'Save resource' : 'Create resource'}
                        </Button>
                        <Link
                            href={back}
                            className="inline-flex h-8 items-center border bg-white px-3 text-sm hover:bg-accent"
                        >
                            Cancel
                        </Link>
                    </div>
                </div>
            </form>
        </>
    );
}
