import { Head, useForm } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    DefinitionList,
    Field,
    Notice,
    Select,
    TextInput,
} from '@/components/ui';
import type { PersonRow } from '@/pages/people/index';
import {
    CreateFeedButton,
    FeedHelp,
    FeedLink,
} from '@/components/calendar-feeds';
import type { CalendarFeed } from '@/components/calendar-feeds';
import { appUrl } from '@/lib/url';

/**
 * Their own details in this workspace. Name, e-mail, password and photo
 * belong to their workspace account and are changed there.
 */
export default function Profile({
    profile,
    departments,
    feeds,
}: {
    profile: PersonRow & {
        department_id: number | null;
        roles: string[];
        managedResources: string[];
    };
    departments: { id: number; name: string }[];
    feeds: CalendarFeed[];
}) {
    const mine = feeds.find((f) => f.resourceId === null);
    const form = useForm({
        department_id: profile.department_id ?? ('' as number | ''),
        phone: profile.phone ?? '',
        job_title: profile.jobTitle ?? '',
    });

    return (
        <>
            <Head title="My profile" />
            <PageHeader title="My profile" />
            <div className="grid max-w-5xl gap-3 lg:grid-cols-2">
                <Panel>
                    <PanelHeader
                        title="In Booking"
                        description="Your bookings default to this department"
                    />
                    <PanelBody>
                        <form
                            className="grid gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.put(appUrl('/profile'), {
                                    preserveScroll: true,
                                });
                            }}
                        >
                            <Field
                                label="Department"
                                error={form.errors.department_id}
                            >
                                <Select
                                    value={form.data.department_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'department_id',
                                            e.target.value === ''
                                                ? ''
                                                : Number(e.target.value),
                                        )
                                    }
                                >
                                    <option value="">None</option>
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            <Field label="Phone" error={form.errors.phone}>
                                <TextInput
                                    value={form.data.phone}
                                    onChange={(e) =>
                                        form.setData('phone', e.target.value)
                                    }
                                />
                            </Field>
                            <Field
                                label="Job title"
                                error={form.errors.job_title}
                            >
                                <TextInput
                                    value={form.data.job_title}
                                    onChange={(e) =>
                                        form.setData(
                                            'job_title',
                                            e.target.value,
                                        )
                                    }
                                />
                            </Field>
                            <div>
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    Save
                                </Button>
                            </div>
                        </form>
                    </PanelBody>
                </Panel>
                <Panel>
                    <PanelHeader title="Account" />
                    <PanelBody className="grid gap-3">
                        <DefinitionList
                            items={[
                                ['Name', profile.name],
                                ['E-mail', profile.email],
                                [
                                    'Booking role',
                                    profile.roles.join(', ') || null,
                                ],
                                [
                                    'Manages',
                                    profile.managedResources.join(', ') || null,
                                ],
                            ]}
                        />
                        <Notice>
                            Your name, e-mail, password and roles belong to your
                            workspace account and are changed in the workspace.
                        </Notice>
                    </PanelBody>
                </Panel>
                <Panel className="lg:col-span-2">
                    <PanelHeader
                        title="Calendar subscriptions"
                        description="See your bookings in Google Calendar, Outlook or Apple Calendar"
                    />
                    <PanelBody className="grid gap-3">
                        {mine ? (
                            <FeedLink feed={mine} />
                        ) : (
                            <div className="flex flex-wrap items-center gap-3">
                                <CreateFeedButton label="Make my bookings link" />
                                <span className="text-sm text-muted-foreground">
                                    Your requests and confirmed bookings, kept
                                    up to date in your calendar.
                                </span>
                            </div>
                        )}
                        {feeds
                            .filter((f) => f.resourceId !== null)
                            .map((f) => (
                                <FeedLink key={f.id} feed={f} />
                            ))}
                        <FeedHelp />
                    </PanelBody>
                </Panel>
            </div>
        </>
    );
}
