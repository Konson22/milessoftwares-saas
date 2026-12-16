import { ScanSearch } from 'lucide-react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Pagination } from '@/components/entries-table';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option, Paginated } from '@/lib/logbook';
import { show, store } from '@/routes/verifications';

export type SessionRow = {
    id: string;
    reference: string;
    title: string;
    status: 'open' | 'closed';
    location: string | null;
    department: string | null;
    category: string | null;
    startedBy: string;
    createdAt: string | null;
    closedBy: string | null;
    closedAt: string | null;
    total: number;
    checked: number;
    summary: Record<string, number> | null;
    notes: string | null;
    dueOn: string | null;
    overdue: boolean;
    officers: string[];
    holder: string | null;
    discrepancies: number;
};

type Props = {
    sessions: Paginated<SessionRow>;
    canStart: boolean;
    options: {
        locations: Option[];
        departments: Option[];
        categories: Option[];
        members: Option[];
        people: Option[];
        branches?: Option[];
        subcategories?: (Option & { categoryId: string })[];
    };
};

function StartForm({ options }: { options: Props['options'] }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        title: '',
        location_id: '',
        department_id: '',
        category_id: '',
        branch_id: '',
        subcategory_id: '',
        notes: '',
        due_on: '',
        officer_ids: [] as string[],
        holder_type: '',
        holder_id: '',
        all_assets: false,
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(store().url, {
                    ...data,
                    location_id: data.location_id || null,
                    department_id: data.department_id || null,
                    category_id: data.category_id || null,
                    branch_id: data.branch_id || null,
                    subcategory_id: data.subcategory_id || null,
                    due_on: data.due_on || null,
                    holder_type: data.holder_type || null,
                    holder_id: data.holder_id || null,
                });
            }}
        >
            <TextField
                label="Name"
                value={data.title}
                onChange={(title) => set({ title })}
                placeholder="Head office count, June"
                error={errors.title}
                className="sm:col-span-2"
                required
            />
            <SelectField
                label="Location (and the places in it)"
                value={data.location_id}
                onChange={(location_id) => set({ location_id })}
                options={options.locations}
                empty="Any location"
                error={errors.location_id}
            />
            <SelectField
                label="Department"
                value={data.department_id}
                onChange={(department_id) => set({ department_id })}
                options={options.departments}
                empty="Any department"
                error={errors.department_id}
            />
            <SelectField
                label="Category"
                value={data.category_id}
                onChange={(category_id) =>
                    set({ category_id, subcategory_id: '' })
                }
                options={options.categories}
                empty="Any category"
            />
            <SelectField
                label="Subcategory"
                value={data.subcategory_id}
                onChange={(subcategory_id) => set({ subcategory_id })}
                options={(options.subcategories ?? []).filter(
                    (s) =>
                        data.category_id === '' ||
                        s.categoryId === data.category_id,
                )}
                empty="Any subcategory"
                error={errors.subcategory_id}
            />
            {(options.branches?.length ?? 0) > 1 && (
                <SelectField
                    label="Branch"
                    value={data.branch_id}
                    onChange={(branch_id) => set({ branch_id })}
                    options={options.branches ?? []}
                    empty="Any branch"
                    error={errors.branch_id}
                />
            )}
            <SelectField
                label="One custodian's assets"
                value={data.holder_type}
                onChange={(holder_type) => set({ holder_type, holder_id: '' })}
                options={[
                    { value: 'user', label: 'A member' },
                    { value: 'person', label: 'A person without a login' },
                ]}
                empty="Any custodian"
            />
            {data.holder_type !== '' && (
                <SelectField
                    label="Custodian"
                    value={data.holder_id}
                    onChange={(holder_id) => set({ holder_id })}
                    options={
                        data.holder_type === 'user'
                            ? options.members
                            : options.people
                    }
                    empty="Choose…"
                    error={errors.holder_id}
                />
            )}
            <TextField
                label="Due"
                type="date"
                value={data.due_on}
                onChange={(due_on) => set({ due_on })}
            />
            <label className="grid gap-1 text-sm">
                <span className="font-medium">Verification officers</span>
                <select
                    multiple
                    className="min-h-24 rounded-md border px-2 py-1"
                    value={data.officer_ids}
                    onChange={(e) =>
                        set({
                            officer_ids: Array.from(
                                e.target.selectedOptions,
                            ).map((o) => o.value),
                        })
                    }
                >
                    {options.members.map((m) => (
                        <option key={m.value} value={m.value}>
                            {m.label}
                        </option>
                    ))}
                </select>
                {errors.officer_ids && (
                    <span className="text-destructive">
                        {errors.officer_ids}
                    </span>
                )}
            </label>
            <label className="flex items-center gap-2 text-sm sm:col-span-2">
                <input
                    type="checkbox"
                    checked={data.all_assets}
                    onChange={(e) => set({ all_assets: e.target.checked })}
                />
                Every asset (within your reach), whatever its place
            </label>
            <TextArea
                label="Notes (optional)"
                value={data.notes}
                onChange={(notes) => set({ notes })}
                className="sm:col-span-2"
            />
            <p className="text-xs text-muted-foreground sm:col-span-2">
                Every current asset matching what you choose is listed to check.
                Assets found there that are not on the list can be added during
                the count.
            </p>
            <div className="sm:col-span-2">
                <Button type="submit">Start count</Button>
            </div>
        </form>
    );
}

/** Physical verification counts (ADR-0034 phase 3). */
export default function VerificationsIndex({
    sessions,
    canStart,
    options,
}: Props) {
    return (
        <>
            <Head title="Verification counts" />
            <PageHeader
                title="Verification counts"
                description="Check that assets are where the register says, in the condition it says."
                actions={
                    canStart && (
                        <Toggle label="Start a count">
                            {() => <StartForm options={options} />}
                        </Toggle>
                    )
                }
            />
            <Panel>
                {sessions.data.length === 0 ? (
                    <PanelBody>
                        <EmptyState icon={ScanSearch} title="No counts yet">
                            Start one for a location, department or category.
                        </EmptyState>
                    </PanelBody>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="border-b text-left text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        Count
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Scope
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Checked
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Status
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {sessions.data.map((s) => (
                                    <tr
                                        key={s.id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-4 py-2">
                                            <Link
                                                href={show(s.id)}
                                                className="font-medium hover:underline"
                                            >
                                                {s.reference}
                                            </Link>
                                            <div className="text-muted-foreground">
                                                {s.title}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2">
                                            {[
                                                s.location,
                                                s.department,
                                                s.category,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </td>
                                        <td className="px-4 py-2">
                                            {s.checked} of {s.total}
                                            {s.summary &&
                                                (s.summary.missing ?? 0) > 0 &&
                                                ` · ${s.summary.missing} missing`}
                                        </td>
                                        <td className="px-4 py-2">
                                            <Badge
                                                tone={
                                                    s.status === 'open'
                                                        ? 'info'
                                                        : 'success'
                                                }
                                            >
                                                {s.status === 'open'
                                                    ? 'Open'
                                                    : 'Closed'}
                                            </Badge>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination page={sessions} />
            </Panel>
        </>
    );
}
