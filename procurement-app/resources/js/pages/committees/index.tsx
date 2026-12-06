import { Head, router, useForm } from '@inertiajs/react';
import { Users, X } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import type { Option } from '@/lib/procurement';
import { Check, SelectField, TextField } from '@/components/fields';
import { store, update } from '@/routes/committees';
import {
    destroy as removeMember,
    store as saveMember,
} from '@/routes/committees/members';

type Member = {
    id: string;
    userId: string;
    name: string;
    role: string;
    roleLabel: string;
};

type Committee = {
    id: string;
    name: string;
    description: string | null;
    active: boolean;
    events: number;
    members: Member[];
};

type Props = {
    committees: Committee[];
    roles: Option[];
    members: Option[];
    canManage: boolean;
};

/**
 * Evaluation committees (ADR-0041 D6): named sets of people chosen on
 * sourcing events. Chairs, members and evaluators score offers;
 * secretaries and observers do not.
 */
export default function Committees({
    committees,
    roles,
    members,
    canManage,
}: Props) {
    const [editing, setEditing] = useState<Committee | 'new' | null>(null);

    return (
        <>
            <Head title="Committees" />
            <PageHeader
                title="Evaluation committees"
                description="Who evaluates offers. Choose a committee on a sourcing event; its members are fixed when the event is issued."
                actions={
                    canManage ? (
                        <Button onClick={() => setEditing('new')}>
                            Add a committee
                        </Button>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                {editing && canManage && (
                    <CommitteeForm
                        committee={editing === 'new' ? null : editing}
                        onDone={() => setEditing(null)}
                    />
                )}
                {committees.length === 0 ? (
                    <Panel>
                        <EmptyState icon={Users} title="No committees yet">
                            Add a tender committee or an evaluation panel, then
                            its members and their roles.
                        </EmptyState>
                    </Panel>
                ) : (
                    committees.map((c) => (
                        <Panel key={c.id}>
                            <PanelHeader
                                title={c.name}
                                description={[
                                    c.description,
                                    c.events > 0 &&
                                        `Used on ${c.events} event${c.events === 1 ? '' : 's'}.`,
                                ]
                                    .filter(Boolean)
                                    .join(' ')}
                                actions={
                                    <>
                                        {!c.active && (
                                            <StatusBadge tone="neutral">
                                                Not in use
                                            </StatusBadge>
                                        )}
                                        {canManage && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() => setEditing(c)}
                                            >
                                                Change
                                            </Button>
                                        )}
                                    </>
                                }
                            />
                            <PanelBody className="grid gap-4 text-sm">
                                {c.members.length === 0 ? (
                                    <p className="text-muted-foreground">
                                        No members yet.
                                    </p>
                                ) : (
                                    <ul className="grid gap-1">
                                        {c.members.map((m) => (
                                            <li
                                                key={m.id}
                                                className="flex items-center gap-2"
                                            >
                                                <span className="font-medium">
                                                    {m.name}
                                                </span>
                                                <span className="text-muted-foreground">
                                                    {m.roleLabel}
                                                </span>
                                                {canManage && (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        aria-label={`Remove ${m.name}`}
                                                        onClick={() =>
                                                            router.delete(
                                                                removeMember({
                                                                    committee:
                                                                        c.id,
                                                                    member: m.id,
                                                                }).url,
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <X className="size-4" />
                                                    </Button>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {canManage && (
                                    <AddMember
                                        committee={c}
                                        roles={roles}
                                        members={members}
                                    />
                                )}
                            </PanelBody>
                        </Panel>
                    ))
                )}
            </div>
        </>
    );
}

function AddMember({
    committee,
    roles,
    members,
}: {
    committee: Committee;
    roles: Option[];
    members: Option[];
}) {
    const form = useForm({ user_id: '', role: 'member' });
    const errors = form.errors as Record<string, string>;

    return (
        <form
            className="flex flex-wrap items-end gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(saveMember(committee.id).url, {
                    preserveScroll: true,
                    onSuccess: () => form.reset('user_id'),
                });
            }}
        >
            <div className="min-w-64">
                <SelectField
                    label="Person"
                    value={form.data.user_id}
                    onChange={(v) => form.setData('user_id', v)}
                    options={members}
                    empty="Choose someone"
                    error={errors.user_id}
                />
            </div>
            <div className="min-w-56">
                <SelectField
                    label="Role"
                    value={form.data.role}
                    onChange={(v) => form.setData('role', v)}
                    options={roles}
                    error={errors.role}
                />
            </div>
            <Button
                type="submit"
                variant="outline"
                disabled={form.processing || form.data.user_id === ''}
            >
                Add or change role
            </Button>
        </form>
    );
}

function CommitteeForm({
    committee,
    onDone,
}: {
    committee: Committee | null;
    onDone: () => void;
}) {
    const form = useForm({
        name: committee?.name ?? '',
        description: committee?.description ?? '',
        active: committee?.active ?? true,
    });
    const errors = form.errors as Record<string, string>;

    return (
        <Panel>
            <PanelHeader
                title={committee ? `Change ${committee.name}` : 'New committee'}
            />
            <PanelBody>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: onDone,
                        };
                        if (committee) {
                            form.put(update(committee.id).url, options);
                        } else {
                            form.post(store().url, options);
                        }
                    }}
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        <TextField
                            label="Name"
                            value={form.data.name}
                            onChange={(v) => form.setData('name', v)}
                            error={errors.name}
                        />
                        <TextField
                            label="Purpose (optional)"
                            value={form.data.description}
                            onChange={(v) => form.setData('description', v)}
                        />
                    </div>
                    <Check
                        label="In use"
                        checked={form.data.active}
                        onChange={(v) => form.setData('active', v)}
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            Save
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onDone}
                        >
                            Cancel
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}
