import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import type { Option } from '@/lib/procurement';
import { Check, SelectField, TextField } from '@/components/fields';
import { store, update } from '@/routes/policy/profiles';
import { show as settings } from '@/routes/settings';

type Rules = {
    minQuotations: number;
    methodLimits: { method: string; label: string; limit: string | null }[];
    latePolicy: string;
    committeeMethods: string[];
    conflictDeclaration: boolean;
    sealedMethods: string[];
    selfApproval: boolean;
};

type ProfileForm = {
    min_quotations: string;
    method_limits: Record<string, string>;
    late_policy: string;
    committee_methods: string[] | null;
    sealed_methods: string[] | null;
    require_conflict_declaration: string;
};

type Profile = {
    id: string;
    name: string;
    description: string | null;
    fundingMatch: string | null;
    active: boolean;
    events: number;
    changes: string[];
    effective: Rules;
    form: ProfileForm;
};

type Props = {
    organization: Rules;
    profiles: Profile[];
    methods: Option[];
    alwaysSealed: string[];
    currency: string;
    canManage: boolean;
};

const LATE: Record<string, string> = {
    strict: 'Refused',
    record_late: 'Kept for the record, not eligible',
    exception: 'Accepted with a written reason',
};

const SOURCING = ['rfq', 'rfp', 'tender', 'single_source'];

/**
 * The procurement policy (ADR-0041 D10): the rules every sourcing event
 * follows, and profiles that change them for some funding (a donor, a
 * fund). Each event keeps the rules it was issued with.
 */
export default function Policy({
    organization,
    profiles,
    methods,
    alwaysSealed,
    currency,
    canManage,
}: Props) {
    const [editing, setEditing] = useState<Profile | 'new' | null>(null);
    const label = (value: string) =>
        methods.find((m) => m.value === value)?.label ?? value;

    return (
        <>
            <Head title="Procurement policy" />
            <PageHeader
                title="Procurement policy"
                description="The rules sourcing events follow. Each event keeps the rules in force when it was issued."
                actions={
                    canManage ? (
                        <>
                            <Button variant="outline" asChild>
                                <Link href={settings().url}>
                                    Change the organization's rules
                                </Link>
                            </Button>
                            <Button onClick={() => setEditing('new')}>
                                Add a profile
                            </Button>
                        </>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                <Panel>
                    <PanelHeader
                        title="Organization"
                        description="Followed by every event without a profile."
                    />
                    <PanelBody>
                        <RulesView rules={organization} label={label} />
                    </PanelBody>
                </Panel>

                {editing && canManage && (
                    <ProfileEditor
                        profile={editing === 'new' ? null : editing}
                        methods={methods}
                        alwaysSealed={alwaysSealed}
                        currency={currency}
                        onDone={() => setEditing(null)}
                    />
                )}

                {profiles.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No profiles. Add one when a donor or fund asks for
                        different rules, for example more quotations or a lower
                        limit for direct purchases.
                    </p>
                ) : (
                    profiles.map((p) => (
                        <Panel key={p.id}>
                            <PanelHeader
                                title={p.name}
                                description={[
                                    p.fundingMatch
                                        ? `Applies to requisitions whose funding mentions "${p.fundingMatch}".`
                                        : 'Chosen on the event.',
                                    p.events > 0 &&
                                        `Followed by ${p.events} event${p.events === 1 ? '' : 's'}.`,
                                    p.description,
                                ]
                                    .filter(Boolean)
                                    .join(' ')}
                                actions={
                                    <>
                                        {!p.active && (
                                            <StatusBadge tone="neutral">
                                                Not in use
                                            </StatusBadge>
                                        )}
                                        {canManage && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() => setEditing(p)}
                                            >
                                                Change
                                            </Button>
                                        )}
                                    </>
                                }
                            />
                            <PanelBody>
                                <RulesView
                                    rules={p.effective}
                                    label={label}
                                    changes={p.changes}
                                />
                            </PanelBody>
                        </Panel>
                    ))
                )}
            </div>
        </>
    );
}

function RulesView({
    rules,
    label,
    changes,
}: {
    rules: Rules;
    label: (value: string) => string;
    changes?: string[];
}) {
    const changed = (key: string) =>
        changes?.includes(key) ? (
            <StatusBadge tone="info" className="ml-2">
                Differs
            </StatusBadge>
        ) : null;
    const list = (values: string[]) =>
        values.length === 0 ? 'None' : values.map(label).join(', ');

    return (
        <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
            <div>
                <dt className="text-muted-foreground">
                    Quotations expected
                    {changed('min_quotations')}
                </dt>
                <dd>{rules.minQuotations}</dd>
            </div>
            <div>
                <dt className="text-muted-foreground">
                    Quotations after the deadline
                    {changed('late_policy')}
                </dt>
                <dd>{LATE[rules.latePolicy] ?? rules.latePolicy}</dd>
            </div>
            <div>
                <dt className="text-muted-foreground">
                    Sealed methods
                    {changed('sealed_methods')}
                </dt>
                <dd>{list(rules.sealedMethods)}</dd>
            </div>
            <div>
                <dt className="text-muted-foreground">
                    Committee required for
                    {changed('committee_methods')}
                </dt>
                <dd>{list(rules.committeeMethods)}</dd>
            </div>
            <div>
                <dt className="text-muted-foreground">
                    Conflict-of-interest declarations
                    {changed('require_conflict_declaration')}
                </dt>
                <dd>
                    {rules.conflictDeclaration
                        ? 'Required before scoring'
                        : 'Not required'}
                </dd>
            </div>
            <div>
                <dt className="text-muted-foreground">
                    Deciding one's own submissions
                </dt>
                <dd>{rules.selfApproval ? 'Allowed' : 'Not allowed'}</dd>
            </div>
            <div className="sm:col-span-2 lg:col-span-3">
                <dt className="text-muted-foreground">
                    Method limits
                    {changed('method_limits')}
                </dt>
                <dd className="flex flex-wrap gap-x-6 gap-y-1">
                    {rules.methodLimits.map((m) => (
                        <span key={m.method}>
                            {m.label}: {m.limit ?? 'no limit'}
                        </span>
                    ))}
                </dd>
            </div>
        </dl>
    );
}

