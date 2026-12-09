import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, CalendarDays, Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ModalButton, useConfirm } from '@/components/dialogs';
import {
    AvailabilityBadge,
    BookingStatusBadge,
    DataTable,
    DefinitionList,
    ErrorList,
    Field,
    Notice,
    Select,
    TextArea,
    TextInput,
} from '@/components/ui';
import { WEEKDAYS, minutesLabel } from '@/lib/format';
import { postJson } from '@/lib/http';
import type {
    Availability,
    BookingRow,
    ResourceSummary,
    RuleKey,
} from '@/types';
import {
    CreateFeedButton,
    FeedHelp,
    FeedLink,
} from '@/components/calendar-feeds';
import type { CalendarFeed } from '@/components/calendar-feeds';
import { appUrl } from '@/lib/url';

type Resource = ResourceSummary & {
    description: string | null;
    capacityLabel: string;
    hoursLabel: string;
    contact: {
        name: string | null;
        phone: string | null;
        email: string | null;
    };
    autoApproveMaxMinutes: number | null;
    availability: Availability;
    hours: { weekday: number; opens: string; closes: string }[];
    details: { key: string; label: string; value: string | number }[];
    rules: Record<RuleKey, number>;
    ownRules: Partial<Record<RuleKey, number>>;
    managers: { id: string; name: string; email: string | null }[];
    autoApprovers: { id: string; name: string }[];
    photos: { id: number; caption: string | null; url: string }[];
};

type Block = {
    id: number;
    reason: string;
    reasonLabel: string;
    title: string;
    notes: string | null;
    units: number | null;
    startsAt: string;
    endsAt: string;
    active: boolean;
    current: boolean;
    by: string | null;
};

type Props = {
    resource: Resource;
    upcoming: BookingRow[];
    blocks: Block[];
    blockReasons: { value: string; label: string }[];
    ruleLabels: Record<RuleKey, string>;
    can: {
        update: boolean;
        block: boolean;
        book: boolean;
        subscribe: boolean;
    };
    feed: CalendarFeed | null;
};

function ruleValue(key: RuleKey, value: number): string {
    if (key === 'max_advance_days') {
        return `${value} days`;
    }

    return value === 0 ? 'None' : minutesLabel(value);
}

