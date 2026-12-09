import { Head, Link } from '@inertiajs/react';
import {
    Boxes,
    Building2,
    Car,
    MapPin,
    Package,
    Plus,
    Users,
} from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { cn } from '@miles/ui/lib/utils';
import { AvailabilityBadge } from '@/components/ui';
import type {
    Availability,
    ResourceKind,
    ResourceSummary,
    ResourceTypeSummary,
} from '@/types';
import { appUrl } from '@/lib/url';
import { query } from '@/lib/format';

type Row = ResourceSummary & {
    availability: Availability;
    managers: string[];
    photo: string | null;
    canEdit: boolean;
};

type Props = {
    resources: Row[];
    types: ResourceTypeSummary[];
    filters: { type: number | null; kind: string | null };
    canCreate: boolean;
    canBook: boolean;
    canManageTypes: boolean;
};

export function KindIcon({
    kind,
    className,
}: {
    kind: ResourceKind;
    className?: string;
}) {
    const Icon =
        kind === 'space' ? Building2 : kind === 'asset' ? Package : Users;

    return <Icon className={className} aria-hidden />;
}

export default function ResourcesIndex({
    resources,
    types,
    filters,
    canCreate,
    canBook,
    canManageTypes,
}: Props) {
    const chip = (active: boolean) =>
        cn(
            'inline-flex h-7 items-center gap-1 border px-2.5 text-xs',
            active
                ? 'border-primary bg-primary text-white'
                : 'bg-white hover:bg-accent',
        );

    return (
        <>
            <Head title="Resources" />
            <PageHeader
                title="Resources"
                actions={
                    <>
                        {canManageTypes && (
                            <Link
                                href={appUrl('/resource-types')}
                                className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                            >
                                <Boxes className="size-4" /> Resource types
                            </Link>
                        )}
                        {canCreate && (
                            <Link
                                href={appUrl(
                                    `/resources/create${query({ type: filters.type })}`,
                                )}
                                className="inline-flex h-8 items-center gap-1.5 bg-primary px-3 text-sm font-medium text-white hover:bg-blue-700"
                            >
                                <Plus className="size-4" /> Add resource
                            </Link>
                        )}
                    </>
                }
            />

            {types.length > 0 && (
                <nav
                    className="mb-3 flex flex-wrap gap-1.5"
                    aria-label="Filter by type"
                >
                    <Link
                        href={appUrl('/resources')}
                        className={chip(!filters.type && !filters.kind)}
                    >
                        All
                    </Link>
                    <Link
                        href={appUrl('/resources?kind=space')}
                        className={chip(filters.kind === 'space')}
                    >
                        <Building2 className="size-3.5" /> Spaces
                    </Link>
                    <Link
                        href={appUrl('/resources?kind=asset')}
                        className={chip(filters.kind === 'asset')}
                    >
                        <Car className="size-3.5" /> Assets
                    </Link>
                    <span className="mx-1 w-px bg-border" aria-hidden />
                    {types.map((t) => (
                        <Link
                            key={t.id}
                            href={appUrl(`/resources?type=${t.id}`)}
                            className={chip(filters.type === t.id)}
                        >
                            {t.name}
                        </Link>
                    ))}
                </nav>
            )}

            {resources.length === 0 ? (
                <EmptyState icon={Boxes} title="Nothing to book here yet">
                    {canCreate
                        ? 'Add the rooms, vehicles or equipment people can book.'
                        : null}
                </EmptyState>
            ) : (
                <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    {resources.map((r) => (
                        <article
                            key={r.id}
                            className="flex flex-col border bg-card"
                        >
                            {r.photo ? (
                                <img
                                    src={r.photo}
                                    alt=""
                                    className="h-40 w-full object-cover"
                                />
                            ) : (
                                <div className="grid h-20 place-items-center bg-[#eef2f8] text-[#7b8794]">
                                    <KindIcon
                                        kind={r.kind}
                                        className="size-8"
                                    />
                                </div>
                            )}
                            <div className="flex flex-1 flex-col gap-2 p-3">
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <Link
                                            href={appUrl(`/resources/${r.id}`)}
                                            className="text-base font-semibold hover:text-primary hover:underline"
                                        >
                                            {r.name}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {r.type} · {r.code}
                                        </p>
                                    </div>
                                    <AvailabilityBadge
                                        availability={r.availability}
                                    />
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    {r.availability.detail}
                                </p>
                                <ul className="grid gap-1 text-sm">
                                    {r.pooled && (
                                        <li className="flex items-center gap-1.5">
                                            <Package className="size-4 text-muted-foreground" />{' '}
                                            {r.quantity} units
                                        </li>
                                    )}
                                    {r.seats !== null && (
                                        <li className="flex items-center gap-1.5">
                                            <Users className="size-4 text-muted-foreground" />{' '}
                                            {r.seats} seats
                                        </li>
                                    )}
                                    {r.location && (
                                        <li className="flex items-center gap-1.5">
                                            <MapPin className="size-4 text-muted-foreground" />{' '}
                                            {r.location}
                                        </li>
                                    )}
                                    <li className="text-xs">
                                        Approval: {r.approvalLabel}
                                        {r.status !== 'active' && (
                                            <strong> · {r.statusLabel}</strong>
                                        )}
                                    </li>
                                    {r.managers.length > 0 && (
                                        <li className="text-xs text-muted-foreground">
                                            Managed by {r.managers.join(', ')}
                                        </li>
                                    )}
                                </ul>
                                <div className="mt-auto flex gap-2 pt-2">
                                    <Link
                                        href={appUrl(`/resources/${r.id}`)}
                                        className="inline-flex h-8 items-center border bg-white px-3 text-sm hover:bg-accent"
                                    >
                                        Details
                                    </Link>
                                    <Link
                                        href={appUrl(
                                            `/calendar?resource=${r.id}`,
                                        )}
                                        className="inline-flex h-8 items-center border bg-white px-3 text-sm hover:bg-accent"
                                    >
                                        Calendar
                                    </Link>
                                    {canBook && r.status === 'active' && (
                                        <Link
                                            href={appUrl(
                                                `/bookings/create?resource=${r.id}`,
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
