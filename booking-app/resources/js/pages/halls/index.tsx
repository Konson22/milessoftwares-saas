import { Head, Link } from '@inertiajs/react';
import { Building2, MapPin, Plus, Users, Wrench } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { AvailabilityBadge } from '@/components/ui';
import type { Availability, HallSummary } from '@/types';
import { appUrl } from '@/lib/url';

type Row = HallSummary & {
    availability: Availability;
    equipment: string[];
    managers: string[];
    photo: string | null;
    canEdit: boolean;
};

type Props = {
    halls: Row[];
    canCreate: boolean;
    canBook: boolean;
    canManageEquipment: boolean;
};

export default function HallsIndex({
    halls,
    canCreate,
    canBook,
    canManageEquipment,
}: Props) {
    return (
        <>
            <Head title="Meeting halls" />
            <PageHeader
                title="Meeting halls"
                actions={
                    <>
                        {canManageEquipment && (
                            <Link
                                href={appUrl('/equipment')}
                                className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                            >
                                <Wrench className="size-4" /> Equipment list
                            </Link>
                        )}
                        {canCreate && (
                            <Link
                                href={appUrl('/halls/create')}
                                className="inline-flex h-8 items-center gap-1.5 bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                            >
                                <Plus className="size-4" /> Add hall
                            </Link>
                        )}
                    </>
                }
            />
            {halls.length === 0 ? (
                <EmptyState icon={Building2} title="No meeting halls yet" />
            ) : (
                <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    {halls.map((h) => (
                        <article
                            key={h.id}
                            className="flex flex-col border bg-card"
                        >
                            {h.photo ? (
                                <img
                                    src={h.photo}
                                    alt=""
                                    className="h-40 w-full object-cover"
                                />
                            ) : (
                                <div className="grid h-24 place-items-center bg-[#eef2f8] text-[#7b8794]">
                                    <Building2 className="size-8" aria-hidden />
                                </div>
                            )}
                            <div className="flex flex-1 flex-col gap-2 p-3">
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <Link
                                            href={appUrl(`/halls/${h.id}`)}
                                            className="text-base font-semibold hover:text-primary hover:underline"
                                        >
                                            {h.name}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {h.code}
                                        </p>
                                    </div>
                                    <AvailabilityBadge
                                        availability={h.availability}
                                    />
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    {h.availability.detail}
                                </p>
                                <ul className="grid gap-1 text-sm">
                                    <li className="flex items-center gap-1.5">
                                        <Users className="size-4 text-muted-foreground" />{' '}
                                        {h.capacity} seats
                                    </li>
                                    {h.location && (
                                        <li className="flex items-center gap-1.5">
                                            <MapPin className="size-4 text-muted-foreground" />{' '}
                                            {h.location}
                                        </li>
                                    )}
                                    <li className="text-xs">
                                        Approval: {h.approvalLabel}
                                        {h.status !== 'active' && (
                                            <strong> · {h.statusLabel}</strong>
                                        )}
                                    </li>
                                    {h.equipment.length > 0 && (
                                        <li className="text-xs text-muted-foreground">
                                            {h.equipment.join(' · ')}
                                        </li>
                                    )}
                                </ul>
                                <div className="mt-auto flex gap-2 pt-2">
                                    <Link
                                        href={appUrl(`/halls/${h.id}`)}
                                        className="inline-flex h-8 items-center border bg-white px-3 text-sm hover:bg-accent"
                                    >
                                        Details
                                    </Link>
                                    <Link
                                        href={appUrl(`/calendar?hall=${h.id}`)}
                                        className="inline-flex h-8 items-center border bg-white px-3 text-sm hover:bg-accent"
                                    >
                                        Calendar
                                    </Link>
                                    {canBook && h.status === 'active' && (
                                        <Link
                                            href={appUrl(
                                                `/bookings/create?hall=${h.id}`,
                                            )}
                                            className="ml-auto inline-flex h-8 items-center bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                                        >
                                            Book
                                        </Link>
                                    )}
                                </div>
                            </div>
                        </article>
                    ))}
                </div>
            )}
        </>
    );
}
