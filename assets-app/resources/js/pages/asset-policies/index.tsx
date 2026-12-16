import { Head, Link, router, usePage } from '@inertiajs/react';
import { ScrollText } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import * as routes from '@/routes/asset-policies';

type Row = {
    id: string;
    title: string;
    topic: string;
    archived: boolean;
    version: number | null;
    effectiveFrom: string | null;
    forMe: boolean;
    acknowledgedByMe: boolean;
    outstanding: number | null;
    audience: number | null;
};

type Props = {
    policies: Row[];
    topics: Record<string, string>;
    departments: Option[];
    can: { manage: boolean };
};

/**
 * Acceptable-use and asset policies (ADR-0039 phase A3, brief §19). Each
 * member sees the policies addressed to them and acknowledges the version
 * in force; managers see who has not.
 */
export default function AssetPoliciesIndex({
    policies,
    topics,
    departments,
    can,
}: Props) {
    const toAcknowledge = policies.filter(
        (p) => p.forMe && !p.acknowledgedByMe && !p.archived,
    );

    return (
        <>
            <Head title="Asset policies" />
            <PageHeader
                title="Asset policies"
                description="Rules for using and looking after the organization's ICT assets. Read each policy addressed to you and acknowledge the version in force."
            />
            {toAcknowledge.length > 0 && (
                <Panel>
                    <PanelHeader title="Waiting for your acknowledgement" />
                    <PanelBody>
                        <ul className="grid gap-2 text-sm">
                            {toAcknowledge.map((p) => (
                                <li key={p.id}>
                                    <Link
                                        href={routes.show(p.id).url}
                                        className="font-medium underline-offset-2 hover:underline"
                                    >
                                        {p.title}
                                    </Link>{' '}
                                    (version {p.version})
                                </li>
                            ))}
                        </ul>
                    </PanelBody>
                </Panel>
            )}
            {can.manage && (
                <Panel>
                    <PanelHeader title="New policy" />
                    <PanelBody>
                        <Toggle label="Write a policy">
                            {() => (
                                <NewPolicy
                                    topics={topics}
                                    departments={departments}
                                />
                            )}
                        </Toggle>
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                {policies.length === 0 ? (
                    <PanelBody>
                        <EmptyState icon={ScrollText} title="No policies yet" />
                    </PanelBody>
                ) : (
                    <ul className="divide-y">
                        {policies.map((p) => (
                            <li
                                key={p.id}
                                className="flex flex-wrap items-center gap-3 px-4 py-3 text-sm"
                            >
                                <div className="min-w-0 flex-1">
                                    <Link
                                        href={routes.show(p.id).url}
                                        className="font-medium underline-offset-2 hover:underline"
                                    >
                                        {p.title}
                                    </Link>
                                    <div className="text-muted-foreground">
                                        {p.topic}
                                        {p.version !== null
                                            ? ` · version ${p.version} from ${p.effectiveFrom}`
                                            : ' · not published yet'}
                                    </div>
                                </div>
                                {p.archived && <Badge>Archived</Badge>}
                                {p.forMe && (
                                    <Badge
                                        tone={
                                            p.acknowledgedByMe
                                                ? 'success'
                                                : 'warning'
                                        }
                                    >
                                        {p.acknowledgedByMe
                                            ? 'You acknowledged it'
                                            : 'To acknowledge'}
                                    </Badge>
                                )}
                                {p.outstanding !== null &&
                                    p.version !== null && (
                                        <Badge
                                            tone={
                                                p.outstanding > 0
                                                    ? 'warning'
                                                    : 'success'
                                            }
                                        >
                                            {p.outstanding} of {p.audience} not
                                            acknowledged
                                        </Badge>
                                    )}
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
        </>
    );
}

function NewPolicy({
    topics,
    departments,
}: {
    topics: Record<string, string>;
    departments: Option[];
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        title: '',
        topic: 'permitted_use',
        audience: 'everyone',
        department_ids: [] as string[],
        content: '',
        effective_from: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(routes.store().url, data);
            }}
        >
            <TextField
                label="Title"
                value={data.title}
                onChange={(title) => set({ title })}
                error={errors.title}
            />
            <SelectField
                label="Topic"
                value={data.topic}
                onChange={(topic) => set({ topic })}
                options={Object.entries(topics).map(([value, label]) => ({
                    value,
                    label,
                }))}
            />
            <SelectField
                label="Addressed to"
                value={data.audience}
                onChange={(audience) => set({ audience })}
                options={[
                    { value: 'everyone', label: 'Everyone' },
                    { value: 'departments', label: 'Some departments' },
                ]}
            />
            <TextField
                label="Effective from"
                type="date"
                value={data.effective_from}
                onChange={(effective_from) => set({ effective_from })}
                hint="Today if left empty."
            />
            {data.audience === 'departments' && (
                <fieldset className="grid gap-1 text-sm md:col-span-2">
                    <legend className="mb-1 font-medium">Departments</legend>
                    {departments.map((d) => (
                        <label
                            key={d.value}
                            className="flex items-center gap-2"
                        >
                            <input
                                type="checkbox"
                                checked={data.department_ids.includes(d.value)}
                                onChange={(e) =>
                                    set({
                                        department_ids: e.target.checked
                                            ? [...data.department_ids, d.value]
                                            : data.department_ids.filter(
                                                  (x) => x !== d.value,
                                              ),
                                    })
                                }
                            />
                            {d.label}
                        </label>
                    ))}
                    {errors.department_ids && (
                        <p className="text-destructive">
                            {errors.department_ids}
                        </p>
                    )}
                </fieldset>
            )}
            <TextArea
                label="Policy text"
                value={data.content}
                onChange={(content) => set({ content })}
                rows={10}
                error={errors.content}
                className="md:col-span-2"
            />
            <div className="md:col-span-2">
                <Button type="submit">Save as draft</Button>
            </div>
        </form>
    );
}
