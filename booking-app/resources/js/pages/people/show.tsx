import { Head, useForm } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Button } from '@miles/ui/components/ui/button';
import {
    Checkbox,
    DataTable,
    DefinitionList,
    Field,
    Select,
    TextInput,
} from '@/components/ui';
import { humanAction } from '@/lib/format';
import { AccessLink } from '@/pages/people/index';
import type { PersonRow } from '@/pages/people/index';
import { appUrl } from '@/lib/url';

type Props = {
    person: PersonRow & {
        roles: string[];
        permissions: string[];
        managedResources: { id: number; name: string }[];
        department_id: number | null;
        resources: number[];
    };
    stats: { bookings: number; upcoming: number; cancelled: number };
    activity: {
        id: number;
        action: string;
        label: string | null;
        by: string;
        at: string;
        ip: string | null;
    }[];
    departments: { id: number; name: string }[];
    resources: { id: number; name: string }[];
    canAssignResources: boolean;
    accessUrl: string;
};

export default function PersonShow({
    person,
    stats,
    activity,
    departments,
    resources,
    canAssignResources,
    accessUrl,
}: Props) {
    const form = useForm({
        department_id: person.department_id ?? ('' as number | ''),
        phone: person.phone ?? '',
        job_title: person.jobTitle ?? '',
        resources: person.resources,
    });
    const d = form.data;

    return (
        <>
            <Head title={person.name} />
            <PageHeader
                title={person.name}
                badges={
                    <span className="text-sm text-muted-foreground">
                        {person.roles.join(', ') || 'No Booking role'}
                    </span>
                }
                actions={<AccessLink href={accessUrl} />}
            />
            <div className="mb-3 grid grid-cols-3 gap-3">
                <StatCard label="Bookings organized" value={stats.bookings} />
                <StatCard label="Upcoming" value={stats.upcoming} />
                <StatCard label="Cancelled" value={stats.cancelled} />
            </div>
            <div className="grid gap-3 xl:grid-cols-3">
                <div className="grid content-start gap-3">
                    <Panel>
                        <PanelHeader title="Account" />
                        <PanelBody>
                            <DefinitionList
                                items={[
                                    ['E-mail', person.email],
                                    ['Booking role', person.roles.join(', ')],
                                    [
                                        'Manages',
                                        person.managedResources
                                            .map((h) => h.name)
                                            .join(', ') || null,
                                    ],
                                ]}
                            />
                        </PanelBody>
                    </Panel>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.put(appUrl(`/people/${person.id}`), {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <Panel>
                            <PanelHeader
                                title="In Booking"
                                description="Their bookings default to this department"
                            />
                            <PanelBody className="grid gap-3">
                                <Field
                                    label="Department"
                                    error={form.errors.department_id}
                                >
                                    <Select
                                        value={d.department_id}
                                        onChange={(e) =>
                                            form.setData(
                                                'department_id',
                                                e.target.value === ''
                                                    ? ''
                                                    : Number(e.target.value),
                                            )
                                        }
                                    >
                                        <option value="">None</option>
                                        {departments.map((dep) => (
                                            <option key={dep.id} value={dep.id}>
                                                {dep.name}
                                            </option>
                                        ))}
                                    </Select>
                                </Field>
                                <Field label="Phone" error={form.errors.phone}>
                                    <TextInput
                                        value={d.phone}
                                        onChange={(e) =>
                                            form.setData(
                                                'phone',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </Field>
                                <Field
                                    label="Job title"
                                    error={form.errors.job_title}
                                >
                                    <TextInput
                                        value={d.job_title}
                                        onChange={(e) =>
                                            form.setData(
                                                'job_title',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </Field>
                                {canAssignResources && resources.length > 0 && (
                                    <Field label="Manages these resources">
                                        <div className="flex flex-wrap gap-3">
                                            {resources.map((h) => (
                                                <Checkbox
                                                    key={h.id}
                                                    label={h.name}
                                                    checked={d.resources.includes(
                                                        h.id,
                                                    )}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'resources',
                                                            e.target.checked
                                                                ? [
                                                                      ...d.resources,
                                                                      h.id,
                                                                  ]
                                                                : d.resources.filter(
                                                                      (x) =>
                                                                          x !==
                                                                          h.id,
                                                                  ),
                                                        )
                                                    }
                                                />
                                            ))}
                                        </div>
                                    </Field>
                                )}
                                <div>
                                    <Button
                                        type="submit"
                                        disabled={form.processing}
                                    >
                                        Save
                                    </Button>
                                </div>
                            </PanelBody>
                        </Panel>
                    </form>
                </div>
                <Panel className="xl:col-span-2">
                    <PanelHeader title="Recent activity" />
                    <DataTable>
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Action</th>
                                <th>Record</th>
                                <th>By</th>
                                <th>IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            {activity.map((a) => (
                                <tr key={a.id}>
                                    <td className="whitespace-nowrap">
                                        {a.at}
                                    </td>
                                    <td>{humanAction(a.action)}</td>
                                    <td>{a.label}</td>
                                    <td>{a.by}</td>
                                    <td className="text-xs">{a.ip}</td>
                                </tr>
                            ))}
                        </tbody>
                    </DataTable>
                </Panel>
            </div>
        </>
    );
}
