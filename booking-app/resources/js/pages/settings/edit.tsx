import { Head, router, useForm } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Checkbox,
    Field,
    Notice,
    Select,
    TextArea,
    TextInput,
} from '@/components/ui';
import { WEEKDAYS } from '@/lib/format';
import { appUrl } from '@/lib/url';

type S = Record<string, unknown> & {
    organization_name: string;
    contact_email: string | null;
    contact_phone: string | null;
    address: string | null;
    timezone: string;
    date_format: string;
    time_format: string;
    working_days: number[];
    default_opens_at: string;
    default_closes_at: string;
    default_approval_policy: string;
    reminder_minutes: number[];
    notification_events: Record<string, boolean>;
};

type Props = {
    settings: S;
    timezones: string[];
    events: { key: string; label: string }[];
    policies: { value: string; label: string }[];
    mail: { mailer: string; from: string };
    logo: string | null;
};

const SECTIONS = [
    ['organization', 'Organization'],
    ['booking', 'Booking rules'],
    ['notifications', 'Notifications'],
] as const;

export default function SettingsPage(props: Props) {
    const [section, setSection] =
        useState<(typeof SECTIONS)[number][0]>('organization');

    return (
        <>
            <Head title="Settings" />
            <PageHeader title="Settings" />
            <div className="grid gap-3 lg:grid-cols-[12rem_1fr]">
                <nav
                    className="flex gap-1 lg:flex-col"
                    aria-label="Settings sections"
                >
                    {SECTIONS.map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setSection(key)}
                            aria-current={section === key ? 'page' : undefined}
                            className={`border-l-2 px-3 py-2 text-left text-sm ${section === key ? 'border-primary bg-white font-medium text-primary' : 'border-transparent text-muted-foreground hover:bg-white'}`}
                        >
                            {label}
                        </button>
                    ))}
                </nav>
                <div className="max-w-3xl">
                    {section === 'organization' && <Organization {...props} />}
                    {section === 'booking' && <BookingRules {...props} />}
                    {section === 'notifications' && (
                        <Notifications {...props} />
                    )}
                </div>
            </div>
        </>
    );
}

function Section({
    title,
    description,
    onSubmit,
    processing,
    children,
}: {
    title: string;
    description?: string;
    onSubmit: () => void;
    processing: boolean;
    children: ReactNode;
}) {
    return (
        <Panel>
            <PanelHeader title={title} description={description} />
            <PanelBody>
                <form
                    className="grid gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        onSubmit();
                    }}
                >
                    {children}
                    <div>
                        <Button type="submit" disabled={processing}>
                            Save
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}

function pick<T extends string>(s: S, keys: T[]): Record<T, never> {
    return Object.fromEntries(keys.map((k) => [k, s[k] ?? ''])) as Record<
        T,
        never
    >;
}

