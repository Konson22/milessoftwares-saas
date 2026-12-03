import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import * as routes from '@/routes/asset-policies';

type Version = {
    id: string;
    version: number;
    status: 'draft' | 'published' | 'superseded';
    content: string;
    changeNote: string | null;
    effectiveFrom: string;
    publishedAt: string | null;
    publishedBy: string | null;
    acknowledgements: number;
};

type StatusRow = {
    type: string;
    id: string;
    name: string;
    acknowledged: boolean;
    at: string | null;
    method: string | null;
};

type Props = {
    policy: {
        id: string;
        title: string;
        topicLabel: string;
        audience: string;
        departments: string[];
        archived: boolean;
    };
    versions: Version[];
    mine: string | null;
    forMe: boolean;
    status: StatusRow[] | null;
    history:
        | {
              id: string;
              holder: string;
              version: number;
              at: string;
              method: string;
              note: string | null;
          }[]
        | null;
    options: { members: Option[]; people: Option[] } | null;
    can: { manage: boolean };
};

const when = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString() : '';

/** One policy: the version in force, its history and who acknowledged it. */
export default function AssetPolicyShow({
    policy,
    versions,
    mine,
    forMe,
    status,
    history,
    options,
    can,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const current = versions.find((v) => v.status === 'published');
    const draft = versions.find((v) => v.status === 'draft');
    const outstanding = status?.filter((s) => !s.acknowledged) ?? [];

    return (
        <>
            <Head title={policy.title} />
            <PageHeader
                title={policy.title}
                description={`${policy.topicLabel} · addressed to ${
                    policy.audience === 'everyone'
                        ? 'everyone'
                        : policy.departments.join(', ')
                }`}
            />
            {errors.policy && (
                <p className="text-sm text-destructive">{errors.policy}</p>
            )}
            <Panel>
                <PanelHeader
                    title={
                        current
                            ? `Version ${current.version} — in force from ${current.effectiveFrom}`
                            : 'Not published yet'
                    }
                />
                <PanelBody>
                    {current ? (
                        <div className="grid gap-4">
                            <div className="text-sm whitespace-pre-line">
                                {current.content}
                            </div>
                            {forMe &&
                                (mine ? (
                                    <Badge tone="success">
                                        You acknowledged this version on{' '}
                                        {when(mine)}
                                    </Badge>
                                ) : (
                                    <div>
                                        <ActionButton
                                            url={
                                                routes.acknowledge(policy.id)
                                                    .url
                                            }
                                            label="I have read and accept this policy"
                                            confirm="Record that you have read and accept this version?"
                                        />
                                    </div>
                                ))}
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            Nobody is asked to acknowledge it until a version is
                            published.
                        </p>
                    )}
                </PanelBody>
            </Panel>

            {can.manage && !policy.archived && (
                <Panel>
                    <PanelHeader
                        title={
                            draft
                                ? `Draft of version ${draft.version}`
                                : 'Next version'
                        }
                    />
                    <PanelBody>
                        <DraftForm
                            policyId={policy.id}
                            draft={draft}
                            base={draft?.content ?? current?.content ?? ''}
                        />
                        {draft && (
                            <div className="mt-4 flex flex-wrap gap-2">
                                <ActionButton
                                    url={routes.publish(policy.id).url}
                                    label={`Publish version ${draft.version}`}
                                    confirm={
                                        current
                                            ? `Publish version ${draft.version}? Version ${current.version} is superseded and everyone addressed is asked to acknowledge the new one. Earlier acknowledgements are kept.`
                                            : `Publish version ${draft.version}? Everyone addressed is asked to acknowledge it.`
                                    }
                                />
                            </div>
                        )}
                    </PanelBody>
                </Panel>
            )}

            {status && current && (
                <Panel>
                    <PanelHeader
                        title={`Not acknowledged (${outstanding.length} of ${status.length})`}
                    />
                    <PanelBody>
                        {outstanding.length === 0 ? (
                            <p className="text-sm">
                                Everyone addressed acknowledged version{' '}
                                {current.version}.
                            </p>
                        ) : (
                            <ul className="grid gap-1 text-sm">
                                {outstanding.map((s) => (
                                    <li key={`${s.type}:${s.id}`}>
                                        {s.name}
                                        {s.type === 'person' && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                (no login)
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {can.manage && options && (
                            <div className="mt-4">
                                <Toggle label="Record a signed paper form">
                                    {(done) => (
                                        <PaperForm
                                            policyId={policy.id}
                                            options={options}
                                            onDone={done}
                                        />
                                    )}
                                </Toggle>
                            </div>
                        )}
                    </PanelBody>
                </Panel>
            )}

            <Panel>
                <PanelHeader title="Versions" />
                <ul className="divide-y">
                    {versions.map((v) => (
                        <li key={v.id} className="grid gap-1 px-4 py-3 text-sm">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium">
                                    Version {v.version}
                                </span>
                                <Badge
                                    tone={
                                        v.status === 'published'
                                            ? 'success'
                                            : v.status === 'draft'
                                              ? 'warning'
                                              : 'neutral'
                                    }
                                >
                                    {v.status === 'published'
                                        ? 'In force'
                                        : v.status === 'draft'
                                          ? 'Draft'
                                          : 'Superseded'}
                                </Badge>
                                <span className="text-muted-foreground">
                                    from {v.effectiveFrom}
                                    {v.publishedAt &&
                                        ` · published ${when(v.publishedAt)} by ${v.publishedBy ?? '—'}`}
                                    {` · ${v.acknowledgements} acknowledgement(s)`}
                                </span>
                            </div>
                            {v.changeNote && <div>{v.changeNote}</div>}
                        </li>
                    ))}
                </ul>
            </Panel>

            {history && history.length > 0 && (
                <Panel>
                    <PanelHeader title="Acknowledgement history" />
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="text-left text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        Who
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Version
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        When
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        How
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {history.map((h) => (
                                    <tr key={h.id} className="border-t">
                                        <td className="px-4 py-2">
                                            {h.holder}
                                        </td>
                                        <td className="px-4 py-2">
                                            {h.version}
                                        </td>
                                        <td className="px-4 py-2">
                                            {when(h.at)}
                                        </td>
                                        <td className="px-4 py-2">
                                            {h.method}
                                            {h.note && (
                                                <div className="text-xs text-muted-foreground">
                                                    {h.note}
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>
            )}

            {can.manage && !policy.archived && (
                <div>
                    <ActionButton
                        url={routes.archive(policy.id).url}
                        label="Archive policy"
                        variant="outline"
                        confirm="Archive this policy? Nobody is asked to acknowledge it any more; its versions and acknowledgements are kept."
                    />
                </div>
            )}
        </>
    );
}

function DraftForm({
    policyId,
    draft,
    base,
}: {
    policyId: string;
    draft: Version | undefined;
    base: string;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        content: base,
        change_note: draft?.changeNote ?? '',
        effective_from: draft?.effectiveFrom ?? '',
    });

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.put(routes.draft(policyId).url, data, {
                    preserveScroll: true,
                });
            }}
        >
            <TextArea
                label="Policy text"
                value={data.content}
                onChange={(content) => setData((d) => ({ ...d, content }))}
                rows={10}
                error={errors.content}
            />
            <TextField
                label="What changed (optional)"
                value={data.change_note}
                onChange={(change_note) =>
                    setData((d) => ({ ...d, change_note }))
                }
            />
            <TextField
                label="Effective from"
                type="date"
                value={data.effective_from}
                onChange={(effective_from) =>
                    setData((d) => ({ ...d, effective_from }))
                }
                hint="Today if left empty."
            />
            <div>
                <Button type="submit" variant="outline">
                    Save draft
                </Button>
            </div>
        </form>
    );
}

function PaperForm({
    policyId,
    options,
    onDone,
}: {
    policyId: string;
    options: { members: Option[]; people: Option[] };
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        holder_type: 'person',
        holder_id: '',
        acknowledged_on: '',
        note: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(routes.paper(policyId).url, data, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            <SelectField
                label="Signed by"
                value={data.holder_type}
                onChange={(holder_type) => set({ holder_type, holder_id: '' })}
                options={[
                    { value: 'person', label: 'A person without a login' },
                    { value: 'user', label: 'A member' },
                ]}
            />
            <SelectField
                label="Who"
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
            <TextField
                label="Signed on"
                type="date"
                value={data.acknowledged_on}
                onChange={(acknowledged_on) => set({ acknowledged_on })}
                error={errors.acknowledged_on}
            />
            <TextField
                label="Where the signed form is kept"
                value={data.note}
                onChange={(note) => set({ note })}
                hint="File or folder reference."
                error={errors.note}
            />
            <p className="text-xs text-muted-foreground md:col-span-2">
                This records that a paper form was signed; it is not a digital
                signature.
            </p>
            <div className="md:col-span-2">
                <Button type="submit">Record</Button>
            </div>
        </form>
    );
}
