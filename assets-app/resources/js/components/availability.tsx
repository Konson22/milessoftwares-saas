import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import {
    Badge,
    Check,
    Detail,
    SelectField,
    TextArea,
    TextField,
} from '@/components/fields';
import type { CheckoutRow } from '@/components/checkouts';
import { CheckoutStatus } from '@/components/checkouts';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import { formatDateTime } from '@/lib/logbook';
import * as bookingRules from '@/routes/resources/booking';

/** A booking rule as the server presents it (ADR-0036 A5). */
export type BookingRule = {
    id: string;
    usage: string;
    usageLabel: string;
    approvalRequired: boolean;
    departmentIds: string[];
    roles: string[];
    minMinutes: number | null;
    maxMinutes: number | null;
    advanceDays: number | null;
    checkoutSheetId: string | null;
    returnSheetId: string | null;
    accessories: string[];
    licenceClass: string | null;
    extensionsAllowed: boolean;
    temporaryCustody: boolean;
    /** ADR-0037: one session at a time on these assets. */
    exclusiveUse?: boolean;
    managerId: string | null;
    notes: string | null;
};

export type BookingOptions = {
    usages: Option[];
    departments: Option[];
    roles: Option[];
    sheets: Option[];
    members: Option[];
};

export type AvailabilityHold = {
    kind: string;
    label: string;
    status: string;
    from: string;
    to: string;
    overdue: boolean;
    reference: string | null;
    flag?: string | null;
};

export type AssetAvailabilityData = {
    free: boolean;
    reasons: string[];
    holds: AvailabilityHold[];
    rule: {
        from: 'asset' | 'category' | null;
        category: string | null;
        policy: BookingRule | null;
    };
    canConfigure: boolean;
    options: BookingOptions | null;
    checkouts: CheckoutRow[];
} | null;

const HOLD_TONES: Record<string, 'info' | 'warning' | 'danger' | 'neutral'> = {
    request: 'info',
    rental: 'warning',
    hired_in: 'neutral',
    trip: 'info',
    maintenance: 'danger',
    manual: 'neutral',
    busy: 'neutral',
};

/** Minutes shown as hours or days, for the rule summary. */
function duration(minutes: number | null): string | null {
    if (minutes === null) {
        return null;
    }
    if (minutes % 1440 === 0) {
        return `${minutes / 1440} ${minutes === 1440 ? 'day' : 'days'}`;
    }
    if (minutes % 60 === 0) {
        return `${minutes / 60} ${minutes === 60 ? 'hour' : 'hours'}`;
    }

    return `${minutes} min`;
}

/** One line per setting of a rule, for lists and the asset page. */
export function RuleSummary({
    rule,
    options,
}: {
    rule: BookingRule;
    options: BookingOptions | null;
}) {
    const name = (list: Option[] | undefined, value: string) =>
        list?.find((o) => o.value === value)?.label ?? value;
    const limits = [
        rule.minMinutes !== null && `at least ${duration(rule.minMinutes)}`,
        rule.maxMinutes !== null && `at most ${duration(rule.maxMinutes)}`,
        rule.advanceDays !== null &&
            `up to ${rule.advanceDays} ${rule.advanceDays === 1 ? 'day' : 'days'} ahead`,
    ].filter(Boolean);

    return (
        <dl className="grid gap-2 text-sm">
            <Detail label="Use">{rule.usageLabel}</Detail>
            <Detail label="Approval">
                {rule.approvalRequired ? 'Needed' : 'Not needed'}
            </Detail>
            {limits.length > 0 && (
                <Detail label="Bookings">{limits.join(', ')}</Detail>
            )}
            {rule.departmentIds.length > 0 && (
                <Detail label="Departments">
                    {rule.departmentIds
                        .map((d) => name(options?.departments, d))
                        .join(', ')}
                </Detail>
            )}
            {rule.roles.length > 0 && (
                <Detail label="Roles">
                    {rule.roles.map((r) => name(options?.roles, r)).join(', ')}
                </Detail>
            )}
            {rule.licenceClass && (
                <Detail label="Licence">Class {rule.licenceClass}</Detail>
            )}
            {rule.accessories.length > 0 && (
                <Detail label="Accessories">
                    {rule.accessories.join(', ')}
                </Detail>
            )}
            <Detail label="Extensions">
                {rule.extensionsAllowed ? 'Allowed' : 'Not allowed'}
            </Detail>
            {rule.temporaryCustody && (
                <Detail label="Custody">
                    The holder takes custody while it is out
                </Detail>
            )}
            {rule.exclusiveUse && (
                <Detail label="Sessions">One at a time</Detail>
            )}
            {rule.managerId && (
                <Detail label="Manager">
                    {name(options?.members, rule.managerId)}
                </Detail>
            )}
            {rule.notes && <Detail label="Notes">{rule.notes}</Detail>}
        </dl>
    );
}

