import { Head, Link, router, useForm } from '@inertiajs/react';
import { Boxes, History, NotebookPen } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Badge,
    SelectField,
    Status,
    TextArea,
    TextField,
} from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { show as entryShow } from '@/routes/entries';
import { show as exceptionShow } from '@/routes/exceptions';
import { index as peopleIndex } from '@/routes/people';
import { link, update } from '@/routes/people/profiles';
import { show as resourceShow } from '@/routes/resources';
import { show as taskShow } from '@/routes/tasks';

type Option = { value: string; label: string };

type Person = {
    id: string;
    name: string;
    employeeId: string | null;
    email: string | null;
    phone: string | null;
    departmentId: string | null;
    department: string | null;
    positionId: string | null;
    position: string | null;
    supervisorId: string | null;
    supervisor: string | null;
    employmentStatus: 'active' | 'on_leave' | 'suspended' | 'left';
    notes: string | null;
    licenceClasses: string;
    licenceExpiresOn: string | null;
    hasAccount: boolean;
    signInName: string | null;
    access: string | null;
    roles: string[];
};

type Props = {
    person: Person;
    roleNames: Record<string, string>;
    options: {
        departments: Option[];
        positions: Option[];
        supervisors: Option[];
        statuses: Option[];
        accounts: Option[];
    };
    logbooks: {
        id: string;
        logbook: string;
        role: string;
        sheet: string | null;
    }[];
    assets: {
        id: string;
        resourceId: string;
        asset: string;
        from: string;
        to: string | null;
        ended: boolean;
    }[];
    counts: {
        entries: number;
        drafts: number;
        reviews: number;
        issues: number;
        openTasks: number;
    };
    entries: {
        id: string;
        reference: string | null;
        sheet: string;
        status: string;
        at: string | null;
    }[];
    reviews: {
        id: string;
        entryId: string;
        reference: string | null;
        decision: string;
        at: string | null;
    }[];
    issues: {
        id: string;
        reference: string;
        title: string;
        severity: string;
        status: string;
        at: string | null;
    }[];
    tasks: {
        id: string;
        reference: string;
        title: string;
        status: string;
        due: string | null;
    }[];
    history: {
        id: string;
        action: string;
        user: string | null;
        at: string | null;
        details: Record<string, unknown> | null;
    }[];
};

const STATUS_LABEL: Record<Person['employmentStatus'], string> = {
    active: 'Active',
    on_leave: 'On leave',
    suspended: 'Suspended',
    left: 'Left',
};

const ACTIONS: Record<string, string> = {
    'person.created': 'Profile created',
    'person.updated': 'Profile changed',
    'person.department_changed': 'Moved department',
    'person.status_changed': 'Employment status changed',
    'person.account_linked': 'Account linked',
};

/**
 * A person at work (ADR-0033 D1): their details, what they may do in
 * Logbook, what is assigned to them and what they have done, within the
 * logbooks this manager reaches.
 */
export default function PersonShow(props: Props) {
    const { person, counts } = props;
    const [tab, setTab] = useState<
        'profile' | 'access' | 'assets' | 'work' | 'history'
    >('profile');

    return (
        <>
            <Head title={person.name} />
            <PageHeader
                title={person.name}
                description={
                    <>
                        <Link href={peopleIndex()} className="hover:underline">
                            People
                        </Link>{' '}
                        ·{' '}
                        {[person.position, person.department, person.employeeId]
                            .filter(Boolean)
                            .join(' · ') || 'No position or department yet'}
                    </>
                }
                badges={
                    <>
                        <Badge
                            tone={
                                person.employmentStatus === 'active'
                                    ? 'success'
                                    : 'neutral'
                            }
                        >
                            {STATUS_LABEL[person.employmentStatus]}
                        </Badge>
                        <Badge tone={person.hasAccount ? 'info' : 'neutral'}>
                            {person.hasAccount ? 'Signs in' : 'No login'}
                        </Badge>
                    </>
                }
            />

            <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
                <Figure label="Entries submitted" value={counts.entries} />
                <Figure label="Drafts" value={counts.drafts} />
                <Figure label="Reviews done" value={counts.reviews} />
                <Figure label="Issues reported" value={counts.issues} />
                <Figure label="Open tasks" value={counts.openTasks} />
            </div>

            <div className="mb-4 flex flex-wrap gap-2" role="tablist">
                {(
                    [
                        ['profile', 'Profile'],
                        ['access', 'Roles and logsheets'],
                        ['assets', 'Assets and vehicles'],
                        ['work', 'Work'],
                        ['history', 'History'],
                    ] as const
                ).map(([key, label]) => (
                    <Button
                        key={key}
                        role="tab"
                        aria-selected={tab === key}
                        size="sm"
                        variant={tab === key ? 'default' : 'outline'}
                        onClick={() => setTab(key)}
                    >
                        {label}
                    </Button>
                ))}
            </div>

            {tab === 'profile' && <ProfileForm {...props} />}
            {tab === 'access' && <AccessPanel {...props} />}
            {tab === 'assets' && <AssetsPanel {...props} />}
            {tab === 'work' && <WorkPanel {...props} />}
            {tab === 'history' && <HistoryPanel {...props} />}
        </>
    );
}

