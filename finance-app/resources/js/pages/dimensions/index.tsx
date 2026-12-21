import { Form, Head } from '@inertiajs/react';
import {
    Building2,
    FolderKanban,
    HandCoins,
    ListChecks,
    MapPin,
    PiggyBank,
    Plus,
    Shapes,
    Target,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Field, Select } from '@/components/field';
import { useCan } from '@/lib/access';
import { settings, store, update } from '@/routes/dimensions';

type Value = {
    id: string;
    kind: string;
    code: string;
    name: string;
    active: boolean;
    parentId: string | null;
    parent: string | null;
    manager: string | null;
    startsOn: string | null;
    endsOn: string | null;
};

type Kind = {
    kind: string;
    label: string;
    optional: boolean;
    enabled: boolean;
    values: Value[];
};

type Props = { kinds: Kind[] };

const KIND_HELP: Record<
    string,
    { title: string; icon: LucideIcon; hint: string }
> = {
    cost_centre: {
        title: 'Cost centres',
        icon: Shapes,
        hint: 'For example: Administration, Pharmacy, Clinic.',
    },
    project: {
        title: 'Projects',
        icon: FolderKanban,
        hint: 'For example a building works, an event or a programme.',
    },
    activity: {
        title: 'Activities',
        icon: ListChecks,
        hint: 'What the money was spent doing, for example Training or Outreach.',
    },
    fund: {
        title: 'Funds',
        icon: PiggyBank,
        hint: 'For example Unrestricted, or a restricted fund.',
    },
    grant: {
        title: 'Grants',
        icon: HandCoins,
        hint: 'One per grant or award, to report its income and spending.',
    },
    department: {
        title: 'Departments',
        icon: Building2,
        hint: 'The part of the organization that spends, for example Finance or Programmes.',
    },
    location: {
        title: 'Locations',
        icon: MapPin,
        hint: 'Where the money was spent, for example an office, state or county.',
    },
    output: {
        title: 'Outputs',
        icon: Target,
        hint: 'What the spending delivers, for example Clinics equipped.',
    },
};

function ValueFields({
    kind,
    value,
    siblings,
    errors,
}: {
    kind: string;
    value?: Value;
    /** Values of the same kind it may sit under. */
    siblings: Value[];
    errors: Record<string, string>;
}) {
    const id = value?.id ?? `new-${kind}`;

    return (
        <>
            {!value && <input type="hidden" name="kind" value={kind} />}
            <Field id={`${id}-code`} label="Code" error={errors.code}>
                <Input
                    id={`${id}-code`}
                    name="code"
                    required
                    maxLength={16}
                    defaultValue={value?.code}
                />
            </Field>
            <Field
                id={`${id}-name`}
                label="Name"
                error={errors.name}
                className="sm:col-span-2"
            >
                <Input
                    id={`${id}-name`}
                    name="name"
                    required
                    maxLength={255}
                    defaultValue={value?.name}
                />
            </Field>
            <Field id={`${id}-parent`} label="Under" error={errors.parent_id}>
                <Select
                    id={`${id}-parent`}
                    name="parent_id"
                    defaultValue={value?.parentId ?? ''}
                >
                    <option value="">Nothing (top level)</option>
                    {siblings
                        .filter((other) => other.id !== value?.id)
                        .map((other) => (
                            <option key={other.id} value={other.id}>
                                {other.code} · {other.name}
                            </option>
                        ))}
                </Select>
            </Field>
            <Field id={`${id}-manager`} label="Manager" error={errors.manager}>
                <Input
                    id={`${id}-manager`}
                    name="manager"
                    maxLength={255}
                    defaultValue={value?.manager ?? ''}
                />
            </Field>
            <Field
                id={`${id}-starts`}
                label="Open from"
                error={errors.starts_on}
            >
                <Input
                    id={`${id}-starts`}
                    name="starts_on"
                    type="date"
                    defaultValue={value?.startsOn ?? ''}
                />
            </Field>
            <Field id={`${id}-ends`} label="Open until" error={errors.ends_on}>
                <Input
                    id={`${id}-ends`}
                    name="ends_on"
                    type="date"
                    defaultValue={value?.endsOn ?? ''}
                />
            </Field>
            {value && kind === 'project' && (
                <Field
                    id={`${id}-reason`}
                    label="Reason (when closing or reopening)"
                    error={errors.reason ?? errors.active}
                >
                    <Input id={`${id}-reason`} name="reason" maxLength={500} />
                </Field>
            )}
            {value && (
                <label className="flex items-center gap-2 self-end pb-2 text-sm">
                    <input type="hidden" name="active" value="0" />
                    <input
                        type="checkbox"
                        name="active"
                        value="1"
                        defaultChecked={value.active}
                    />
                    Open for new lines
                </label>
            )}
        </>
    );
}

