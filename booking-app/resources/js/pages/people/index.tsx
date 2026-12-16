import { Head, Link } from '@inertiajs/react';
import { Button } from '@miles/ui/components/ui/button';
import { ExternalLink, Users } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel } from '@miles/ui/components/panel';
import { FilterBar, FilterField } from '@/components/filters';
import { DataTable, Notice, Select, TextInput } from '@/components/ui';
import type { Option } from '@/types';
import { appUrl } from '@/lib/url';

export type PersonRow = {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
    jobTitle: string | null;
    department: { id: number; name: string } | null;
    roles?: string[];
};

type Props = {
    people: PersonRow[];
    filters: Record<string, string | undefined>;
    departments: Option[];
    accessUrl: string;
};

export function AccessLink({ href }: { href: string }) {
    return (
        <Button asChild variant="outline">
            <a href={href}>
                <ExternalLink className="size-4" aria-hidden /> Manage access in
                the workspace
            </a>
        </Button>
    );
}

export default function PeopleIndex({
    people,
    filters,
    departments,
    accessUrl,
}: Props) {
    return (
        <>
            <Head title="People" />
            <PageHeader
                title="People"
                actions={<AccessLink href={accessUrl} />}
            />
            <div className="mb-3">
                <Notice>
                    Everyone with a Booking role in this workspace. Accounts,
                    sign-in and roles are managed on the workspace&apos;s access
                    page; here you set each person&apos;s department, phone and
                    job title.
                </Notice>
            </div>
            <Panel>
                <FilterBar
                    url={appUrl('/people')}
                    initial={{
                        q: filters.q ?? '',
                        department: filters.department ?? '',
                    }}
                >
                    {(v, set) => (
                        <>
                            <FilterField
                                label="Search"
                                className="min-w-48 flex-1"
                            >
                                <TextInput
                                    placeholder="Name, e-mail or job title"
                                    value={v.q}
                                    onChange={(e) => set('q', e.target.value)}
                                />
                            </FilterField>
                            <FilterField label="Department">
                                <Select
                                    value={v.department}
                                    onChange={(e) =>
                                        set('department', e.target.value)
                                    }
                                >
                                    <option value="">Any</option>
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                        </>
                    )}
                </FilterBar>
                {people.length === 0 ? (
                    <EmptyState icon={Users} title="No one here yet">
                        Give people a Booking role on the workspace&apos;s
                        access page.
                    </EmptyState>
                ) : (
                    <DataTable>
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Booking role</th>
                                <th>Department</th>
                                <th>Phone</th>
                            </tr>
                        </thead>
                        <tbody>
                            {people.map((p) => (
                                <tr key={p.id}>
                                    <td>
                                        <Link
                                            href={appUrl(`/people/${p.id}`)}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            {p.name}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {p.email}
                                            {p.jobTitle && ` · ${p.jobTitle}`}
                                        </p>
                                    </td>
                                    <td>{p.roles?.join(', ') || '—'}</td>
                                    <td>{p.department?.name ?? '—'}</td>
                                    <td className="whitespace-nowrap">
                                        {p.phone ?? '—'}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </DataTable>
                )}
            </Panel>
        </>
    );
}
