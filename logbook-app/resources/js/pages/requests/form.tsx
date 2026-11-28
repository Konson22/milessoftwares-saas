import { Head, Link, router, usePage } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Check,
    Errors,
    SelectField,
    TextArea,
    TextField,
} from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { Option } from '@/lib/logbook';
import { index, show, store, update } from '@/routes/requests';

type Line = {
    mode: 'asset' | 'category';
    resource_id: string;
    category_id: string;
    quantity: string;
    note: string;
};

type Existing = {
    id: string;
    reference: string;
    purpose: string;
    project: string | null;
    destination: string | null;
    locationId: string | null;
    departmentId: string | null;
    priority: string;
    requirements: string | null;
    operatorNeeded: boolean;
    startsAtInput: string;
    endsAtInput: string;
    revision: number;
    status: string;
    infoRequested: string | null;
    lines: {
        resourceId: string | null;
        categoryId: string | null;
        quantity: number;
        note: string | null;
    }[];
};

type Props = {
    request: Existing | null;
    preset: { resource_id: string } | null;
    direct: boolean;
    options: {
        assets: Option[];
        categories: Option[];
        locations: Option[];
        departments: Option[];
        priorities: Option[];
        members: Option[];
    };
};

const blankLine = (): Line => ({
    mode: 'asset',
    resource_id: '',
    category_id: '',
    quantity: '1',
    note: '',
});

