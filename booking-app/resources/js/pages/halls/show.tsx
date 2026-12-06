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
import type { Availability, BookingRow, HallSummary } from '@/types';
import { appUrl } from '@/lib/url';

type Hall = HallSummary & {
    description: string | null;
    contact: {
        name: string | null;
        phone: string | null;
        email: string | null;
    };
    autoApproveMaxMinutes: number | null;
    availability: Availability;
    hours: { weekday: number; opens: string; closes: string }[];
    equipment: {
        id: number;
        name: string;
        quantity: number;
        countable: boolean;
    }[];
    managers: { id: number; name: string; email: string }[];
    autoApprovers: { id: number; name: string }[];
    photos: { id: number; caption: string | null; url: string }[];
};

type Block = {
    id: number;
    reason: string;
    reasonLabel: string;
    title: string;
    notes: string | null;
    startsAt: string;
    endsAt: string;
    active: boolean;
    current: boolean;
    by: string | null;
};

type Props = {
    hall: Hall;
    upcoming: BookingRow[];
    blocks: Block[];
    blockReasons: { value: string; label: string }[];
    can: { update: boolean; block: boolean; book: boolean };
};

export default function HallShow({
    hall,
    upcoming,
    blocks,
    blockReasons,
    can,
}: Props) {
    const confirm = useConfirm();
    const { errors } = usePage().props;

    const lift = async (block: Block) => {
        if (
            await confirm({
                title: 'Lift this block?',
                message: `${block.title} (${block.startsAt} → ${block.endsAt}). The hall can be booked for that period again.`,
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
            router.delete(appUrl(`/halls/${hall.id}/photos/${id}`), {
                preserveScroll: true,
            });
        }
    };

    return (
        <>
            <Head title={hall.name} />
            <PageHeader
                title={hall.name}
                badges={
                    <>
                        <span className="text-sm text-muted-foreground">
                            {hall.code}
                        </span>
                        <AvailabilityBadge availability={hall.availability} />
                    </>
                }
                actions={
                    <>
                        <Link
                            href={appUrl(`/calendar?hall=${hall.id}`)}
                            className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                        >
                            <CalendarDays className="size-4" /> Calendar
                        </Link>
                        {can.block && (
                            <ModalButton
                                label="Block period"
                                title={`Make ${hall.name} unavailable`}
                                variant="outline"
                                size="default"
                                maxWidth="2xl"
                            >
                                {(close) => (
                                    <BlockForm
                                        hallId={hall.id}
                                        reasons={blockReasons}
                                        close={close}
                                    />
                                )}
                            </ModalButton>
                        )}
                        {can.update && (
                            <Link
                                href={appUrl(`/halls/${hall.id}/edit`)}
                                className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                            >
                                <Pencil className="size-4" /> Edit
                            </Link>
                        )}
                        {can.book && (
                            <Link
                                href={appUrl(
                                    `/bookings/create?hall=${hall.id}`,
                                )}
                                className="inline-flex h-8 items-center bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                            >
                                Book this hall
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
                        <PanelHeader title="About this hall" />
                        <PanelBody className="grid gap-3">
                            {hall.description && (
                                <p className="text-sm whitespace-pre-line">
                                    {hall.description}
                                </p>
                            )}
                            <DefinitionList
                                items={[
                                    ['Status', hall.statusLabel],
                                    ['Capacity', `${hall.capacity} seats`],
                                    ['Location', hall.location],
                                    [
                                        'Approval',
                                        hall.approvalLabel +
                                            (hall.autoApproveMaxMinutes
                                                ? ` (automatic up to ${minutesLabel(hall.autoApproveMaxMinutes)})`
                                                : ''),
                                    ],
                                    [
                                        'Auto-approved people',
                                        hall.approvalPolicy === 'authorized'
                                            ? hall.autoApprovers
                                                  .map((a) => a.name)
                                                  .join(', ') || 'None'
                                            : null,
                                    ],
                                    [
                                        'Hall managers',
                                        hall.managers
                                            .map((m) => m.name)
                                            .join(', ') || 'None assigned',
                                    ],
                                    [
                                        'Contact',
                                        [
                                            hall.contact.name,
                                            hall.contact.phone,
                                            hall.contact.email,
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
                                        <th>Date</th>
                                        <th>Time</th>
                                        <th>Meeting</th>
                                        <th>Organizer</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {upcoming.map((b) => (
                                        <tr key={b.id}>
                                            <td className="whitespace-nowrap">
                                                {b.dateLabel}
                                            </td>
                                            <td className="whitespace-nowrap tabular-nums">
                                                {b.start}–{b.end}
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
                    <Panel>
                        <PanelHeader title="Opening hours" />
                        <ul className="divide-y text-sm">
                            {WEEKDAYS.map((w) => {
                                const h = hall.hours.find(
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
                    </Panel>
                    <Panel>
                        <PanelHeader title="Equipment" />
                        {hall.equipment.length === 0 ? (
                            <p className="px-3 py-4 text-sm text-muted-foreground">
                                None listed.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {hall.equipment.map((e) => (
                                    <li
                                        key={e.id}
                                        className="flex justify-between px-3 py-1.5"
                                    >
                                        <span>{e.name}</span>
                                        {e.countable && (
                                            <span className="tabular-nums text-muted-foreground">
                                                × {e.quantity}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                    <Panel>
                        <PanelHeader
                            title="Photos"
                            actions={
                                can.update && <PhotoUpload hallId={hall.id} />
                            }
                        />
                        {hall.photos.length === 0 ? (
                            <p className="px-3 py-4 text-sm text-muted-foreground">
                                No photos.
                            </p>
                        ) : (
                            <div className="grid grid-cols-2 gap-2 p-3">
                                {hall.photos.map((p) => (
                                    <figure key={p.id} className="relative">
                                        <img
                                            src={p.url}
                                            alt={p.caption ?? hall.name}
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

function PhotoUpload({ hallId }: { hallId: number }) {
    return (
        <ModalButton label="Add photo" variant="outline" maxWidth="md">
            {(close) => <PhotoForm hallId={hallId} close={close} />}
        </ModalButton>
    );
}

function PhotoForm({ hallId, close }: { hallId: number; close: () => void }) {
    const form = useForm<{ photo: File | null; caption: string }>({
        photo: null,
        caption: '',
    });
    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(appUrl(`/halls/${hallId}/photos`), {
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
    hallId,
    reasons,
    close,
}: {
    hallId: number;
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
        }>(appUrl(`/halls/${hallId}/blocks/check`), form.data);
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
                form.post(appUrl(`/halls/${hallId}/blocks`), {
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
                            ` ${affected.pending} pending request(s) will be told the hall is closed.`}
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
                                            {b.dateLabel} {b.start}–{b.end} ·{' '}
                                            {b.organizer?.name}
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
