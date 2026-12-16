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
import { AvailabilityBadge, ButtonLink } from '@/components/ui';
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
                            <ButtonLink
                                href={appUrl('/resource-types')}
                                variant="outline"
                            >
                                <Boxes className="size-4" /> Resource types
                            </ButtonLink>
                        )}
                        {canCreate && (
                            <ButtonLink
                                href={appUrl(
                                    `/resources/create${query({ type: filters.type })}`,
                                )}
                            >
                                <Plus className="size-4" /> Add resource
                            </ButtonLink>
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
                            {r.photo && (
                                <img
                                    src={r.photo}
                                    alt=""
                                    className="h-32 w-full object-cover"
                                />
                            )}
                            <div className="flex flex-1 flex-col gap-2 p-3">
                                <div className="flex items-start gap-3">
                                    {!r.photo && (
                                        <span className="grid size-10 shrink-0 place-items-center bg-accent text-primary">
                                            <KindIcon
                                                kind={r.kind}
                                                className="size-5"
                                            />
                                        </span>
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <Link
                                            href={appUrl(`/resources/${r.id}`)}
                                            className="font-semibold hover:text-primary hover:underline"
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
                                <ul className="flex flex-wrap gap-x-3 gap-y-1 text-sm text-muted-foreground">
                                    {r.pooled && (
                                        <li className="flex items-center gap-1">
                                            <Package
                                                className="size-3.5"
                                                aria-hidden
                                            />
                                            {r.quantity} units
                                        </li>
                                    )}
                                    {r.seats !== null && (
                                        <li className="flex items-center gap-1">
                                            <Users
                                                className="size-3.5"
                                                aria-hidden
                                            />
                                            {r.seats} seats
                                        </li>
                                    )}
                                    {r.location && (
                                        <li className="flex items-center gap-1">
                                            <MapPin
                                                className="size-3.5"
                                                aria-hidden
                                            />
                                            {r.location}
                                        </li>
                                    )}
                                </ul>
                                <p className="text-xs text-muted-foreground">
                                    {r.availability.detail} · {r.approvalLabel}
                                    {r.status !== 'active' && (
                                        <strong className="text-foreground">
                                            {' '}
                                            · {r.statusLabel}
                                        </strong>
                                    )}
                                    {r.managers.length > 0 &&
                                        ` · Managed by ${r.managers.join(', ')}`}
                                </p>
                                <div className="mt-auto flex items-center gap-3 border-t pt-2">
                                    <Link
                                        href={appUrl(
                                            `/calendar?resource=${r.id}`,
                                        )}
                                        className="text-sm text-primary hover:underline"
                                    >
                                        Calendar
                                    </Link>
                                    <Link
                                        href={appUrl(`/resources/${r.id}`)}
                                        className="text-sm text-primary hover:underline"
                                    >
                                        Details
                                    </Link>
                                    {canBook && r.status === 'active' && (
                                        <ButtonLink
                                            href={appUrl(
                                                `/bookings/create?resource=${r.id}`,
                                            )}
                                            className="ml-auto"
                                        >
                                            Book
                                        </ButtonLink>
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