export default function ResourceShow({
    resource,
    upcoming,
    blocks,
    blockReasons,
    ruleLabels,
    can,
    feed,
}: Props) {
    const confirm = useConfirm();
    const { errors } = usePage().props;

    const lift = async (block: Block) => {
        if (
            await confirm({
                title: 'Lift this block?',
                message: `${block.title} (${block.startsAt} → ${block.endsAt}). It can be booked for that period again.`,
                confirmLabel: 'Lift block',
            })
        ) {
            router.post(
                appUrl(`/blocks/${block.id}/lift`),
                {},
                { preserveScroll: true },
            );
        }
    };
    const removePhoto = async (id: number) => {
        if (
            await confirm({
                title: 'Remove photo?',
                confirmLabel: 'Remove',
                destructive: true,
            })
        ) {
            router.delete(appUrl(`/resources/${resource.id}/photos/${id}`), {
                preserveScroll: true,
            });
        }
    };

    return (
        <>
            <Head title={resource.name} />
            <PageHeader
                title={resource.name}
                badges={
                    <>
                        <span className="text-sm text-muted-foreground">
                            {resource.type} · {resource.code}
                        </span>
                        <AvailabilityBadge
                            availability={resource.availability}
                        />
                    </>
                }
                actions={
                    <>
                        <Link
                            href={appUrl(`/calendar?resource=${resource.id}`)}
                            className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                        >
                            <CalendarDays className="size-4" /> Calendar
                        </Link>
                        {can.block && (
                            <ModalButton
                                label="Block period"
                                title={`Make ${resource.name} unavailable`}
                                variant="outline"
                                size="default"
                                maxWidth="2xl"
                            >
                                {(close) => (
                                    <BlockForm
                                        resource={resource}
                                        reasons={blockReasons}
                                        close={close}
                                    />
                                )}
                            </ModalButton>
                        )}
                        {can.update && (
                            <Link
                                href={appUrl(`/resources/${resource.id}/edit`)}
                                className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                            >
                                <Pencil className="size-4" /> Edit
                            </Link>
                        )}
                        {can.book && (
                            <Link
                                href={appUrl(
                                    `/bookings/create?resource=${resource.id}`,
                                )}
                                className="inline-flex h-8 items-center bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                            >
                                Book
                            </Link>
                        )}
                    </>
                }
            />
            {errors.booking && (
                <div className="mb-3">
                    <ErrorList messages={[errors.booking]} />
                </div>
            )}

            <div className="grid gap-3 xl:grid-cols-3">
                <div className="grid content-start gap-3 xl:col-span-2">
                    <Panel>
                        <PanelHeader title="About" />
                        <PanelBody className="grid gap-3">
                            {resource.description && (
                                <p className="text-sm whitespace-pre-line">
                                    {resource.description}
                                </p>
                            )}
                            <DefinitionList
                                items={[
                                    ['Status', resource.statusLabel],
                                    ['Type', resource.type],
                                    [
                                        'Booked as',
                                        resource.pooled
                                            ? `${resource.quantity} identical units`
                                            : resource.capacityLabel,
                                    ],
                                    [
                                        'Seats',
                                        resource.seats !== null
                                            ? `${resource.seats} people`
                                            : null,
                                    ],
                                    ['Location', resource.location],
                                    ['Opening hours', resource.hoursLabel],
                                    ...resource.details.map(
                                        (d) =>
                                            [d.label, String(d.value)] as [
                                                string,
                                                string,
                                            ],
                                    ),
                                    [
                                        'Approval',
                                        resource.approvalLabel +
                                            (resource.autoApproveMaxMinutes
                                                ? ` (automatic up to ${minutesLabel(resource.autoApproveMaxMinutes)})`
                                                : ''),
                                    ],
                                    [
                                        'Auto-approved people',
                                        resource.approvalPolicy === 'authorized'
                                            ? resource.autoApprovers
                                                  .map((a) => a.name)
                                                  .join(', ') || 'None'
                                            : null,
                                    ],
                                    [
                                        'Managers',
                                        resource.managers
                                            .map((m) => m.name)
                                            .join(', ') || 'None assigned',
                                    ],
                                    [
                                        'Contact',
                                        [
                                            resource.contact.name,
                                            resource.contact.phone,
                                            resource.contact.email,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ') || null,
                                    ],
                                ]}
                            />
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title="Upcoming bookings"
                            description="Next 14 days"
                        />
                        {upcoming.length === 0 ? (
                            <p className="px-3 py-6 text-center text-sm text-muted-foreground">
                                Nothing booked.
                            </p>
                        ) : (
                            <DataTable>
                                <thead>
                                    <tr>
                                        <th>When</th>
                                        <th>Booking</th>
                                        <th>Organizer</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {upcoming.map((b) => (
                                        <tr key={b.id}>
                                            <td className="whitespace-nowrap tabular-nums">
                                                {b.dateLabel} {b.start}–
                                                {b.multiDay
                                                    ? `${b.endDateLabel} ${b.end}`
                                                    : b.end}
                                            </td>
                                            <td>
                                                {b.visibility === 'full' ? (
                                                    <Link
                                                        href={appUrl(
                                                            `/bookings/${b.id}`,
                                                        )}
                                                        className="hover:underline"
                                                    >
                                                        {b.title}
                                                    </Link>
                                                ) : (
                                                    b.title
                                                )}
                                                {b.resources.length > 1 && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {b.resourceLabel}
                                                    </p>
                                                )}
                                                {resource.pooled && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {b.resources.find(
                                                            (x) =>
                                                                x.id ===
                                                                resource.id,
                                                        )?.quantity ?? 1}{' '}
                                                        of {resource.quantity}
                                                    </p>
                                                )}
                                            </td>
                                            <td>{b.organizer?.name ?? '—'}</td>
                                            <td>
                                                <BookingStatusBadge
                                                    status={b.status}
                                                />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </DataTable>
                        )}
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title="Unavailability"
                            description="Maintenance, closures and reserved periods"
                        />
                        {blocks.length === 0 ? (
                            <p className="px-3 py-6 text-center text-sm text-muted-foreground">
                                No blocks recorded.
                            </p>
                        ) : (
                            <DataTable>
                                <thead>
                                    <tr>
                                        <th>Reason</th>
                                        <th>Title</th>
                                        <th>From</th>
                                        <th>To</th>
                                        <th>By</th>
                                        <th />
                                    </tr>
                                </thead>
                                <tbody>
                                    {blocks.map((b) => (
                                        <tr
                                            key={b.id}
                                            className={
                                                b.active
                                                    ? ''
                                                    : 'text-muted-foreground line-through'
                                            }
                                        >
                                            <td>{b.reasonLabel}</td>
                                            <td>
                                                {b.title}
                                                {b.units !== null && (
                                                    <span className="text-xs text-muted-foreground">
                                                        {' '}
                                                        ({b.units} of{' '}
                                                        {resource.quantity})
                                                    </span>
                                                )}
                                                {b.notes && (
                                                    <p className="text-xs text-muted-foreground no-underline">
                                                        {b.notes}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap">
                                                {b.startsAt}
                                            </td>
                                            <td className="whitespace-nowrap">
                                                {b.endsAt}
                                            </td>
                                            <td>{b.by}</td>
                                            <td className="text-right">
                                                {can.block && b.current && (
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() => lift(b)}
                                                    >
                                                        Lift
                                                    </Button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </DataTable>
                        )}
                    </Panel>
                </div>

                <div className="grid content-start gap-3">
                    {can.subscribe && (
                        <Panel>
                            <PanelHeader
                                title="In your calendar"
                                description="Its confirmed bookings and unavailability"
                            />
                            <PanelBody className="grid gap-3">
                                {feed ? (
                                    <FeedLink feed={feed} />
                                ) : (
                                    <div>
                                        <CreateFeedButton
                                            resourceId={resource.id}
                                        />
                                    </div>
                                )}
                                <FeedHelp />
                            </PanelBody>
                        </Panel>
                    )}
                    <Panel>
                        <PanelHeader title="Opening hours" />
                        {resource.hoursMode === 'always' ? (
                            <p className="px-3 py-4 text-sm text-muted-foreground">
                                Available around the clock.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {WEEKDAYS.map((w) => {
                                    const h = resource.hours.find(
                                        (x) => x.weekday === w.value,
                                    );
                                    return (
                                        <li
                                            key={w.value}
                                            className="flex justify-between px-3 py-1.5"
                                        >
                                            <span>{w.long}</span>
                                            <span
                                                className={
                                                    h
                                                        ? 'tabular-nums'
                                                        : 'text-muted-foreground'
                                                }
                                            >
                                                {h
                                                    ? `${h.opens} – ${h.closes}`
                                                    : 'Closed'}
                                            </span>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </Panel>
                    <Panel>
                        <PanelHeader
                            title="Booking rules"
                            description="Set on the resource, else its type, else the workspace"
                        />
                        <ul className="divide-y text-sm">
                            {(Object.keys(ruleLabels) as RuleKey[]).map(
                                (key) => (
                                    <li
                                        key={key}
                                        className="flex justify-between gap-3 px-3 py-1.5"
                                    >
                                        <span>{ruleLabels[key]}</span>
                                        <span className="tabular-nums whitespace-nowrap">
                                            {ruleValue(
                                                key,
                                                resource.rules[key],
                                            )}
                                            {resource.ownRules[key] !==
                                                undefined && (
                                                <span className="text-xs text-muted-foreground">
                                                    {' '}
                                                    (own)
                                                </span>
                                            )}
                                        </span>
                                    </li>
                                ),
                            )}
                        </ul>
                    </Panel>
                    <Panel>
                        <PanelHeader
                            title="Photos"
                            actions={
                                can.update && (
                                    <PhotoUpload resourceId={resource.id} />
                                )
                            }
                        />
                        {resource.photos.length === 0 ? (
                            <p className="px-3 py-4 text-sm text-muted-foreground">
                                No photos.
                            </p>
                        ) : (
                            <div className="grid grid-cols-2 gap-2 p-3">
                                {resource.photos.map((p) => (
                                    <figure key={p.id} className="relative">
                                        <img
                                            src={p.url}
                                            alt={p.caption ?? resource.name}
                                            className="h-28 w-full border object-cover"
                                        />
                                        {p.caption && (
                                            <figcaption className="text-xs text-muted-foreground">
                                                {p.caption}
                                            </figcaption>
                                        )}
                                        {can.update && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    removePhoto(p.id)
                                                }
                                                className="absolute top-1 right-1 grid size-6 place-items-center bg-white text-red-700 hover:bg-red-50"
                                                aria-label="Remove photo"
                                            >
                                                <Trash2 className="size-3.5" />
                                            </button>
                                        )}
                                    </figure>
                                ))}
                            </div>
                        )}
                    </Panel>
                </div>
            </div>
        </>
    );
}

function PhotoUpload({ resourceId }: { resourceId: number }) {
    return (
        <ModalButton label="Add photo" variant="outline" maxWidth="md">
            {(close) => <PhotoForm resourceId={resourceId} close={close} />}
        </ModalButton>
    );
}

function PhotoForm({
    resourceId,
    close,
}: {
    resourceId: number;
    close: () => void;
}) {
    const form = useForm<{ photo: File | null; caption: string }>({
        photo: null,
        caption: '',
    });
    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(appUrl(`/resources/${resourceId}/photos`), {
                    forceFormData: true,
                    preserveScroll: true,
                    onSuccess: close,
                });
            }}
        >
            <Field
                label="Photo (JPG, PNG or WebP, up to 4 MB)"
                required
                error={form.errors.photo}
            >
                <input
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    required
                    onChange={(e) =>
                        form.setData('photo', e.target.files?.[0] ?? null)
                    }
                    className="text-sm"
                />
            </Field>
            <Field label="Caption" error={form.errors.caption}>
                <TextInput
                    value={form.data.caption}
                    maxLength={120}
                    onChange={(e) => form.setData('caption', e.target.value)}
                />
            </Field>
            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={close}>
                    Cancel
                </Button>
                <Button type="submit" disabled={form.processing}>
                    Upload
                </Button>
            </div>
        </form>
    );
}

function BlockForm({
    resource,
    reasons,
    close,
}: {
    resource: Resource;
    reasons: { value: string; label: string }[];
    close: () => void;
}) {
    const today = new Date().toISOString().slice(0, 10);
    const form = useForm({
        reason: 'maintenance',
        title: '',
        notes: '',
        start_date: today,
        start_time: '08:00',
        end_date: today,
        end_time: '17:00',
        quantity: '' as number | '',
        resolve: [] as number[],
    });
    const [affected, setAffected] = useState<{
        list: BookingRow[];
        pending: number;
    } | null>(null);
    const [checking, setChecking] = useState(false);
    const [checkError, setCheckError] = useState<string | null>(null);

    const check = async () => {
        setChecking(true);
        setCheckError(null);
        const result = await postJson<{
            affected: BookingRow[];
            pending: number;
            errors?: Record<string, string[]>;
            message?: string;
        }>(appUrl(`/resources/${resource.id}/blocks/check`), form.data);
        setChecking(false);
        if (!result.ok) {
            setCheckError(
                result.data.errors
                    ? Object.values(result.data.errors)[0][0]
                    : (result.data.message ?? 'Check failed.'),
            );
            return;
        }
        setAffected({
            list: result.data.affected,
            pending: result.data.pending,
        });
        form.setData('resolve', []);
    };

    const unresolved = affected
        ? affected.list.filter((b) => !form.data.resolve.includes(b.id)).length
        : 0;

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(appUrl(`/resources/${resource.id}/blocks`), {
                    preserveScroll: true,
                    onSuccess: close,
                });
            }}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <Field label="Reason" required error={form.errors.reason}>
                    <Select
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                    >
                        {reasons.map((r) => (
                            <option key={r.value} value={r.value}>
                                {r.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label="Title" required error={form.errors.title}>
                    <TextInput
                        value={form.data.title}
                        maxLength={150}
                        onChange={(e) => form.setData('title', e.target.value)}
                        required
                        placeholder="e.g. Projector replacement"
                    />
                </Field>
                <Field
                    label="From date"
                    required
                    error={form.errors.start_date}
                >
                    <TextInput
                        type="date"
                        value={form.data.start_date}
                        onChange={(e) => {
                            form.setData('start_date', e.target.value);
                            setAffected(null);
                        }}
                        required
                    />
                </Field>
                <Field
                    label="From time"
                    required
                    error={form.errors.start_time}
                >
                    <TextInput
                        type="time"
                        step={900}
                        value={form.data.start_time}
                        onChange={(e) => {
                            form.setData('start_time', e.target.value);
                            setAffected(null);
                        }}
                        required
                    />
                </Field>
                <Field label="To date" required error={form.errors.end_date}>
                    <TextInput
                        type="date"
                        value={form.data.end_date}
                        onChange={(e) => {
                            form.setData('end_date', e.target.value);
                            setAffected(null);
                        }}
                        required
                    />
                </Field>
                <Field label="To time" required error={form.errors.end_time}>
                    <TextInput
                        type="time"
                        step={900}
                        value={form.data.end_time}
                        onChange={(e) => {
                            form.setData('end_time', e.target.value);
                            setAffected(null);
                        }}
                        required
                    />
                </Field>
                {resource.pooled && (
                    <Field
                        label={`Units taken out (of ${resource.quantity})`}
                        error={form.errors.quantity}
                        hint="Leave empty to block all of them."
                        className="sm:col-span-2"
                    >
                        <TextInput
                            type="number"
                            min={1}
                            max={resource.quantity}
                            value={form.data.quantity}
                            onChange={(e) => {
                                form.setData(
                                    'quantity',
                                    e.target.value
                                        ? Number(e.target.value)
                                        : '',
                                );
                                setAffected(null);
                            }}
                        />
                    </Field>
                )}
                <Field
                    label="Notes"
                    className="sm:col-span-2"
                    error={form.errors.notes}
                >
                    <TextArea
                        value={form.data.notes}
                        onChange={(e) => form.setData('notes', e.target.value)}
                    />
                </Field>
            </div>

            {checkError && <ErrorList messages={[checkError]} />}
            {(form.errors as Record<string, string>).booking && (
                <ErrorList
                    messages={[(form.errors as Record<string, string>).booking]}
                />
            )}

            {affected &&
                (affected.list.length === 0 ? (
                    <Notice tone="success">
                        No approved booking falls in this period.
                        {affected.pending > 0 &&
                            ` ${affected.pending} pending request(s) will be told it is unavailable.`}
                    </Notice>
                ) : (
                    <div className="grid gap-2 border border-amber-300 bg-amber-50 p-3 text-sm">
                        <p className="flex items-center gap-2 font-medium text-amber-900">
                            <AlertTriangle className="size-4" />{' '}
                            {affected.list.length} approved booking(s) fall in
                            this period
                        </p>
                        <p className="text-amber-900">
                            They are never cancelled silently. Tick the ones to
                            cancel (organizers are notified), or change the
                            period.
                        </p>
                        <ul className="grid gap-1">
                            {affected.list.map((b) => (
                                <li key={b.id}>
                                    <label className="flex items-start gap-2">
                                        <input
                                            type="checkbox"
                                            className="mt-0.5 size-4 accent-[#c62828]"
                                            checked={form.data.resolve.includes(
                                                b.id,
                                            )}
                                            onChange={(e) =>
                                                form.setData(
                                                    'resolve',
                                                    e.target.checked
                                                        ? [
                                                              ...form.data
                                                                  .resolve,
                                                              b.id,
                                                          ]
                                                        : form.data.resolve.filter(
                                                              (x) => x !== b.id,
                                                          ),
                                                )
                                            }
                                        />
                                        <span>
                                            {b.reference} · {b.title} ·{' '}
                                            {b.dateLabel} {b.start}–
                                            {b.multiDay
                                                ? `${b.endDateLabel} ${b.end}`
                                                : b.end}{' '}
                                            · {b.organizer?.name}
                                        </span>
                                    </label>
                                </li>
                            ))}
                        </ul>
                    </div>
                ))}

            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={close}>
                    Cancel
                </Button>
                {!affected ? (
                    <Button
                        type="button"
                        onClick={check}
                        disabled={checking || !form.data.title}
                    >
                        {checking ? 'Checking…' : 'Check affected bookings'}
                    </Button>
                ) : (
                    <Button
                        type="submit"
                        variant={
                            form.data.resolve.length ? 'destructive' : 'default'
                        }
                        disabled={form.processing || unresolved > 0}
                    >
                        {form.data.resolve.length
                            ? `Cancel ${form.data.resolve.length} and block`
                            : 'Block period'}
                    </Button>
                )}
            </div>
        </form>
    );
}
