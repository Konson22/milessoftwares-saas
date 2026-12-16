import { Head, Link, router, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Check, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { RentalLabels } from '@/components/rentals';
import type { Option } from '@/lib/logbook';
import { index, show, store, update } from '@/routes/rentals';

type Props = {
    agreement: {
        id: string;
        reference: string;
        status: string;
        revision: number;
    } | null;
    initial: Partial<Record<string, string | string[]>>;
    parties: (Option & { kind: string })[];
    assets: (Option & { ownership: string | null })[];
    locations: Option[];
    departments: Option[];
    members: Option[];
    labels: RentalLabels;
};

/** Draft or change a rental agreement (ADR-0035 R1). No amounts. */
export default function RentalForm({
    agreement,
    initial,
    parties,
    assets,
    locations,
    departments,
    members,
    labels,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const str = (key: string, fallback = '') =>
        typeof initial[key] === 'string' ? (initial[key] as string) : fallback;
    const [data, setData] = useState({
        direction: str('direction', 'outbound'),
        party_id: str('party_id'),
        starts_at: str('starts_at'),
        ends_at: str('ends_at'),
        terms: str('terms'),
        maintenance_by: str('maintenance_by', 'owner'),
        maintenance_note: str('maintenance_note'),
        remind_days_before: str('remind_days_before', '2'),
        pickup_location_id: str('pickup_location_id'),
        return_location_id: str('return_location_id'),
        department_id: str('department_id'),
        responsible_id: str('responsible_id'),
        resource_ids: Array.isArray(initial.resource_ids)
            ? initial.resource_ids
            : [],
    });
    const [find, setFind] = useState('');
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));
    const partyOptions = parties.filter(
        (p) =>
            p.kind === 'both' ||
            p.kind ===
                (data.direction === 'outbound' ? 'customer' : 'provider'),
    );
    const shown = useMemo(() => {
        const term = find.trim().toLowerCase();

        return assets
            .filter(
                (a) =>
                    data.resource_ids.includes(a.value) ||
                    term === '' ||
                    a.label.toLowerCase().includes(term),
            )
            .slice(0, 200);
    }, [assets, find, data.resource_ids]);
    const title = agreement
        ? `Change ${agreement.reference}`
        : 'New rental agreement';

    return (
        <>
            <Head title={title} />
            <PageHeader
                title={title}
                description={
                    <Link
                        href={agreement ? show(agreement.id) : index()}
                        className="hover:underline"
                    >
                        {agreement ? agreement.reference : 'Rentals & hire'}
                    </Link>
                }
            />
            <form
                className="grid gap-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    const payload = {
                        ...data,
                        pickup_location_id: data.pickup_location_id || null,
                        return_location_id: data.return_location_id || null,
                        department_id: data.department_id || null,
                        responsible_id: data.responsible_id || null,
                    };
                    if (agreement) {
                        router.put(update(agreement.id).url, {
                            ...payload,
                            revision: agreement.revision,
                        });
                    } else {
                        router.post(store().url, payload);
                    }
                }}
            >
                <Panel>
                    <PanelHeader title="Agreement" />
                    <PanelBody className="grid gap-4 sm:grid-cols-2">
                        <SelectField
                            label="Direction"
                            value={data.direction}
                            onChange={(direction) =>
                                set({ direction, party_id: '' })
                            }
                            options={[
                                {
                                    value: 'outbound',
                                    label: 'Hired out (we give our asset to a customer)',
                                },
                                {
                                    value: 'inbound',
                                    label: 'Hired in (a provider gives us their asset)',
                                },
                            ]}
                            error={errors.direction}
                        />
                        <SelectField
                            label={
                                data.direction === 'outbound'
                                    ? 'Customer'
                                    : 'Provider'
                            }
                            value={data.party_id}
                            onChange={(party_id) => set({ party_id })}
                            options={partyOptions}
                            empty="Choose…"
                            error={errors.party_id}
                            hint={
                                partyOptions.length === 0
                                    ? 'Add one first under Customers & providers.'
                                    : undefined
                            }
                        />
                        <TextField
                            label="Starts"
                            type="datetime-local"
                            value={data.starts_at}
                            onChange={(starts_at) => set({ starts_at })}
                            error={errors.starts_at}
                            required
                        />
                        <TextField
                            label="Agreed return"
                            type="datetime-local"
                            value={data.ends_at}
                            onChange={(ends_at) => set({ ends_at })}
                            error={errors.ends_at}
                            required
                        />
                        <SelectField
                            label="Handed over at"
                            value={data.pickup_location_id}
                            onChange={(pickup_location_id) =>
                                set({ pickup_location_id })
                            }
                            options={locations}
                            empty="Not set"
                            error={errors.pickup_location_id}
                        />
                        <SelectField
                            label="Returned to"
                            value={data.return_location_id}
                            onChange={(return_location_id) =>
                                set({ return_location_id })
                            }
                            options={locations}
                            empty="Not set"
                            error={errors.return_location_id}
                        />
                        <SelectField
                            label="Responsible here"
                            value={data.responsible_id}
                            onChange={(responsible_id) =>
                                set({ responsible_id })
                            }
                            options={members}
                            empty="Nobody in particular"
                            error={errors.responsible_id}
                            hint="Receives the return reminders."
                        />
                        <SelectField
                            label="Department"
                            value={data.department_id}
                            onChange={(department_id) => set({ department_id })}
                            options={departments}
                            empty="None"
                            error={errors.department_id}
                        />
                    </PanelBody>
                </Panel>

                <Panel>
                    <PanelHeader
                        title={`Assets (${data.resource_ids.length})`}
                        description={
                            data.direction === 'inbound'
                                ? 'Register the hired-in asset first (ownership: rented or leased), then add it here.'
                                : 'The assets handed over to the customer.'
                        }
                    />
                    <PanelBody className="grid gap-3">
                        <Input
                            value={find}
                            onChange={(e) => setFind(e.target.value)}
                            placeholder="Find by code or name"
                            aria-label="Find assets"
                            className="sm:w-80"
                        />
                        <div className="grid max-h-80 gap-1 overflow-y-auto sm:grid-cols-2">
                            {shown.map((a) => (
                                <Check
                                    key={a.value}
                                    label={a.label}
                                    checked={data.resource_ids.includes(
                                        a.value,
                                    )}
                                    onChange={(on) =>
                                        set({
                                            resource_ids: on
                                                ? [
                                                      ...data.resource_ids,
                                                      a.value,
                                                  ]
                                                : data.resource_ids.filter(
                                                      (id) => id !== a.value,
                                                  ),
                                        })
                                    }
                                />
                            ))}
                        </div>
                        {errors.resource_ids && (
                            <p className="text-sm text-destructive">
                                {errors.resource_ids}
                            </p>
                        )}
                    </PanelBody>
                </Panel>

                <Panel>
                    <PanelHeader title="Terms and maintenance" />
                    <PanelBody className="grid gap-4 sm:grid-cols-2">
                        <TextArea
                            label="Terms and conditions"
                            value={data.terms}
                            onChange={(terms) => set({ terms })}
                            className="sm:col-span-2"
                            rows={5}
                        />
                        <SelectField
                            label="Maintained during the hire by"
                            value={data.maintenance_by}
                            onChange={(maintenance_by) =>
                                set({ maintenance_by })
                            }
                            options={Object.entries(labels.maintenanceBy).map(
                                ([value, label]) => ({ value, label }),
                            )}
                            error={errors.maintenance_by}
                        />
                        <TextField
                            label="Maintenance note"
                            value={data.maintenance_note}
                            onChange={(maintenance_note) =>
                                set({ maintenance_note })
                            }
                        />
                        <TextField
                            label="Remind before the return (days, 0 = no reminder)"
                            type="number"
                            min="0"
                            value={data.remind_days_before}
                            onChange={(remind_days_before) =>
                                set({ remind_days_before })
                            }
                            error={errors.remind_days_before}
                        />
                    </PanelBody>
                </Panel>

                {errors.agreement && (
                    <p className="text-sm text-destructive">
                        {errors.agreement}
                    </p>
                )}
                <div className="flex gap-2">
                    <Button type="submit">
                        {agreement ? 'Save' : 'Save as draft'}
                    </Button>
                    <Button asChild variant="outline">
                        <Link href={agreement ? show(agreement.id) : index()}>
                            Back
                        </Link>
                    </Button>
                </div>
            </form>
        </>
    );
}
