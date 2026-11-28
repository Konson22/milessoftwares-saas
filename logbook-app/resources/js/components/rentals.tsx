import { Link, router, usePage } from '@inertiajs/react';
import { Handshake } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { create, show } from '@/routes/rentals';
import * as parties from '@/routes/rentals/parties';

export type RentalLabels = {
    statuses: Record<string, string>;
    directions: Record<string, string>;
    kinds: Record<string, string>;
    maintenanceBy: Record<string, string>;
};

export type RentalRow = {
    id: string;
    reference: string;
    direction: 'inbound' | 'outbound';
    status: string;
    party: string;
    startsAt: string;
    endsAt: string;
    overdue: boolean;
    dueSoon: boolean;
    assets: string[];
    responsible: string | null;
};

export type PartyRow = {
    id: string;
    kind: 'customer' | 'provider' | 'both';
    name: string;
    contactPerson: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    reference: string | null;
    notes: string | null;
    active: boolean;
    openAgreements?: number;
};

const TONE: Record<
    string,
    'neutral' | 'info' | 'success' | 'warning' | 'danger'
> = {
    draft: 'neutral',
    reserved: 'info',
    active: 'success',
    returned: 'warning',
    closed: 'neutral',
    cancelled: 'neutral',
};

export function RentalStatus({
    row,
    labels,
}: {
    row: Pick<RentalRow, 'status' | 'overdue' | 'dueSoon'>;
    labels: RentalLabels;
}) {
    if (row.overdue) {
        return <Badge tone="danger">Overdue</Badge>;
    }

    return (
        <span className="inline-flex flex-wrap gap-1">
            <Badge tone={TONE[row.status] ?? 'neutral'}>
                {labels.statuses[row.status] ?? row.status}
            </Badge>
            {row.dueSoon && <Badge tone="warning">Due soon</Badge>}
        </span>
    );
}

export function RentalTable({
    rows,
    labels,
}: {
    rows: RentalRow[];
    labels: RentalLabels;
}) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead className="border-b text-left text-xs text-muted-foreground">
                    <tr>
                        <th className="px-4 py-2 font-medium">Agreement</th>
                        <th className="px-4 py-2 font-medium">Assets</th>
                        <th className="px-4 py-2 font-medium">Period</th>
                        <th className="px-4 py-2 font-medium">Status</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r) => (
                        <tr
                            key={r.id}
                            className="border-b align-top last:border-0"
                        >
                            <td className="px-4 py-2">
                                <Link
                                    href={show(r.id)}
                                    className="font-medium hover:underline"
                                >
                                    {r.reference}
                                </Link>
                                <div className="text-muted-foreground">
                                    {labels.directions[r.direction]} · {r.party}
                                </div>
                            </td>
                            <td className="px-4 py-2">
                                {r.assets.join(', ') || '—'}
                            </td>
                            <td className="px-4 py-2 whitespace-nowrap">
                                {r.startsAt}
                                <div className="text-muted-foreground">
                                    to {r.endsAt}
                                </div>
                            </td>
                            <td className="px-4 py-2">
                                <RentalStatus row={r} labels={labels} />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/** Add or change a customer or provider. */
export function PartyForm({
    party,
    kinds,
    onDone,
}: {
    party?: PartyRow;
    kinds: Record<string, string>;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        kind: party?.kind ?? 'customer',
        name: party?.name ?? '',
        contact_person: party?.contactPerson ?? '',
        phone: party?.phone ?? '',
        email: party?.email ?? '',
        address: party?.address ?? '',
        reference: party?.reference ?? '',
        notes: party?.notes ?? '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                const options = { preserveScroll: true, onSuccess: onDone };
                if (party) {
                    router.put(parties.update(party.id).url, data, options);
                } else {
                    router.post(parties.store().url, data, options);
                }
            }}
        >
            <TextField
                label="Name"
                value={data.name}
                onChange={(name) => set({ name })}
                error={errors.name}
                required
            />
            <SelectField
                label="Is a"
                value={data.kind}
                onChange={(kind) => set({ kind: kind as PartyRow['kind'] })}
                options={Object.entries(kinds).map(([value, label]) => ({
                    value,
                    label,
                }))}
                error={errors.kind}
                hint="Customers hire assets from us; providers hire assets to us."
            />
            <TextField
                label="Contact person"
                value={data.contact_person}
                onChange={(contact_person) => set({ contact_person })}
            />
            <TextField
                label="Phone"
                value={data.phone}
                onChange={(phone) => set({ phone })}
            />
            <TextField
                label="Email"
                type="email"
                value={data.email}
                onChange={(email) => set({ email })}
                error={errors.email}
            />
            <TextField
                label="Their reference or ID"
                value={data.reference}
                onChange={(reference) => set({ reference })}
            />
            <TextField
                label="Address"
                value={data.address}
                onChange={(address) => set({ address })}
                className="sm:col-span-2"
            />
            <TextArea
                label="Notes"
                value={data.notes}
                onChange={(notes) => set({ notes })}
                className="sm:col-span-2"
            />
            <div className="sm:col-span-2">
                <Button type="submit">{party ? 'Save' : 'Add'}</Button>
            </div>
        </form>
    );
}

export type AssetRentals = {
    state: {
        state: 'hired_out' | 'hired_in' | 'reserved';
        agreement: string;
        reference: string;
        until: string;
    } | null;
    agreements: RentalRow[];
    canCreate: boolean;
    labels: RentalLabels;
} | null;

const STATE: Record<string, string> = {
    hired_out: 'Hired out until',
    hired_in: 'Hired in until',
    reserved: 'Reserved from',
};

/** The asset page's Rentals tab. */
export function AssetRentalsPanel({
    resourceId,
    data,
}: {
    resourceId: string;
    data: NonNullable<AssetRentals>;
}) {
    return (
        <Panel>
            <PanelHeader
                title={`Rentals (${data.agreements.length})`}
                description={
                    data.state
                        ? `${STATE[data.state.state]} ${data.state.until} (${data.state.reference})`
                        : 'Not on hire or reserved now.'
                }
                actions={
                    data.canCreate && (
                        <Button asChild size="sm" variant="outline">
                            <Link
                                href={create({
                                    query: { resource: resourceId },
                                })}
                            >
                                New agreement
                            </Link>
                        </Button>
                    )
                }
            />
            {data.agreements.length === 0 ? (
                <PanelBody>
                    <EmptyState icon={Handshake} title="Never hired">
                        Agreements that include this asset show here.
                    </EmptyState>
                </PanelBody>
            ) : (
                <RentalTable rows={data.agreements} labels={data.labels} />
            )}
        </Panel>
    );
}
