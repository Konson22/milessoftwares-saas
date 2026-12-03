import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import * as branches from '@/routes/organization/branches';

export type BranchRow = {
    id: string;
    name: string;
    code: string;
    isMain: boolean;
    city: string | null;
    status: string;
    statusLabel: string;
    manager: string | null;
};

type Props = {
    branches: (BranchRow & {
        offices: number;
        stores: number;
        staff: number;
        assets: number;
    })[];
    statuses: Record<string, string>;
    managers: Option[];
    can: { manage: boolean };
};

/**
 * Branches (ADR-0040 O1, brief §5): the organization's branches, kept in
 * the Asset app. Exactly one is the main branch.
 */
export default function Branches({
    branches: rows,
    statuses,
    managers,
    can,
}: Props) {
    return (
        <>
            <Head title="Branches" />
            <PageHeader
                title="Branches"
                description="The organization's branches. The main branch is the headquarters' own operations; each branch has its offices, stores, staff and assets in the one register."
            />
            {can.manage && (
                <Panel>
                    <PanelHeader title="New branch" />
                    <PanelBody>
                        <Toggle label="Add a branch">
                            {(done) => (
                                <BranchForm
                                    statuses={statuses}
                                    managers={managers}
                                    onDone={done}
                                />
                            )}
                        </Toggle>
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                <ul className="divide-y">
                    {rows.map((b) => (
                        <li
                            key={b.id}
                            className="flex flex-wrap items-center gap-3 px-4 py-3 text-sm"
                        >
                            <div className="min-w-0 flex-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Link
                                        href={branches.show(b.id).url}
                                        className="font-medium underline-offset-2 hover:underline"
                                    >
                                        {b.name}
                                    </Link>
                                    <span className="text-muted-foreground">
                                        {b.code}
                                    </span>
                                    {b.isMain && (
                                        <Badge tone="info">Main branch</Badge>
                                    )}
                                    {b.status !== 'active' && (
                                        <Badge>{b.statusLabel}</Badge>
                                    )}
                                </div>
                                <div className="text-muted-foreground">
                                    {[
                                        b.city,
                                        b.manager && `manager ${b.manager}`,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </div>
                            </div>
                            <div className="flex flex-wrap gap-3 text-muted-foreground">
                                <span>{b.offices} offices</span>
                                <span>{b.stores} stores</span>
                                <span>{b.staff} staff</span>
                                <span>{b.assets} assets</span>
                            </div>
                        </li>
                    ))}
                </ul>
            </Panel>
        </>
    );
}

export function BranchForm({
    statuses,
    managers,
    branch,
    onDone,
}: {
    statuses: Record<string, string>;
    managers: Option[];
    branch?: BranchRow & {
        country?: string | null;
        region?: string | null;
        address?: string | null;
        phone?: string | null;
        email?: string | null;
        openedOn?: string | null;
        description?: string | null;
        managerId?: string | null;
    };
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        name: branch?.name ?? '',
        code: branch?.code ?? '',
        manager_id: branch?.managerId ?? '',
        country: branch?.country ?? '',
        region: branch?.region ?? '',
        city: branch?.city ?? '',
        address: branch?.address ?? '',
        phone: branch?.phone ?? '',
        email: branch?.email ?? '',
        opened_on: branch?.openedOn ?? '',
        description: branch?.description ?? '',
        status: branch?.status ?? 'active',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));
    const field = (key: keyof typeof data, label: string, type = 'text') => (
        <TextField
            label={label}
            type={type}
            value={String(data[key])}
            onChange={(v) => set({ [key]: v } as Partial<typeof data>)}
            error={errors[key]}
        />
    );

    return (
        <form
            className="grid gap-3 md:grid-cols-3"
            onSubmit={(e) => {
                e.preventDefault();
                const options = { preserveScroll: true, onSuccess: onDone };
                if (branch) {
                    router.put(branches.update(branch.id).url, data, options);
                } else {
                    router.post(branches.store().url, data, options);
                }
            }}
        >
            {field('name', 'Branch name')}
            {field('code', 'Code (optional)')}
            <SelectField
                label="Branch manager"
                value={data.manager_id}
                onChange={(manager_id) => set({ manager_id })}
                options={managers}
                empty="None yet"
                error={errors.manager_id}
            />
            {field('country', 'Country')}
            {field('region', 'State or region')}
            {field('city', 'City')}
            {field('address', 'Physical address')}
            {field('phone', 'Telephone')}
            {field('email', 'Email', 'email')}
            {field('opened_on', 'Opening date', 'date')}
            <SelectField
                label="Status"
                value={data.status}
                onChange={(status) => set({ status })}
                options={Object.entries(statuses).map(([value, label]) => ({
                    value,
                    label,
                }))}
                error={errors.status}
            />
            <TextArea
                label="Description"
                value={data.description}
                onChange={(description) => set({ description })}
                className="md:col-span-3"
            />
            <div className="md:col-span-3">
                <Button type="submit">Save branch</Button>
            </div>
        </form>
    );
}