/** A list of choices, each switched on or off (departments, roles). */
function Choices({
    label,
    hint,
    options,
    value,
    onChange,
}: {
    label: string;
    hint: string;
    options: Option[];
    value: string[];
    onChange: (value: string[]) => void;
}) {
    if (options.length === 0) {
        return null;
    }

    return (
        <fieldset className="grid gap-2">
            <legend className="text-sm font-medium">{label}</legend>
            <p className="text-xs text-muted-foreground">{hint}</p>
            <div className="grid gap-1 sm:grid-cols-2">
                {options.map((o) => (
                    <Check
                        key={o.value}
                        label={o.label}
                        checked={value.includes(o.value)}
                        onChange={(on) =>
                            onChange(
                                on
                                    ? [...value, o.value]
                                    : value.filter((v) => v !== o.value),
                            )
                        }
                    />
                ))}
            </div>
        </fieldset>
    );
}

/** Sets a category's or an asset's booking rule. */
export function BookingRuleForm({
    url,
    initial,
    options,
    onDone,
}: {
    url: string;
    initial: BookingRule | null;
    options: BookingOptions;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const hours = (m: number | null | undefined) =>
        m === null || m === undefined ? '' : String(m / 60);
    const [data, setData] = useState({
        usage: initial?.usage ?? 'internal',
        approval_required: initial?.approvalRequired ?? true,
        department_ids: initial?.departmentIds ?? [],
        roles: initial?.roles ?? [],
        min_hours: hours(initial?.minMinutes),
        max_hours: hours(initial?.maxMinutes),
        advance_days:
            initial?.advanceDays === null || initial?.advanceDays === undefined
                ? ''
                : String(initial.advanceDays),
        checkout_sheet_id: initial?.checkoutSheetId ?? '',
        return_sheet_id: initial?.returnSheetId ?? '',
        accessories: (initial?.accessories ?? []).join('\n'),
        licence_class: initial?.licenceClass ?? '',
        extensions_allowed: initial?.extensionsAllowed ?? true,
        temporary_custody: initial?.temporaryCustody ?? false,
        exclusive_use: initial?.exclusiveUse ?? false,
        manager_id: initial?.managerId ?? '',
        notes: initial?.notes ?? '',
    });
    const set = (patch: Partial<typeof data>) => setData({ ...data, ...patch });
    const minutes = (h: string) =>
        h.trim() === '' ? null : Math.round(Number(h) * 60);
    const bookable = !['not_bookable', 'permanent'].includes(data.usage);

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.put(
                    url,
                    {
                        ...data,
                        min_minutes: minutes(data.min_hours),
                        max_minutes: minutes(data.max_hours),
                        advance_days:
                            data.advance_days.trim() === ''
                                ? null
                                : data.advance_days,
                        accessories: data.accessories
                            .split('\n')
                            .map((a) => a.trim())
                            .filter(Boolean),
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="How it is used"
                value={data.usage}
                onChange={(usage) => set({ usage })}
                options={options.usages}
                error={errors.usage}
            />
            {bookable && (
                <>
                    <Check
                        label="A supervisor approves each booking"
                        checked={data.approval_required}
                        onChange={(approval_required) =>
                            set({ approval_required })
                        }
                    />
                    <div className="grid gap-3 sm:grid-cols-3">
                        <TextField
                            label="Shortest booking (hours)"
                            type="number"
                            min="0"
                            value={data.min_hours}
                            onChange={(min_hours) => set({ min_hours })}
                            error={errors.min_minutes}
                        />
                        <TextField
                            label="Longest booking (hours)"
                            type="number"
                            min="0"
                            value={data.max_hours}
                            onChange={(max_hours) => set({ max_hours })}
                            error={errors.max_minutes}
                        />
                        <TextField
                            label="Booked up to (days ahead)"
                            type="number"
                            min="0"
                            value={data.advance_days}
                            onChange={(advance_days) => set({ advance_days })}
                            error={errors.advance_days}
                        />
                    </div>
                    <Choices
                        label="Departments that may book"
                        hint="None ticked: any department."
                        options={options.departments}
                        value={data.department_ids}
                        onChange={(department_ids) => set({ department_ids })}
                    />
                    <Choices
                        label="Roles that may book"
                        hint="None ticked: anyone who may request assets."
                        options={options.roles}
                        value={data.roles}
                        onChange={(roles) => set({ roles })}
                    />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <SelectField
                            label="Inspection before it goes out"
                            value={data.checkout_sheet_id}
                            onChange={(checkout_sheet_id) =>
                                set({ checkout_sheet_id })
                            }
                            options={options.sheets}
                            empty="None"
                            error={errors.checkout_sheet_id}
                        />
                        <SelectField
                            label="Inspection when it comes back"
                            value={data.return_sheet_id}
                            onChange={(return_sheet_id) =>
                                set({ return_sheet_id })
                            }
                            options={options.sheets}
                            empty="None"
                            error={errors.return_sheet_id}
                        />
                    </div>
                    <TextArea
                        label="Accessories checked out and back (one per line)"
                        value={data.accessories}
                        onChange={(accessories) => set({ accessories })}
                        error={errors.accessories}
                    />
                    <TextField
                        label="Driving licence class the operator needs"
                        value={data.licence_class}
                        onChange={(licence_class) => set({ licence_class })}
                        error={errors.licence_class}
                        placeholder="B"
                    />
                    <Check
                        label="Bookings may be extended"
                        checked={data.extensions_allowed}
                        onChange={(extensions_allowed) =>
                            set({ extensions_allowed })
                        }
                    />
                    <Check
                        label="The person who takes it holds custody while it is out"
                        checked={data.temporary_custody}
                        onChange={(temporary_custody) =>
                            set({ temporary_custody })
                        }
                    />
                    <Check
                        label="One session at a time: a second log session on the same asset is refused (always true for vehicles)"
                        checked={data.exclusive_use}
                        onChange={(exclusive_use) => set({ exclusive_use })}
                    />
                    <SelectField
                        label="Responsible asset manager"
                        value={data.manager_id}
                        onChange={(manager_id) => set({ manager_id })}
                        options={options.members}
                        empty="Nobody in particular"
                        error={errors.manager_id}
                    />
                </>
            )}
            <TextArea
                label="Notes"
                value={data.notes}
                onChange={(notes) => set({ notes })}
                error={errors.notes}
            />
            <div className="flex gap-2">
                <Button type="submit">Save</Button>
                <Button type="button" variant="ghost" onClick={onDone}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}

/** The asset page's Bookings tab (ADR-0036 phase 1). */
export function AssetBookingsPanel({
    resourceId,
    data,
}: {
    resourceId: string;
    data: NonNullable<AssetAvailabilityData>;
}) {
    const { rule } = data;

    return (
        <div className="grid gap-6 lg:grid-cols-[2fr_1fr]">
            <div className="grid content-start gap-6">
                <Panel>
                    <PanelHeader title="Now" />
                    <PanelBody className="grid gap-2">
                        {data.free ? (
                            <p className="text-sm">
                                <Badge tone="success">Free to use</Badge>{' '}
                                Nothing holds it right now.
                            </p>
                        ) : (
                            <>
                                <p className="text-sm">
                                    <Badge tone="danger">Not available</Badge>
                                </p>
                                <ul className="grid gap-1 text-sm">
                                    {data.reasons.map((r) => (
                                        <li key={r}>{r}</li>
                                    ))}
                                </ul>
                            </>
                        )}
                    </PanelBody>
                </Panel>
                {data.checkouts.length > 0 && (
                    <Panel>
                        <PanelHeader title="Check-outs" />
                        <PanelBody className="grid gap-2">
                            {data.checkouts.map((c) => (
                                <CheckoutStatus
                                    key={c.id}
                                    checkout={c}
                                    toggle={(label, body) => (
                                        <Toggle label={label} variant="outline">
                                            {body}
                                        </Toggle>
                                    )}
                                />
                            ))}
                        </PanelBody>
                    </Panel>
                )}
                <Panel>
                    <PanelHeader title="Next 30 days" />
                    <PanelBody>
                        {data.holds.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No bookings, hires, trips or planned
                                maintenance.
                            </p>
                        ) : (
                            <ul className="divide-y">
                                {data.holds.map((h, i) => (
                                    <li
                                        key={`${h.from}-${i}`}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm"
                                    >
                                        <span className="flex items-center gap-2">
                                            <Badge
                                                tone={
                                                    h.overdue
                                                        ? 'danger'
                                                        : (HOLD_TONES[h.kind] ??
                                                          'neutral')
                                                }
                                            >
                                                {h.overdue
                                                    ? 'Overdue'
                                                    : h.label}
                                            </Badge>
                                            {h.reference && (
                                                <span>{h.reference}</span>
                                            )}
                                            {h.flag && (
                                                <Badge tone="danger">
                                                    Affected: {h.flag}
                                                </Badge>
                                            )}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {formatDateTime(h.from)} to{' '}
                                            {formatDateTime(h.to)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </PanelBody>
                </Panel>
            </div>
            <Panel>
                <PanelHeader
                    title="Booking rule"
                    description={
                        rule.from === 'asset'
                            ? 'Set for this asset'
                            : rule.from === 'category'
                              ? `From the ${rule.category} category`
                              : 'None: this asset is not booked'
                    }
                />
                <PanelBody className="grid gap-4">
                    {rule.policy && (
                        <RuleSummary
                            rule={rule.policy}
                            options={data.options}
                        />
                    )}
                    {data.canConfigure && data.options && (
                        <div className="flex flex-wrap gap-2">
                            <Toggle
                                label={
                                    rule.from === 'asset'
                                        ? 'Change its rule'
                                        : 'Set a rule for this asset'
                                }
                                variant="outline"
                            >
                                {(close) => (
                                    <BookingRuleForm
                                        url={
                                            bookingRules.update(resourceId).url
                                        }
                                        initial={rule.policy}
                                        options={data.options!}
                                        onDone={close}
                                    />
                                )}
                            </Toggle>
                            {rule.from === 'asset' && (
                                <ActionButton
                                    url={bookingRules.destroy(resourceId).url}
                                    method="delete"
                                    label="Use the category's rule"
                                    variant="outline"
                                />
                            )}
                        </div>
                    )}
                    {data.canConfigure && (
                        <Link
                            href={bookingRules.index()}
                            className="text-sm text-primary hover:underline"
                        >
                            All booking rules
                        </Link>
                    )}
                </PanelBody>
            </Panel>
        </div>
    );
}
