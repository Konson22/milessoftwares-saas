import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import { show as showProfile } from '@/routes/people/profiles';
import * as staffRoutes from '@/routes/organization/staff';

type Row = {
    id: string;
    name: string;
    employeeId: string | null;
    jobTitle: string | null;
    branchId: string | null;
    officeId: string | null;
    departmentId: string | null;
    department: string | null;
    office: string | null;
    branch: string | null;
    status: string;
    statusLabel: string;
    hasLogin: boolean;
    email: string | null;
    phone: string | null;
    notes: string | null;
    startedOn: string | null;
    endedOn: string | null;
    supervisorId: string | null;
    positionId: string | null;
    assets: number;
};

type Props = {
    staff: Row[];
    filters: {
        branch: string | null;
        office: string | null;
        status: string | null;
        q: string | null;
    };
    branches: Option[];
    offices: (Option & { branchId: string | null })[];
    departments: Option[];
    statuses: Record<string, string>;
    can: { manage: boolean };
};

/**
 * Staff (ADR-0040 O1, brief §8): records apart from login accounts. A
 * staff member receives assets without a login; moving them to another
 * branch or office never moves the assets they hold.
 */
export default function Staff(props: Props) {
    const { staff, filters, branches, offices, statuses, can } = props;
    const [f, setF] = useState({
        branch: filters.branch ?? '',
        office: filters.office ?? '',
        status: filters.status ?? '',
        q: filters.q ?? '',
    });
    const apply = (patch: Partial<typeof f>) => {
        const next = { ...f, ...patch };
        setF(next);
        router.get(
            staffRoutes.index().url,
            Object.fromEntries(
                Object.entries(next).filter(([, v]) => v !== ''),
            ),
            { preserveState: true },
        );
    };

    return (
        <>
            <Head title="Staff" />
            <PageHeader
                title="Staff"
                description="Everyone who may hold assets, with or without a login. Changing someone's branch or office does not move their assets: that needs a movement or reassignment."
            />
            <div className="mb-4 grid gap-3 sm:grid-cols-4">
                <SelectField
                    label="Branch"
                    value={f.branch}
                    onChange={(branch) => apply({ branch, office: '' })}
                    options={branches}
                    empty="Every branch"
                />
                <SelectField
                    label="Office"
                    value={f.office}
                    onChange={(office) => apply({ office })}
                    options={offices.filter(
                        (o) => f.branch === '' || o.branchId === f.branch,
                    )}
                    empty="Every office"
                />
                <SelectField
                    label="Status"
                    value={f.status}
                    onChange={(status) => apply({ status })}
                    options={Object.entries(statuses).map(([value, label]) => ({
                        value,
                        label,
                    }))}
                    empty="Any"
                />
                <TextField
                    label="Name or employee ID"
                    value={f.q}
                    onChange={(q) => setF((x) => ({ ...x, q }))}
                />
            </div>
            {can.manage && (
                <Panel>
                    <PanelHeader title="New staff member" />
                    <PanelBody>
                        <Toggle label="Add staff">
                            {(done) => <StaffForm {...props} onDone={done} />}
                        </Toggle>
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                <ul className="divide-y">
                    {staff.map((s) => (
                        <li key={s.id} className="grid gap-1 px-4 py-3 text-sm">
                            <div className="flex flex-wrap items-center gap-2">
                                <Link
                                    href={showProfile(s.id).url}
                                    className="font-medium underline-offset-2 hover:underline"
                                >
                                    {s.name}
                                </Link>
                                {s.employeeId && (
                                    <span className="text-muted-foreground">
                                        {s.employeeId}
                                    </span>
                                )}
                                <Badge
                                    tone={
                                        s.status === 'active'
                                            ? 'success'
                                            : 'neutral'
                                    }
                                >
                                    {s.statusLabel}
                                </Badge>
                                {s.hasLogin && (
                                    <Badge tone="info">Has a login</Badge>
                                )}
                                <span className="text-muted-foreground">
                                    {s.assets} asset(s) held
                                </span>
                            </div>
                            <div className="text-muted-foreground">
                                {[s.jobTitle, s.department, s.branch, s.office]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </div>
                            {can.manage && (
                                <Toggle label="Change" variant="outline">
                                    {(done) => (
                                        <StaffForm
                                            {...props}
                                            person={s}
                                            onDone={done}
                                        />
                                    )}
                                </Toggle>
                            )}
                        </li>
                    ))}
                </ul>
            </Panel>
        </>
    );
}

function StaffForm({
    branches,
    offices,
    departments,
    statuses,
    person,
    onDone,
}: Props & { person?: Row; onDone: () => void }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        name: person?.name ?? '',
        employee_id: person?.employeeId ?? '',
        job_title: person?.jobTitle ?? '',
        email: person?.email ?? '',
        phone: person?.phone ?? '',
        branch_id: person?.branchId ?? '',
        office_id: person?.officeId ?? '',
        department_id: person?.departmentId ?? '',
        employment_status: person?.status ?? 'active',
        started_on: person?.startedOn ?? '',
        ended_on: person?.endedOn ?? '',
        notes: person?.notes ?? '',
        // Kept as they are: edited on the full profile.
        supervisor_id: person?.supervisorId ?? '',
        position_id: person?.positionId ?? '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));
    // Every field is sent (empty = cleared), so nothing is lost on save.
    const send = data;

    return (
        <form
            className="grid gap-3 md:grid-cols-3"
            onSubmit={(e) => {
                e.preventDefault();
                const options = { preserveScroll: true, onSuccess: onDone };
                if (person) {
                    router.put(
                        staffRoutes.update(person.id).url,
                        { ...send, name: data.name },
                        options,
                    );
                } else {
                    router.post(staffRoutes.store().url, send, options);
                }
            }}
        >
            <TextField
                label="Full name"
                value={data.name}
                onChange={(name) => set({ name })}
                error={errors.name}
            />
            <TextField
                label="Employee ID"
                value={data.employee_id}
                onChange={(employee_id) => set({ employee_id })}
                error={errors.employee_id}
            />
            <TextField
                label="Job title"
                value={data.job_title}
                onChange={(job_title) => set({ job_title })}
            />
            <SelectField
                label="Branch"
                value={data.branch_id}
                onChange={(branch_id) => set({ branch_id, office_id: '' })}
                options={branches}
                empty="None"
                error={errors.branch_id}
            />
            <SelectField
                label="Office"
                value={data.office_id}
                onChange={(office_id) => set({ office_id })}
                options={offices.filter((o) => o.branchId === data.branch_id)}
                empty="None"
                error={errors.office_id}
            />
            <SelectField
                label="Department"
                value={data.department_id}
                onChange={(department_id) => set({ department_id })}
                options={departments}
                empty="None"
                error={errors.department_id}
            />
            <TextField
                label="Email"
                type="email"
                value={data.email}
                onChange={(email) => set({ email })}
                error={errors.email}
            />
            <TextField
                label="Telephone"
                value={data.phone}
                onChange={(phone) => set({ phone })}
            />
            <SelectField
                label="Employment status"
                value={data.employment_status}
                onChange={(employment_status) => set({ employment_status })}
                options={Object.entries(statuses).map(([value, label]) => ({
                    value,
                    label,
                }))}
                error={errors.employment_status}
            />
            <TextField
                label="Started on"
                type="date"
                value={data.started_on}
                onChange={(started_on) => set({ started_on })}
            />
            <TextField
                label="Ended on"
                type="date"
                value={data.ended_on}
                onChange={(ended_on) => set({ ended_on })}
                error={errors.ended_on}
            />
            <TextArea
                label="Notes"
                value={data.notes}
                onChange={(notes) => set({ notes })}
                className="md:col-span-3"
            />
            <div className="md:col-span-3">
                <Button type="submit">Save</Button>
            </div>
        </form>
    );
}
