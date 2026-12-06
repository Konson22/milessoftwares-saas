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
import { WEEKDAYS } from '@/lib/format';
import { appUrl } from '@/lib/url';

type ScheduleRow = {
    weekday: number;
    open: boolean;
    opens: string;
    closes: string;
};

type HallData = {
    id: number;
    name: string;
    code: string;
    description: string | null;
    location: string | null;
    capacity: number;
    contact_name: string | null;
    contact_phone: string | null;
    contact_email: string | null;
    status: string;
    approval_policy: string;
    auto_approve_max_minutes: number | null;
    managers: string[];
    auto_approvers: string[];
    schedule: ScheduleRow[];
    equipment: Record<number, number>;
};

type Props = {
    hall: HallData | null;
    equipment: { id: number; name: string; countable: boolean }[];
    people: { id: string; name: string; role: string; canApprove: boolean }[];
    statuses: { value: string; label: string }[];
    policies: { value: string; label: string }[];
    defaults: {
        approval_policy: string;
        working_days: number[];
        opens: string;
        closes: string;
    };
    canAdminister: boolean;
};

export default function HallForm({
    hall,
    equipment,
    people,
    statuses,
    policies,
    defaults,
    canAdminister,
}: Props) {
    const form = useForm({
        name: hall?.name ?? '',
        code: hall?.code ?? '',
        description: hall?.description ?? '',
        location: hall?.location ?? '',
        capacity: hall?.capacity ?? 10,
        contact_name: hall?.contact_name ?? '',
        contact_phone: hall?.contact_phone ?? '',
        contact_email: hall?.contact_email ?? '',
        status: hall?.status ?? 'active',
        approval_policy: hall?.approval_policy ?? defaults.approval_policy,
        auto_approve_max_minutes:
            hall?.auto_approve_max_minutes ?? ('' as number | ''),
        managers: hall?.managers ?? ([] as string[]),
        auto_approvers: hall?.auto_approvers ?? ([] as string[]),
        schedule:
            hall?.schedule ??
            WEEKDAYS.map((w) => ({
                weekday: w.value,
                open: defaults.working_days.includes(w.value),
                opens: defaults.opens,
                closes: defaults.closes,
            })),
        equipment: (hall?.equipment ?? {}) as Record<number, number>,
    });
    const d = form.data;
    const errors = form.errors as Record<string, string>;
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

    return (
        <>
            <Head title={hall ? `Edit ${hall.name}` : 'Add hall'} />
            <PageHeader
                title={hall ? `Edit ${hall.name}` : 'Add meeting hall'}
            />
            <form
                className="grid gap-3 xl:grid-cols-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (hall) {
                        form.put(appUrl(`/halls/${hall.id}`));
                    } else {
                        form.post(appUrl('/halls'));
                    }
                }}
            >
                <div className="grid content-start gap-3 xl:col-span-2">
                    <Panel>
                        <PanelHeader title="Hall" />
                        <PanelBody className="grid gap-3 sm:grid-cols-2">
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
                                hint="Short unique code, e.g. MCH"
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
                                    maxLength={20}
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
                                label="Seating capacity"
                                required
                                error={errors.capacity}
                            >
                                <TextInput
                                    type="number"
                                    min={1}
                                    value={d.capacity}
                                    onChange={(e) =>
                                        form.setData(
                                            'capacity',
                                            Number(e.target.value),
                                        )
                                    }
                                    required
                                />
                            </Field>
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
                            description="Bookings must fall inside these hours on the same day."
                        />
                        <PanelBody className="grid gap-1">
                            {d.schedule.map((row, i) => (
                                <div
                                    key={row.weekday}
                                    className="flex flex-wrap items-center gap-3 border-b py-1 last:border-0"
                                >
                                    <Checkbox
                                        className="w-32"
                                        label={WEEKDAYS[row.weekday - 1].long}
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
                                            setRow(i, { opens: e.target.value })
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
                                        errors[`schedule.${i}.opens`]) && (
                                        <span className="text-xs text-red-700">
                                            {errors[`schedule.${i}.closes`] ??
                                                errors[`schedule.${i}.opens`]}
                                        </span>
                                    )}
                                </div>
                            ))}
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title="Equipment"
                            description="What the hall offers. Countable items carry a quantity."
                        />
                        <PanelBody className="grid gap-2 sm:grid-cols-2">
                            {equipment.map((eq) => {
                                const q = d.equipment[eq.id] ?? 0;
                                return eq.countable ? (
                                    <label
                                        key={eq.id}
                                        className="flex items-center justify-between gap-2 border px-2 py-1 text-sm"
                                    >
                                        {eq.name}
                                        <input
                                            type="number"
                                            min={0}
                                            max={1000}
                                            className="field-input w-20"
                                            value={q}
                                            onChange={(e) =>
                                                form.setData('equipment', {
                                                    ...d.equipment,
                                                    [eq.id]: Number(
                                                        e.target.value,
                                                    ),
                                                })
                                            }
                                        />
                                    </label>
                                ) : (
                                    <Checkbox
                                        key={eq.id}
                                        className="border px-2 py-1"
                                        label={eq.name}
                                        checked={q > 0}
                                        onChange={(e) =>
                                            form.setData('equipment', {
                                                ...d.equipment,
                                                [eq.id]: e.target.checked
                                                    ? 1
                                                    : 0,
                                            })
                                        }
                                    />
                                );
                            })}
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
                            {d.approval_policy !== 'manual' && (
                                <Field
                                    label="Automatic approval only up to (minutes)"
                                    hint="Leave empty for no limit. Longer requests wait for a manager."
                                    error={errors.auto_approve_max_minutes}
                                >
                                    <TextInput
                                        type="number"
                                        min={15}
                                        max={1440}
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
                            title="Hall managers"
                            description="Receive and decide requests for this hall"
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
                            {hall ? 'Save hall' : 'Create hall'}
                        </Button>
                        <Link
                            href={
                                hall
                                    ? appUrl(`/halls/${hall.id}`)
                                    : appUrl('/halls')
                            }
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
