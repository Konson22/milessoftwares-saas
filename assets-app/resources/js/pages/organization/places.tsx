import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import * as places from '@/routes/organization/places';

type Place = {
    id: string;
    name: string;
    code: string | null;
    kind: string;
    branchId: string | null;
    branch: string | null;
    departmentId: string | null;
    department: string | null;
    officeType: string | null;
    officeTypeLabel: string | null;
    building: string | null;
    floor: string | null;
    room: string | null;
    description: string | null;
    responsibleId: string | null;
    responsible: string | null;
    active: boolean;
    assigned: number;
    located: number;
};

type Props = {
    kind: 'office' | 'store';
    places: Place[];
    branches: Option[];
    branch: string | null;
    departments: Option[];
    officeTypes: Record<string, string>;
    staff: Option[];
    can: { manage: boolean };
};

/**
 * Offices and stores of the branches (ADR-0040 O1, brief §7, §14): places
 * of the one place model, each in a branch, with a responsible person.
 */
export default function Places(props: Props) {
    const { kind, places: rows, branches, branch, can } = props;
    const noun = kind === 'store' ? 'Store' : 'Office';

    return (
        <>
            <Head title={`${noun}s`} />
            <PageHeader
                title={`${noun}s`}
                description={
                    kind === 'store'
                        ? 'Stores hold unallocated assets: new, returned, spare and awaiting allocation. They use the one asset register.'
                        : 'Offices are places where assets are used: assigned to the office itself (shared, with a responsible custodian) or to staff working there.'
                }
            />
            <div className="mb-4 w-72">
                <SelectField
                    label="Branch"
                    value={branch ?? ''}
                    onChange={(value) =>
                        router.get(
                            places.index({ kind }).url,
                            value ? { branch: value } : {},
                            { preserveState: true },
                        )
                    }
                    options={branches}
                    empty="Every branch"
                />
            </div>
            {can.manage && (
                <Panel>
                    <PanelHeader title={`New ${noun.toLowerCase()}`} />
                    <PanelBody>
                        <Toggle label={`Add a ${noun.toLowerCase()}`}>
                            {(done) => <PlaceForm {...props} onDone={done} />}
                        </Toggle>
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                {rows.length === 0 ? (
                    <PanelBody>
                        <p className="text-sm text-muted-foreground">
                            None yet.
                        </p>
                    </PanelBody>
                ) : (
                    <ul className="divide-y">
                        {rows.map((p) => (
                            <li
                                key={p.id}
                                className="grid gap-1 px-4 py-3 text-sm"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">
                                        {p.name}
                                    </span>
                                    {p.code && (
                                        <span className="text-muted-foreground">
                                            {p.code}
                                        </span>
                                    )}
                                    {p.officeTypeLabel && (
                                        <Badge>{p.officeTypeLabel}</Badge>
                                    )}
                                    {!p.active && <Badge>Inactive</Badge>}
                                </div>
                                <div className="text-muted-foreground">
                                    {[
                                        p.branch,
                                        p.department,
                                        [
                                            p.building,
                                            p.floor && `floor ${p.floor}`,
                                            p.room && `room ${p.room}`,
                                        ]
                                            .filter(Boolean)
                                            .join(', '),
                                        p.responsible &&
                                            `responsible ${p.responsible}`,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </div>
                                <div>
                                    {p.assigned} asset(s) assigned to it ·{' '}
                                    {p.located} asset(s) located here
                                </div>
                                {can.manage && (
                                    <Toggle label="Change" variant="outline">
                                        {(done) => (
                                            <PlaceForm
                                                {...props}
                                                place={p}
                                                onDone={done}
                                            />
                                        )}
                                    </Toggle>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
        </>
    );
}

function PlaceForm({
    kind,
    branches,
    branch,
    departments,
    officeTypes,
    staff,
    place,
    onDone,
}: Props & { place?: Place; onDone: () => void }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        name: place?.name ?? '',
        code: place?.code ?? '',
        branch_id: place?.branchId ?? branch ?? '',
        department_id: place?.departmentId ?? '',
        office_type: place?.officeType ?? '',
        building: place?.building ?? '',
        floor: place?.floor ?? '',
        room: place?.room ?? '',
        responsible_person_id: place?.responsibleId ?? '',
        description: place?.description ?? '',
        active: place?.active ?? true,
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-3 md:grid-cols-3"
            onSubmit={(e) => {
                e.preventDefault();
                const options = { preserveScroll: true, onSuccess: onDone };
                if (place) {
                    router.put(
                        places.update({ kind, place: place.id }).url,
                        data,
                        options,
                    );
                } else {
                    router.post(places.store({ kind }).url, data, options);
                }
            }}
        >
            <TextField
                label="Name"
                value={data.name}
                onChange={(name) => set({ name })}
                error={errors.name}
            />
            <TextField
                label="Code (optional)"
                value={data.code}
                onChange={(code) => set({ code })}
                error={errors.code}
            />
            <SelectField
                label="Branch"
                value={data.branch_id}
                onChange={(branch_id) => set({ branch_id })}
                options={branches}
                empty="Choose…"
                error={errors.branch_id}
            />
            <SelectField
                label="Department (optional)"
                value={data.department_id}
                onChange={(department_id) => set({ department_id })}
                options={departments}
                empty="None"
                error={errors.department_id}
            />
            {kind === 'office' && (
                <SelectField
                    label="Office type"
                    value={data.office_type}
                    onChange={(office_type) => set({ office_type })}
                    options={Object.entries(officeTypes).map(
                        ([value, label]) => ({ value, label }),
                    )}
                    empty="Not set"
                />
            )}
            <SelectField
                label={kind === 'store' ? 'Storekeeper' : 'Responsible officer'}
                value={data.responsible_person_id}
                onChange={(responsible_person_id) =>
                    set({ responsible_person_id })
                }
                options={staff}
                empty="None yet"
                error={errors.responsible_person_id}
            />
            <TextField
                label="Building"
                value={data.building}
                onChange={(building) => set({ building })}
            />
            <TextField
                label="Floor"
                value={data.floor}
                onChange={(floor) => set({ floor })}
            />
            <TextField
                label="Room number"
                value={data.room}
                onChange={(room) => set({ room })}
            />
            <TextArea
                label="Description"
                value={data.description}
                onChange={(description) => set({ description })}
                className="md:col-span-3"
            />
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={data.active}
                    onChange={(e) => set({ active: e.target.checked })}
                />
                In use
            </label>
            <div className="md:col-span-3">
                <Button type="submit">Save</Button>
            </div>
        </form>
    );
}