function Values({
    kind,
    title,
    singular,
    icon,
    hint,
    values,
    manage,
}: {
    kind: string;
    title: string;
    singular: string;
    icon: LucideIcon;
    hint: string;
    values: Value[];
    manage: boolean;
}) {
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<string | null>(null);

    return (
        <Panel className="mb-3">
            <PanelHeader
                title={title}
                actions={
                    manage && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setAdding((current) => !current)}
                        >
                            <Plus className="size-4" aria-hidden />
                            New {singular.toLowerCase()}
                        </Button>
                    )
                }
            />
            {adding && (
                <PanelBody>
                    <Form
                        {...store.form()}
                        onSuccess={() => setAdding(false)}
                        className="grid gap-3 sm:grid-cols-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <ValueFields
                                    kind={kind}
                                    siblings={values}
                                    errors={errors}
                                />
                                <div className="self-end">
                                    <Button type="submit" disabled={processing}>
                                        Add {singular.toLowerCase()}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </PanelBody>
            )}
            {values.length === 0 ? (
                <EmptyState icon={icon} title={`No ${title.toLowerCase()} yet`}>
                    {hint}
                </EmptyState>
            ) : (
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Code</TableHead>
                            <TableHead>Name</TableHead>
                            <TableHead>Under</TableHead>
                            <TableHead>Open</TableHead>
                            <TableHead>Status</TableHead>
                            {manage && <TableHead />}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {values.map((value) =>
                            editing === value.id ? (
                                <TableRow key={value.id}>
                                    <TableCell colSpan={manage ? 6 : 5}>
                                        <Form
                                            {...update.form(value.id)}
                                            onSuccess={() => setEditing(null)}
                                            className="grid gap-3 py-2 sm:grid-cols-4"
                                        >
                                            {({ errors, processing }) => (
                                                <>
                                                    <ValueFields
                                                        kind={kind}
                                                        value={value}
                                                        siblings={values}
                                                        errors={errors}
                                                    />
                                                    <div className="flex gap-2 sm:col-span-4">
                                                        <Button
                                                            type="submit"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            Save
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            onClick={() =>
                                                                setEditing(null)
                                                            }
                                                        >
                                                            Cancel
                                                        </Button>
                                                    </div>
                                                </>
                                            )}
                                        </Form>
                                    </TableCell>
                                </TableRow>
                            ) : (
                                <TableRow key={value.id}>
                                    <TableCell className="font-medium">
                                        {value.code}
                                    </TableCell>
                                    <TableCell>
                                        {value.name}
                                        {value.manager && (
                                            <div className="text-xs text-muted-foreground">
                                                Manager: {value.manager}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {value.parent ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground tabular-nums">
                                        {value.startsOn || value.endsOn
                                            ? `${value.startsOn ?? '…'} – ${value.endsOn ?? '…'}`
                                            : 'Always'}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={
                                                value.active
                                                    ? 'success'
                                                    : 'neutral'
                                            }
                                        >
                                            {value.active ? 'Open' : 'Closed'}
                                        </StatusBadge>
                                    </TableCell>
                                    {manage && (
                                        <TableCell className="text-right">
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                onClick={() =>
                                                    setEditing(value.id)
                                                }
                                            >
                                                Edit
                                            </Button>
                                        </TableCell>
                                    )}
                                </TableRow>
                            ),
                        )}
                    </TableBody>
                </Table>
            )}
        </Panel>
    );
}

/**
 * Dimensions: chosen on journal, invoice and bill lines to report income and
 * spending by what it was for. Activities, funds and grants are switched on
 * only by organizations that need them.
 */
export default function Dimensions({ kinds }: Props) {
    const can = useCan();
    const manage = can('finance.accounts.manage');
    const optional = kinds.filter((kind) => kind.optional);

    return (
        <>
            <Head title="Dimensions" />
            <PageHeader
                title="Dimensions"
                description="Chosen on journal, invoice and bill lines. An account can require them; see Reports → P&L by dimension."
            />
            {manage && (
                <Panel className="mb-3">
                    <PanelHeader title="In use" />
                    <PanelBody>
                        <Form
                            {...settings.form()}
                            className="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm"
                        >
                            {({ processing }) => (
                                <>
                                    <span className="text-muted-foreground">
                                        Cost centres and projects, and:
                                    </span>
                                    {optional.map((kind) => (
                                        <label
                                            key={kind.kind}
                                            className="flex items-center gap-2"
                                        >
                                            <input
                                                type="checkbox"
                                                name="dimensions[]"
                                                value={kind.kind}
                                                defaultChecked={kind.enabled}
                                            />
                                            {KIND_HELP[kind.kind]?.title ??
                                                kind.label}
                                        </label>
                                    ))}
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        Save
                                    </Button>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            {kinds
                .filter((kind) => kind.enabled)
                .map((kind) => {
                    const help = KIND_HELP[kind.kind];

                    return (
                        <Values
                            key={kind.kind}
                            kind={kind.kind}
                            title={help?.title ?? kind.label}
                            singular={kind.label}
                            icon={help?.icon ?? Shapes}
                            hint={help?.hint ?? ''}
                            values={kind.values}
                            manage={manage}
                        />
                    );
                })}
        </>
    );
}