/** Methods chosen, or null for "same as the organization". */
function MethodChoice({
    title,
    value,
    onChange,
    methods,
    locked = [],
}: {
    title: string;
    value: string[] | null;
    onChange: (value: string[] | null) => void;
    methods: Option[];
    locked?: string[];
}) {
    return (
        <div className="grid gap-2">
            <Check
                label={`${title}: differ from the organization`}
                checked={value !== null}
                onChange={(v) => onChange(v ? [] : null)}
            />
            {value !== null && (
                <div className="flex flex-wrap gap-4 pl-6">
                    {methods
                        .filter((m) => SOURCING.includes(m.value))
                        .map((m) => (
                            <Check
                                key={m.value}
                                label={m.label}
                                disabled={locked.includes(m.value)}
                                checked={
                                    locked.includes(m.value) ||
                                    value.includes(m.value)
                                }
                                onChange={(v) =>
                                    onChange(
                                        v
                                            ? [...value, m.value]
                                            : value.filter(
                                                  (x) => x !== m.value,
                                              ),
                                    )
                                }
                            />
                        ))}
                </div>
            )}
        </div>
    );
}

function ProfileEditor({
    profile,
    methods,
    alwaysSealed,
    currency,
    onDone,
}: {
    profile: Profile | null;
    methods: Option[];
    alwaysSealed: string[];
    currency: string;
    onDone: () => void;
}) {
    const form = useForm({
        name: profile?.name ?? '',
        description: profile?.description ?? '',
        funding_match: profile?.fundingMatch ?? '',
        active: profile?.active ?? true,
        min_quotations: profile?.form.min_quotations ?? '',
        method_limits: profile?.form.method_limits ?? {},
        late_policy: profile?.form.late_policy ?? '',
        committee_methods: profile?.form.committee_methods ?? null,
        sealed_methods: profile?.form.sealed_methods ?? null,
        require_conflict_declaration:
            profile?.form.require_conflict_declaration ?? '',
    });
    const errors = form.errors as Record<string, string>;

    return (
        <Panel>
            <PanelHeader
                title={profile ? `Change ${profile.name}` : 'New profile'}
                description="Leave a rule empty to follow the organization's. Events already issued keep their rules."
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
                        if (profile) {
                            form.put(update(profile.id).url, options);
                        } else {
                            form.post(store().url, options);
                        }
                    }}
                >
                    <div className="grid gap-3 sm:grid-cols-3">
                        <TextField
                            label="Name"
                            value={form.data.name}
                            onChange={(v) => form.setData('name', v)}
                            error={errors.name}
                        />
                        <TextField
                            label="Funding it applies to (optional)"
                            value={form.data.funding_match}
                            onChange={(v) => form.setData('funding_match', v)}
                            hint="Matched in the requisition's funding reference, for example a donor or grant code."
                            error={errors.funding_match}
                        />
                        <TextField
                            label="Notes (optional)"
                            value={form.data.description}
                            onChange={(v) => form.setData('description', v)}
                        />
                        <TextField
                            label="Quotations expected"
                            inputMode="numeric"
                            value={form.data.min_quotations}
                            onChange={(v) => form.setData('min_quotations', v)}
                            hint="Empty: as the organization."
                            error={errors.min_quotations}
                        />
                        <SelectField
                            label="Quotations after the deadline"
                            value={form.data.late_policy}
                            onChange={(v) => form.setData('late_policy', v)}
                            options={Object.entries(LATE).map(
                                ([value, text]) => ({ value, label: text }),
                            )}
                            empty="As the organization"
                        />
                        <SelectField
                            label="Conflict-of-interest declarations"
                            value={form.data.require_conflict_declaration}
                            onChange={(v) =>
                                form.setData('require_conflict_declaration', v)
                            }
                            options={[
                                {
                                    value: '1',
                                    label: 'Required before scoring',
                                },
                                { value: '0', label: 'Not required' },
                            ]}
                            empty="As the organization"
                        />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-3">
                        {methods.map((m) => (
                            <TextField
                                key={m.value}
                                label={`${m.label} limit (${currency})`}
                                inputMode="decimal"
                                value={form.data.method_limits[m.value] ?? ''}
                                onChange={(v) =>
                                    form.setData('method_limits', {
                                        ...form.data.method_limits,
                                        [m.value]: v,
                                    })
                                }
                                error={errors[`method_limits.${m.value}`]}
                            />
                        ))}
                    </div>
                    <MethodChoice
                        title="Methods that need a committee"
                        value={form.data.committee_methods}
                        onChange={(v) => form.setData('committee_methods', v)}
                        methods={methods}
                    />
                    <MethodChoice
                        title="Sealed methods"
                        value={form.data.sealed_methods}
                        onChange={(v) => form.setData('sealed_methods', v)}
                        methods={methods}
                        locked={alwaysSealed}
                    />
                    <Check
                        label="In use"
                        checked={form.data.active}
                        onChange={(v) => form.setData('active', v)}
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
