import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Panel } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import { update } from '@/routes/organization/access';

type Scope = { type: 'organization' | 'branch' | 'office'; id: string | null };

type Member = { id: string; name: string; email: string; scopes: Scope[] };

type Props = {
    members: Member[];
    branches: Option[];
    offices: (Option & { branchId: string | null })[];
};

/**
 * Where members reach (ADR-0040 O1, brief §23). What they may do comes
 * from their roles; where — the whole organization, branches, or offices
 * and stores — is set here. Without a setting their roles decide.
 */
export default function Access({ members, branches, offices }: Props) {
    const label = (s: Scope) =>
        s.type === 'organization'
            ? 'Whole organization'
            : ((s.type === 'branch' ? branches : offices).find(
                  (o) => o.value === s.id,
              )?.label ?? 'Removed');

    return (
        <>
            <Head title="Member access" />
            <PageHeader
                title="Member access"
                description="Which branches, offices and stores each member reaches in the Asset app. Their roles say what they may do; this says where. Members with nothing set here keep the reach of their roles."
            />
            <Panel>
                <ul className="divide-y">
                    {members.map((m) => (
                        <li key={m.id} className="grid gap-1 px-4 py-3 text-sm">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium">{m.name}</span>
                                <span className="text-muted-foreground">
                                    {m.email}
                                </span>
                                {m.scopes.length === 0 ? (
                                    <Badge>As their roles</Badge>
                                ) : (
                                    m.scopes.map((s) => (
                                        <Badge
                                            key={`${s.type}:${s.id}`}
                                            tone="info"
                                        >
                                            {label(s)}
                                        </Badge>
                                    ))
                                )}
                            </div>
                            <Toggle label="Change" variant="outline">
                                {(done) => (
                                    <ScopeForm
                                        member={m}
                                        branches={branches}
                                        offices={offices}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                        </li>
                    ))}
                </ul>
            </Panel>
        </>
    );
}

function ScopeForm({
    member,
    branches,
    offices,
    onDone,
}: {
    member: Member;
    branches: Option[];
    offices: Option[];
    onDone: () => void;
}) {
    const [all, setAll] = useState(
        member.scopes.some((s) => s.type === 'organization'),
    );
    const [picked, setPicked] = useState<string[]>(
        member.scopes
            .filter((s) => s.type !== 'organization')
            .map((s) => `${s.type}:${s.id}`),
    );
    const toggle = (key: string, on: boolean) =>
        setPicked((p) => (on ? [...p, key] : p.filter((x) => x !== key)));
    const box = (type: 'branch' | 'office', o: Option) => {
        const key = `${type}:${o.value}`;

        return (
            <label key={key} className="flex items-center gap-2">
                <input
                    type="checkbox"
                    disabled={all}
                    checked={picked.includes(key)}
                    onChange={(e) => toggle(key, e.target.checked)}
                />
                {o.label}
            </label>
        );
    };

    return (
        <form
            className="grid gap-3 text-sm"
            onSubmit={(e) => {
                e.preventDefault();
                const scopes = all
                    ? [{ type: 'organization', id: null }]
                    : picked.map((k) => {
                          const [type, id] = k.split(':');

                          return { type, id };
                      });
                router.put(
                    update(member.id).url,
                    { scopes },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <label className="flex items-center gap-2 font-medium">
                <input
                    type="checkbox"
                    checked={all}
                    onChange={(e) => setAll(e.target.checked)}
                />
                Whole organization
            </label>
            <div className="grid gap-4 md:grid-cols-2">
                <fieldset className="grid gap-1">
                    <legend className="mb-1 font-medium">Branches</legend>
                    {branches.map((b) => box('branch', b))}
                </fieldset>
                <fieldset className="grid gap-1">
                    <legend className="mb-1 font-medium">
                        Offices and stores only
                    </legend>
                    {offices.map((o) => box('office', o))}
                </fieldset>
            </div>
            <p className="text-xs text-muted-foreground">
                Clear everything to let their roles decide again.
            </p>
            <div>
                <Button type="submit">Save access</Button>
            </div>
        </form>
    );
}