function Figure({ label, value }: { label: string; value: number }) {
    return (
        <div className="rounded-lg border bg-card px-4 py-3">
            <div className="text-2xl font-semibold">{value}</div>
            <div className="text-sm text-muted-foreground">{label}</div>
        </div>
    );
}

function ProfileForm({ person, options }: Props) {
    const form = useForm({
        name: person.name,
        employee_id: person.employeeId ?? '',
        email: person.email ?? '',
        phone: person.phone ?? '',
        department_id: person.departmentId ?? '',
        position_id: person.positionId ?? '',
        supervisor_id: person.supervisorId ?? '',
        employment_status: person.employmentStatus as string,
        notes: person.notes ?? '',
        licence_classes: person.licenceClasses,
        licence_expires_on: person.licenceExpiresOn ?? '',
    });
    const set = (key: keyof typeof form.data) => (value: string) =>
        form.setData((data) => ({ ...data, [key]: value }));

    return (
        <Panel>
            <PanelHeader title="Profile" />
            <PanelBody>
                <form
                    className="grid gap-4 sm:grid-cols-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put(update(person.id).url, {
                            preserveScroll: true,
                        });
                    }}
                >
                    <TextField
                        label="Full name"
                        value={form.data.name}
                        onChange={set('name')}
                        error={form.errors.name}
                        required
                    />
                    <TextField
                        label="Employee ID"
                        value={form.data.employee_id}
                        onChange={set('employee_id')}
                        error={form.errors.employee_id}
                    />
                    <TextField
                        label="Email"
                        type="email"
                        value={form.data.email}
                        onChange={set('email')}
                        error={form.errors.email}
                        hint={
                            person.hasAccount
                                ? 'For contact only. They sign in with their Miles Softwares account.'
                                : undefined
                        }
                    />
                    <TextField
                        label="Phone"
                        value={form.data.phone}
                        onChange={set('phone')}
                        error={form.errors.phone}
                    />
                    <SelectField
                        label="Department"
                        value={form.data.department_id}
                        onChange={set('department_id')}
                        options={options.departments}
                        empty="No department"
                        error={form.errors.department_id}
                    />
                    <SelectField
                        label="Job position"
                        value={form.data.position_id}
                        onChange={set('position_id')}
                        options={options.positions}
                        empty={
                            options.positions.length
                                ? 'No position'
                                : 'No positions in the workspace yet'
                        }
                        error={form.errors.position_id}
                        hint="Positions are the workspace's job titles, kept in Miles Softwares. They are not roles: roles decide what someone may do."
                    />
                    <SelectField
                        label="Supervisor"
                        value={form.data.supervisor_id}
                        onChange={set('supervisor_id')}
                        options={options.supervisors}
                        empty="No supervisor"
                        error={form.errors.supervisor_id}
                    />
                    <SelectField
                        label="Employment status"
                        value={form.data.employment_status}
                        onChange={set('employment_status')}
                        options={options.statuses}
                        error={form.errors.employment_status}
                        hint="Someone who leaves keeps their records; nothing they wrote is moved or removed."
                    />
                    <TextField
                        label="Driving licence classes"
                        value={form.data.licence_classes}
                        onChange={set('licence_classes')}
                        error={form.errors.licence_classes}
                        placeholder="B, C1"
                        hint="Checked when they are given a vehicle or equipment that needs a licence."
                    />
                    <TextField
                        label="Licence expires on"
                        type="date"
                        value={form.data.licence_expires_on}
                        onChange={set('licence_expires_on')}
                        error={form.errors.licence_expires_on}
                    />
                    <TextArea
                        label="Notes"
                        value={form.data.notes}
                        onChange={set('notes')}
                        error={form.errors.notes}
                        className="sm:col-span-2"
                    />
                    <div className="sm:col-span-2">
                        <Button type="submit" disabled={form.processing}>
                            Save profile
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}