/** A new or returned asset request, or a direct booking by an allocator. */
export default function RequestForm({
    request,
    preset,
    direct,
    options,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const [busy, setBusy] = useState(false);
    const [form, setForm] = useState({
        purpose: request?.purpose ?? '',
        project: request?.project ?? '',
        destination: request?.destination ?? '',
        location_id: request?.locationId ?? '',
        department_id: request?.departmentId ?? '',
        priority: request?.priority ?? 'normal',
        requirements: request?.requirements ?? '',
        operator_needed: request?.operatorNeeded ?? false,
        operator_id: '',
        starts_at: request?.startsAtInput ?? '',
        ends_at: request?.endsAtInput ?? '',
        answer: '',
    });
    const [lines, setLines] = useState<Line[]>(
        request
            ? request.lines.map((l) => ({
                  mode: l.resourceId ? 'asset' : 'category',
                  resource_id: l.resourceId ?? '',
                  category_id: l.categoryId ?? '',
                  quantity: String(l.quantity),
                  note: l.note ?? '',
              }))
            : [{ ...blankLine(), resource_id: preset?.resource_id ?? '' }],
    );
    const set = (key: keyof typeof form, value: string | boolean) =>
        setForm((f) => ({ ...f, [key]: value }));
    const setLine = (i: number, patch: Partial<Line>) =>
        setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));

    const send = (submit: boolean) => {
        const payload = {
            ...form,
            submit: submit ? 1 : 0,
            direct: direct ? 1 : 0,
            revision: request?.revision ?? '',
            lines: lines.map((l) =>
                l.mode === 'asset'
                    ? { resource_id: l.resource_id, note: l.note }
                    : {
                          category_id: l.category_id,
                          quantity: l.quantity,
                          note: l.note,
                      },
            ),
            resource_ids: direct
                ? lines.map((l) => l.resource_id).filter(Boolean)
                : undefined,
        };
        setBusy(true);
        const opts = { preserveScroll: true, onFinish: () => setBusy(false) };
        if (request) {
            router.put(update(request.id).url, payload, opts);
        } else {
            router.post(store().url, payload, opts);
        }
    };

    const title = direct
        ? 'Book assets directly'
        : request
          ? `Change ${request.reference}`
          : 'New asset request';

    return (
        <>
            <Head title={title} />
            <PageHeader
                title={title}
                description={
                    direct
                        ? 'Reserve assets for an activity now, with the same availability and rule checks as a request.'
                        : 'Say what you need, when and why. An approver decides; an allocator reserves the assets.'
                }
            />
            <Errors errors={errors} />
            {request?.status === 'needs_info' && request.infoRequested && (
                <div className="mb-4 rounded-md border border-[#e8c66a] bg-[#fcf1cf] p-3 text-sm text-[#5c3d00]">
                    <strong>The approver asks:</strong> {request.infoRequested}
                </div>
            )}
            <div className="grid gap-5 lg:grid-cols-3">
                <Panel className="lg:col-span-2">
                    <PanelHeader title="What and when" />
                    <PanelBody className="grid gap-4 sm:grid-cols-2">
                        <TextField
                            label="Purpose"
                            value={form.purpose}
                            onChange={(v) => set('purpose', v)}
                            error={errors.purpose}
                            className="sm:col-span-2"
                        />
                        <TextField
                            label="From"
                            type="datetime-local"
                            value={form.starts_at}
                            onChange={(v) => set('starts_at', v)}
                            error={errors.starts_at}
                        />
                        <TextField
                            label="Until"
                            type="datetime-local"
                            value={form.ends_at}
                            onChange={(v) => set('ends_at', v)}
                            error={errors.ends_at}
                        />
                        <TextField
                            label="Project or activity"
                            value={form.project}
                            onChange={(v) => set('project', v)}
                            error={errors.project}
                        />
                        <TextField
                            label="Destination"
                            value={form.destination}
                            onChange={(v) => set('destination', v)}
                            error={errors.destination}
                        />
                        <SelectField
                            label="Pick-up location"
                            value={form.location_id}
                            onChange={(v) => set('location_id', v)}
                            options={options.locations}
                            empty="Not set"
                            error={errors.location_id}
                        />
                        <SelectField
                            label="Department"
                            value={form.department_id}
                            onChange={(v) => set('department_id', v)}
                            options={options.departments}
                            empty="My department"
                            error={errors.department_id}
                        />
                        <SelectField
                            label="Priority"
                            value={form.priority}
                            onChange={(v) => set('priority', v)}
                            options={options.priorities}
                            error={errors.priority}
                        />
                        <div className="flex items-end pb-2">
                            <Check
                                label="Needs an operator or driver"
                                checked={form.operator_needed}
                                onChange={(v) => set('operator_needed', v)}
                            />
                        </div>
                        <TextArea
                            label="Special requirements"
                            value={form.requirements}
                            onChange={(v) => set('requirements', v)}
                            error={errors.requirements}
                            className="sm:col-span-2"
                        />
                        {direct && options.members.length > 0 && (
                            <SelectField
                                label="Operator or driver"
                                value={form.operator_id}
                                onChange={(v) => set('operator_id', v)}
                                options={options.members}
                                empty="None"
                                error={errors.operator_id}
                            />
                        )}
                        {request?.status === 'needs_info' && (
                            <TextArea
                                label="Your answer to the approver"
                                value={form.answer}
                                onChange={(v) => set('answer', v)}
                                className="sm:col-span-2"
                            />
                        )}
                    </PanelBody>
                </Panel>
                <Panel>
                    <PanelHeader title="Assets" />
                    <PanelBody className="grid gap-4">
                        {errors.lines && (
                            <p className="text-sm text-[#c01c1c]">
                                {errors.lines}
                            </p>
                        )}
                        {lines.map((l, i) => (
                            <div
                                key={i}
                                className="grid gap-2 rounded-md border p-3"
                            >
                                {!direct && (
                                    <div className="flex gap-3 text-sm">
                                        <Check
                                            label="A specific asset"
                                            checked={l.mode === 'asset'}
                                            onChange={() =>
                                                setLine(i, { mode: 'asset' })
                                            }
                                        />
                                        <Check
                                            label="Any of a kind"
                                            checked={l.mode === 'category'}
                                            onChange={() =>
                                                setLine(i, {
                                                    mode: 'category',
                                                })
                                            }
                                        />
                                    </div>
                                )}
                                {l.mode === 'asset' || direct ? (
                                    <SelectField
                                        label="Asset"
                                        value={l.resource_id}
                                        onChange={(v) =>
                                            setLine(i, { resource_id: v })
                                        }
                                        options={options.assets}
                                        empty="Choose an asset"
                                        error={errors[`lines.${i}`]}
                                    />
                                ) : (
                                    <div className="grid grid-cols-3 gap-2">
                                        <SelectField
                                            label="Kind"
                                            value={l.category_id}
                                            onChange={(v) =>
                                                setLine(i, { category_id: v })
                                            }
                                            options={options.categories}
                                            empty="Choose a kind"
                                            error={errors[`lines.${i}`]}
                                            className="col-span-2"
                                        />
                                        <TextField
                                            label="How many"
                                            type="number"
                                            value={l.quantity}
                                            onChange={(v) =>
                                                setLine(i, { quantity: v })
                                            }
                                        />
                                    </div>
                                )}
                                <TextField
                                    label="Note"
                                    value={l.note}
                                    onChange={(v) => setLine(i, { note: v })}
                                />
                                {lines.length > 1 && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setLines((ls) =>
                                                ls.filter((_, j) => j !== i),
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" />
                                        Remove
                                    </Button>
                                )}
                            </div>
                        ))}
                        <Button
                            variant="outline"
                            onClick={() =>
                                setLines((ls) => [...ls, blankLine()])
                            }
                        >
                            <Plus className="size-4" />
                            Add an asset
                        </Button>
                    </PanelBody>
                </Panel>
            </div>
            <div className="mt-5 flex flex-wrap justify-end gap-2">
                <Button variant="outline" asChild>
                    <Link href={request ? show(request.id).url : index().url}>
                        Back
                    </Link>
                </Button>
                {direct ? (
                    <Button disabled={busy} onClick={() => send(false)}>
                        Book now
                    </Button>
                ) : (
                    <>
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => send(false)}
                        >
                            Save draft
                        </Button>
                        <Button disabled={busy} onClick={() => send(true)}>
                            Send for approval
                        </Button>
                    </>
                )}
            </div>
        </>
    );
}
