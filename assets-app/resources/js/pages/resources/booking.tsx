import { Head, Link } from '@inertiajs/react';
import { CalendarClock } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { ActionButton } from '@/components/actions';
import type { BookingOptions, BookingRule } from '@/components/availability';
import { BookingRuleForm, RuleSummary } from '@/components/availability';
import { Badge } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import { index as resourcesIndex, show } from '@/routes/resources';
import * as categoryBooking from '@/routes/resources/categories/booking';

type Props = {
    categories: {
        id: string;
        name: string;
        assets: number;
        policy: BookingRule | null;
    }[];
    assets: { id: string; label: string; policy: BookingRule }[];
    options: BookingOptions;
};

/**
 * Booking rules (ADR-0036): which categories, and which single assets,
 * are booked internally or hired out, and how. Assets with no rule stay
 * out of booking.
 */
export default function BookingRules({ categories, assets, options }: Props) {
    return (
        <>
            <Head title="Booking rules" />
            <PageHeader
                title="Booking rules"
                description={
                    <>
                        <Link
                            href={resourcesIndex()}
                            className="hover:underline"
                        >
                            Assets
                        </Link>{' '}
                        · Which assets people may book, hire out or take on
                        trips, and on what terms. An asset's own rule wins over
                        its category's.
                    </>
                }
            />

            <div className="grid gap-6">
                <Panel>
                    <PanelHeader title="By category" />
                    {categories.length === 0 ? (
                        <EmptyState
                            icon={CalendarClock}
                            title="No categories yet"
                        >
                            Add asset categories on the Assets page first.
                        </EmptyState>
                    ) : (
                        <ul className="divide-y">
                            {categories.map((c) => (
                                <li
                                    key={c.id}
                                    className="grid gap-3 px-4 py-4 sm:grid-cols-[1fr_2fr_auto]"
                                >
                                    <div>
                                        <p className="font-medium">{c.name}</p>
                                        <p className="text-xs text-muted-foreground">
                                            {c.assets}{' '}
                                            {c.assets === 1
                                                ? 'asset'
                                                : 'assets'}
                                        </p>
                                    </div>
                                    <div>
                                        {c.policy ? (
                                            <RuleSummary
                                                rule={c.policy}
                                                options={options}
                                            />
                                        ) : (
                                            <Badge>No rule: not booked</Badge>
                                        )}
                                    </div>
                                    <div className="flex flex-wrap items-start gap-2">
                                        <Toggle
                                            label={
                                                c.policy
                                                    ? 'Change'
                                                    : 'Set a rule'
                                            }
                                            variant="outline"
                                        >
                                            {(close) => (
                                                <BookingRuleForm
                                                    url={
                                                        categoryBooking.update(
                                                            c.id,
                                                        ).url
                                                    }
                                                    initial={c.policy}
                                                    options={options}
                                                    onDone={close}
                                                />
                                            )}
                                        </Toggle>
                                        {c.policy && (
                                            <ActionButton
                                                url={
                                                    categoryBooking.destroy(
                                                        c.id,
                                                    ).url
                                                }
                                                method="delete"
                                                label="Remove"
                                                variant="outline"
                                                confirm={`Stop booking ${c.name}? Bookings already made stay.`}
                                            />
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>

                <Panel>
                    <PanelHeader
                        title="Single assets"
                        description="Set on the asset's Bookings tab."
                    />
                    <PanelBody>
                        {assets.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No asset has a rule of its own.
                            </p>
                        ) : (
                            <ul className="divide-y">
                                {assets.map((a) => (
                                    <li
                                        key={a.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm"
                                    >
                                        <Link
                                            href={show(a.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {a.label}
                                        </Link>
                                        <Badge tone="info">
                                            {a.policy.usageLabel}
                                        </Badge>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </PanelBody>
                </Panel>
            </div>
        </>
    );
}