function Organization({ settings, timezones, logo }: Props) {
    const form = useForm(
        pick(settings, [
            'organization_name',
            'contact_email',
            'contact_phone',
            'address',
            'timezone',
            'date_format',
            'time_format',
            'working_days',
            'default_opens_at',
            'default_closes_at',
        ]),
    );
    const d = form.data as unknown as S;
    const e = form.errors as Record<string, string>;
    const set = (k: string, v: unknown) => form.setData(k as never, v as never);
    const logoForm = useForm<{ logo: File | null }>({ logo: null });

    return (
        <div className="grid gap-3">
            <Section
                title="Organization"
                onSubmit={() =>
                    form.put(appUrl('/settings/organization'), {
                        preserveScroll: true,
                    })
                }
                processing={form.processing}
            >
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field
                        label="Organization name"
                        required
                        error={e.organization_name}
                        className="sm:col-span-2"
                    >
                        <TextInput
                            value={d.organization_name}
                            onChange={(x) =>
                                set('organization_name', x.target.value)
                            }
                            required
                        />
                    </Field>
                    <Field label="Contact e-mail" error={e.contact_email}>
                        <TextInput
                            type="email"
                            value={d.contact_email ?? ''}
                            onChange={(x) =>
                                set('contact_email', x.target.value)
                            }
                        />
                    </Field>
                    <Field label="Contact phone" error={e.contact_phone}>
                        <TextInput
                            value={d.contact_phone ?? ''}
                            onChange={(x) =>
                                set('contact_phone', x.target.value)
                            }
                        />
                    </Field>
                    <Field
                        label="Address"
                        error={e.address}
                        className="sm:col-span-2"
                    >
                        <TextArea
                            rows={2}
                            value={d.address ?? ''}
                            onChange={(x) => set('address', x.target.value)}
                        />
                    </Field>
                    <Field
                        label="Time zone"
                        required
                        error={e.timezone}
                        hint="All times are entered and shown in this zone; stored in UTC."
                    >
                        <Select
                            value={d.timezone}
                            onChange={(x) => set('timezone', x.target.value)}
                        >
                            {timezones.map((t) => (
                                <option key={t} value={t}>
                                    {t}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label="Date format" error={e.date_format}>
                        <Select
                            value={d.date_format}
                            onChange={(x) => set('date_format', x.target.value)}
                        >
                            {['d M Y', 'd/m/Y', 'm/d/Y', 'Y-m-d', 'j F Y'].map(
                                (f) => (
                                    <option key={f} value={f}>
                                        {f}
                                    </option>
                                ),
                            )}
                        </Select>
                    </Field>
                    <Field label="Time format" error={e.time_format}>
                        <Select
                            value={d.time_format}
                            onChange={(x) => set('time_format', x.target.value)}
                        >
                            <option value="H:i">24-hour (14:30)</option>
                            <option value="g:i A">12-hour (2:30 PM)</option>
                        </Select>
                    </Field>
                    <div />
                    <Field
                        label="Default opening time"
                        error={e.default_opens_at}
                    >
                        <TextInput
                            type="time"
                            value={d.default_opens_at}
                            onChange={(x) =>
                                set('default_opens_at', x.target.value)
                            }
                        />
                    </Field>
                    <Field
                        label="Default closing time"
                        error={e.default_closes_at}
                    >
                        <TextInput
                            type="time"
                            value={d.default_closes_at}
                            onChange={(x) =>
                                set('default_closes_at', x.target.value)
                            }
                        />
                    </Field>
                </div>
                <fieldset>
                    <legend className="mb-1 text-xs font-medium">
                        Working days (defaults for new resources)
                    </legend>
                    <div className="flex flex-wrap gap-3">
                        {WEEKDAYS.map((w) => (
                            <Checkbox
                                key={w.value}
                                label={w.short}
                                checked={d.working_days.includes(w.value)}
                                onChange={(x) =>
                                    set(
                                        'working_days',
                                        x.target.checked
                                            ? [...d.working_days, w.value]
                                            : d.working_days.filter(
                                                  (v) => v !== w.value,
                                              ),
                                    )
                                }
                            />
                        ))}
                    </div>
                    {e.working_days && (
                        <p className="text-xs text-red-700">{e.working_days}</p>
                    )}
                </fieldset>
            </Section>

            <Panel>
                <PanelHeader
                    title="Logo"
                    description="Shown in the sidebar, sign-in page and exported reports"
                />
                <PanelBody className="flex flex-wrap items-center gap-4">
                    {logo ? (
                        <img
                            src={logo}
                            alt="Organization logo"
                            className="h-16 border bg-white object-contain p-1"
                        />
                    ) : (
                        <span className="text-sm text-muted-foreground">
                            No logo uploaded.
                        </span>
                    )}
                    <form
                        className="flex flex-wrap items-center gap-2"
                        onSubmit={(x) => {
                            x.preventDefault();
                            logoForm.post(appUrl('/settings/logo'), {
                                forceFormData: true,
                                preserveScroll: true,
                                onSuccess: () => logoForm.reset(),
                            });
                        }}
                    >
                        <input
                            type="file"
                            accept="image/png,image/jpeg,image/webp"
                            onChange={(x) =>
                                logoForm.setData(
                                    'logo',
                                    x.target.files?.[0] ?? null,
                                )
                            }
                            className="text-sm"
                            aria-label="Logo file"
                        />
                        <Button
                            type="submit"
                            size="sm"
                            disabled={
                                !logoForm.data.logo || logoForm.processing
                            }
                        >
                            Upload
                        </Button>
                        {logo && (
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    router.post(
                                        appUrl('/settings/logo'),
                                        { remove: true },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Remove
                            </Button>
                        )}
                    </form>
                    {logoForm.errors.logo && (
                        <p className="w-full text-xs text-red-700">
                            {logoForm.errors.logo}
                        </p>
                    )}
                </PanelBody>
            </Panel>
        </div>
    );
}

function NumberField({
    label,
    name,
    d,
    e,
    set,
    hint,
    min = 0,
}: {
    label: string;
    name: string;
    d: S;
    e: Record<string, string>;
    set: (k: string, v: unknown) => void;
    hint?: string;
    min?: number;
}) {
    return (
        <Field label={label} error={e[name]} hint={hint}>
            <TextInput
                type="number"
                min={min}
                value={String(d[name] ?? '')}
                onChange={(x) =>
                    set(
                        name,
                        x.target.value === '' ? '' : Number(x.target.value),
                    )
                }
            />
        </Field>
    );
}

function BookingRules({ settings, policies }: Props) {
    const keys = [
        'default_approval_policy',
        'min_duration_minutes',
        'max_duration_minutes',
        'max_advance_days',
        'min_notice_minutes',
        'cancellation_notice_minutes',
        'modification_notice_minutes',
        'buffer_minutes',
        'recurrence_max_occurrences',
        'recurrence_max_months',
        'reminder_minutes',
        'auto_complete',
        'show_titles_to_staff',
    ];
    const form = useForm(pick(settings, keys));
    const d = form.data as unknown as S;
    const e = form.errors as Record<string, string>;
    const set = (k: string, v: unknown) => form.setData(k as never, v as never);
    const [reminders, setReminders] = useState(
        (settings.reminder_minutes ?? []).join(', '),
    );

    return (
        <Section
            title="Booking rules"
            description="Checked on the server for every request, change and approval."
            processing={form.processing}
            onSubmit={() => {
                form.transform((data) => ({
                    ...data,
                    reminder_minutes: reminders
                        .split(',')
                        .map((x) => parseInt(x.trim(), 10))
                        .filter((n) => !Number.isNaN(n)),
                }));
                form.put(appUrl('/settings/booking'), { preserveScroll: true });
            }}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <Field
                    label="Default approval policy for new resources"
                    error={e.default_approval_policy}
                >
                    <Select
                        value={String(d.default_approval_policy)}
                        onChange={(x) =>
                            set('default_approval_policy', x.target.value)
                        }
                    >
                        {policies.map((p) => (
                            <option key={p.value} value={p.value}>
                                {p.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <div />
                <NumberField
                    label="Shortest booking (minutes)"
                    name="min_duration_minutes"
                    d={d}
                    e={e}
                    set={set}
                    min={5}
                />
                <NumberField
                    label="Longest booking (minutes)"
                    name="max_duration_minutes"
                    d={d}
                    e={e}
                    set={set}
                    min={5}
                />
                <NumberField
                    label="Book at most this many days ahead"
                    name="max_advance_days"
                    d={d}
                    e={e}
                    set={set}
                    min={1}
                />
                <NumberField
                    label="Minimum notice before a meeting (minutes)"
                    name="min_notice_minutes"
                    d={d}
                    e={e}
                    set={set}
                />
                <NumberField
                    label="Staff may cancel until (minutes before start)"
                    name="cancellation_notice_minutes"
                    d={d}
                    e={e}
                    set={set}
                    hint="0 = until the meeting starts"
                />
                <NumberField
                    label="Staff may modify until (minutes before start)"
                    name="modification_notice_minutes"
                    d={d}
                    e={e}
                    set={set}
                />
                <NumberField
                    label="Preparation buffer after each meeting (minutes)"
                    name="buffer_minutes"
                    d={d}
                    e={e}
                    set={set}
                    hint="Counted in conflict checks"
                />
                <div />
                <NumberField
                    label="Most occurrences in a recurring series"
                    name="recurrence_max_occurrences"
                    d={d}
                    e={e}
                    set={set}
                    min={2}
                />
                <NumberField
                    label="Longest recurring series (months)"
                    name="recurrence_max_months"
                    d={d}
                    e={e}
                    set={set}
                    min={1}
                />
                <Field
                    label="Reminders (minutes before, comma-separated)"
                    error={e.reminder_minutes ?? e['reminder_minutes.0']}
                    hint="e.g. 1440, 60 = a day and an hour before"
                >
                    <TextInput
                        value={reminders}
                        onChange={(x) => setReminders(x.target.value)}
                    />
                </Field>
            </div>
            <div className="grid gap-2">
                <Checkbox
                    label="Mark approved meetings completed automatically once they end"
                    checked={Boolean(d.auto_complete)}
                    onChange={(x) => set('auto_complete', x.target.checked)}
                />
                <Checkbox
                    label="Show meeting titles and organizers of others' bookings to staff (otherwise staff see only that a resource is reserved)"
                    checked={Boolean(d.show_titles_to_staff)}
                    onChange={(x) =>
                        set('show_titles_to_staff', x.target.checked)
                    }
                />
            </div>
        </Section>
    );
}

function Notifications({ settings, events, mail }: Props) {
    const form = useForm(
        pick(settings, [
            'email_notifications',
            'notification_events',
            'email_footer',
        ]),
    );
    const d = form.data as unknown as S;
    const set = (k: string, v: unknown) => form.setData(k as never, v as never);

    return (
        <Section
            title="Notifications"
            description="In-app notifications are always kept; these settings control e-mail."
            processing={form.processing}
            onSubmit={() =>
                form.put(appUrl('/settings/notifications'), {
                    preserveScroll: true,
                })
            }
        >
            <Notice>
                Mail is sent through <strong>{mail.mailer}</strong> from{' '}
                <strong>{mail.from}</strong> (set in the server environment,
                never stored here). E-mails are queued and sent once the change
                is saved.
            </Notice>
            <Checkbox
                label="Send e-mail notifications"
                checked={Boolean(d.email_notifications)}
                onChange={(x) => set('email_notifications', x.target.checked)}
            />
            <fieldset className="grid gap-1 border p-2">
                <legend className="px-1 text-xs font-semibold">
                    E-mail for these events
                </legend>
                {events.map((ev) => (
                    <Checkbox
                        key={ev.key}
                        label={ev.label}
                        disabled={!d.email_notifications}
                        checked={Boolean(d.notification_events[ev.key])}
                        onChange={(x) =>
                            set('notification_events', {
                                ...d.notification_events,
                                [ev.key]: x.target.checked,
                            })
                        }
                    />
                ))}
            </fieldset>
            <Field
                label="E-mail footer"
                error={(form.errors as Record<string, string>).email_footer}
            >
                <TextArea
                    rows={2}
                    value={String(d.email_footer ?? '')}
                    onChange={(x) => set('email_footer', x.target.value)}
                />
            </Field>
        </Section>
    );
}