function AccessPanel({ person, roleNames, logbooks, options }: Props) {
    const [account, setAccount] = useState('');

    return (
        <div className="grid gap-4">
            <Panel>
                <PanelHeader title="Account and roles" />
                <PanelBody>
                    {person.hasAccount ? (
                        <div className="grid gap-2 text-sm">
                            <p>
                                Signs in as{' '}
                                <span className="font-medium">
                                    {person.signInName ?? 'their account'}
                                </span>
                                .
                            </p>
                            {person.roles.length === 0 ? (
                                <p className="text-muted-foreground">
                                    No Logsheet role yet. Give one on the People
                                    page.
                                </p>
                            ) : (
                                <div className="flex flex-wrap gap-2">
                                    {person.roles.map((r) => (
                                        <Badge key={r} tone="info">
                                            {roleNames[r] ?? r}
                                        </Badge>
                                    ))}
                                </div>
                            )}
                        </div>
                    ) : (
                        <div className="grid gap-3 text-sm">
                            <p className="text-muted-foreground">
                                No login. They can be named in records (as a
                                driver or the person on duty), but cannot
                                submit, review or approve anything. Invite them
                                from the People page, then link the account
                                here.
                            </p>
                            {options.accounts.length > 0 && (
                                <div className="flex flex-wrap items-end gap-2">
                                    <SelectField
                                        label="Link an account"
                                        value={account}
                                        onChange={setAccount}
                                        options={options.accounts}
                                        empty="Choose a member"
                                        className="min-w-72"
                                    />
                                    <Button
                                        variant="outline"
                                        disabled={!account}
                                        onClick={() =>
                                            router.post(
                                                link(person.id).url,
                                                { user_id: account },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Link
                                    </Button>
                                </div>
                            )}
                        </div>
                    )}
                </PanelBody>
            </Panel>
            <Panel>
                <PanelHeader title="Logsheets" />
                {logbooks.length === 0 ? (
                    <PanelBody>
                        <p className="text-sm text-muted-foreground">
                            {person.hasAccount
                                ? 'Not added to a restricted logsheet. Open logsheets are reached through their role.'
                                : 'People without a login are not added to logsheets.'}
                        </p>
                    </PanelBody>
                ) : (
                    <ul className="divide-y text-sm">
                        {logbooks.map((l) => (
                            <li
                                key={l.id}
                                className="flex justify-between gap-2 px-4 py-2"
                            >
                                <span>
                                    {l.logbook}
                                    {l.sheet ? ` · ${l.sheet} only` : ''}
                                </span>
                                <span className="text-muted-foreground capitalize">
                                    {l.role}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
        </div>
    );
}

function AssetsPanel({ assets, person }: Props) {
    return (
        <Panel>
            <PanelHeader title="Assets and vehicles assigned" />
            {assets.length === 0 ? (
                <PanelBody>
                    <EmptyState icon={Boxes} title="Nothing assigned">
                        {person.hasAccount
                            ? "Assign vehicles and other assets from the asset's page."
                            : 'Assignments need an account: link one first.'}
                    </EmptyState>
                </PanelBody>
            ) : (
                <ul className="divide-y text-sm">
                    {assets.map((a) => (
                        <li
                            key={a.id}
                            className="flex justify-between gap-2 px-4 py-2"
                        >
                            <Link
                                href={resourceShow(a.resourceId)}
                                className="font-medium hover:underline"
                            >
                                {a.asset}
                            </Link>
                            <span className="text-muted-foreground">
                                {a.from}
                                {a.to ? ` to ${a.to}` : ' onwards'}
                                {a.ended ? ' · ended' : ''}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

function WorkPanel({ entries, reviews, issues, tasks, person }: Props) {
    if (!person.hasAccount) {
        return (
            <Panel>
                <PanelBody>
                    <EmptyState icon={NotebookPen} title="No work of their own">
                        People without a login do not write, review or report.
                        Records naming them are found from Entries.
                    </EmptyState>
                </PanelBody>
            </Panel>
        );
    }

    return (
        <div className="grid gap-4 lg:grid-cols-2">
            <ListPanel title="Open tasks" empty="No open tasks.">
                {tasks.map((t) => (
                    <Row
                        key={t.id}
                        href={taskShow(t.id).url}
                        left={`${t.reference} · ${t.title}`}
                        right={
                            t.due ? `due ${t.due}` : <Status value={t.status} />
                        }
                    />
                ))}
            </ListPanel>
            <ListPanel title="Entries submitted" empty="No entries yet.">
                {entries.map((e) => (
                    <Row
                        key={e.id}
                        href={entryShow(e.id).url}
                        left={`${e.reference ?? 'Draft'} · ${e.sheet}`}
                        right={e.at ?? ''}
                    />
                ))}
            </ListPanel>
            <ListPanel title="Reviews done" empty="No reviews yet.">
                {reviews.map((r) => (
                    <Row
                        key={r.id}
                        href={entryShow(r.entryId).url}
                        left={`${r.reference ?? 'Entry'} · ${r.decision}`}
                        right={r.at ?? ''}
                    />
                ))}
            </ListPanel>
            <ListPanel title="Issues reported" empty="No issues reported.">
                {issues.map((x) => (
                    <Row
                        key={x.id}
                        href={exceptionShow(x.id).url}
                        left={`${x.reference} · ${x.title}`}
                        right={`${x.severity} · ${x.status.replace('_', ' ')}`}
                    />
                ))}
            </ListPanel>
        </div>
    );
}

function ListPanel({
    title,
    empty,
    children,
}: {
    title: string;
    empty: string;
    children: React.ReactNode[];
}) {
    return (
        <Panel>
            <PanelHeader title={title} />
            {children.length === 0 ? (
                <PanelBody>
                    <p className="text-sm text-muted-foreground">{empty}</p>
                </PanelBody>
            ) : (
                <ul className="divide-y text-sm">{children}</ul>
            )}
        </Panel>
    );
}

function Row({
    href,
    left,
    right,
}: {
    href: string;
    left: string;
    right: React.ReactNode;
}) {
    return (
        <li>
            <Link
                href={href}
                className="flex justify-between gap-3 px-4 py-2 hover:bg-muted"
            >
                <span className="min-w-0 truncate">{left}</span>
                <span className="shrink-0 text-muted-foreground">{right}</span>
            </Link>
        </li>
    );
}

function HistoryPanel({ history }: Props) {
    return (
        <Panel>
            <PanelHeader title="History" />
            {history.length === 0 ? (
                <PanelBody>
                    <EmptyState icon={History} title="Nothing recorded yet" />
                </PanelBody>
            ) : (
                <ul className="divide-y text-sm">
                    {history.map((h) => (
                        <li
                            key={h.id}
                            className="flex justify-between gap-2 px-4 py-2"
                        >
                            <span>
                                {ACTIONS[h.action] ?? h.action}
                                {h.action === 'person.department_changed' &&
                                h.details
                                    ? ` · ${String(h.details.from ?? 'none')} to ${String(h.details.to ?? 'none')}`
                                    : ''}
                                {h.user ? ` · ${h.user}` : ''}
                            </span>
                            <span className="text-muted-foreground">
                                {h.at}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}
