import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { ActionButton } from '@/components/actions';
import { Badge } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import { show as showMaintenance } from '@/routes/maintenance';
import {
    main as makeMain,
    index as branchesIndex,
} from '@/routes/organization/branches';
import { index as placesIndex } from '@/routes/organization/places';
import { index as staffIndex } from '@/routes/organization/staff';
import { center } from '@/routes/reports';
import { show as showAsset } from '@/routes/resources';
import { show as showVerification } from '@/routes/verifications';
import type { BranchRow } from './branches';
import { BranchForm } from './branches';

type Place = {
    id: string;
    name: string;
    code: string | null;
    officeTypeLabel: string | null;
    department: string | null;
    building: string | null;
    floor: string | null;
    room: string | null;
    responsible: string | null;
    active: boolean;
};

type Props = {
    branch: BranchRow & {
        country: string | null;
        region: string | null;
        address: string | null;
        phone: string | null;
        email: string | null;
        openedOn: string | null;
        description: string | null;
        managerId: string | null;
    };
    offices: Place[];
    stores: Place[];
    departments: { id: string; name: string; code: string; home: boolean }[];
    staff: {
        id: string;
        name: string;
        employeeId: string | null;
        jobTitle: string | null;
        office: string | null;
        department: string | null;
        statusLabel: string;
    }[];
    assets: {
        id: string;
        label: string;
        category: string | null;
        location: string | null;
        status: string;
    }[];
    assetStatusCounts: { status: string; count: number }[];
    assignments: { staff: number; offices: number };
    transfers: {
        id: string;
        reference: string;
        asset: string;
        status: string;
        incoming: boolean;
    }[];
    maintenance: {
        id: string;
        reference: string;
        title: string;
        status: string;
    }[];
    verifications: {
        id: string;
        reference: string;
        title: string;
        status: string;
    }[];
    activity: {
        at: string | null;
        action: string;
        subject: string;
        by: string | null;
    }[];
    statuses: Record<string, string>;
    managers: Option[];
    can: { manage: boolean; managePlaces: boolean };
};

const TABS = [
    ['overview', 'Overview'],
    ['offices', 'Offices'],
    ['departments', 'Departments'],
    ['staff', 'Staff'],
    ['stores', 'Stores'],
    ['assets', 'Assets'],
    ['assignments', 'Assignments'],
    ['transfers', 'Transfers'],
    ['maintenance', 'Maintenance'],
    ['verification', 'Physical verification'],
    ['reports', 'Reports'],
    ['activity', 'Activity history'],
] as const;

type Tab = (typeof TABS)[number][0];

/** A branch profile (ADR-0040 O1, brief §5). */
export default function BranchProfile(props: Props) {
    const { branch, can } = props;
    const [tab, setTab] = useState<Tab>('overview');

    return (
        <>
            <Head title={branch.name} />
            <PageHeader
                title={branch.name}
                description={
                    <>
                        <Link
                            href={branchesIndex().url}
                            className="hover:underline"
                        >
                            Branches
                        </Link>
                        {` · ${branch.code}${branch.city ? ` · ${branch.city}` : ''}`}
                    </>
                }
                badges={
                    <>
                        {branch.isMain && (
                            <Badge tone="info">Main branch</Badge>
                        )}
                        <Badge>{branch.statusLabel}</Badge>
                    </>
                }
                actions={
                    can.manage && (
                        <div className="flex flex-wrap gap-2">
                            {!branch.isMain && branch.status === 'active' && (
                                <ActionButton
                                    url={makeMain(branch.id).url}
                                    label="Make main branch"
                                    variant="outline"
                                    confirm={`Make ${branch.name} the main branch? The current main branch becomes a regular branch.`}
                                />
                            )}
                            <Toggle label="Change details" variant="outline">
                                {(done) => (
                                    <BranchForm
                                        statuses={props.statuses}
                                        managers={props.managers}
                                        branch={branch}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                        </div>
                    )
                }
            />
            <div className="mb-4 flex flex-wrap gap-2" role="tablist">
                {TABS.map(([key, label]) => (
                    <button
                        key={key}
                        type="button"
                        role="tab"
                        aria-selected={tab === key}
                        onClick={() => setTab(key)}
                        className={`rounded-md border px-3 py-1.5 text-sm ${tab === key ? 'border-primary bg-primary text-primary-foreground' : 'bg-white'}`}
                    >
                        {label}
                    </button>
                ))}
            </div>
            <Panel>
                <PanelBody>
                    <TabBody tab={tab} {...props} />
                </PanelBody>
            </Panel>
        </>
    );
}

function TabBody({ tab, ...p }: Props & { tab: Tab }) {
    const list = (
        rows: { key: string; node: React.ReactNode }[],
        empty: string,
    ) =>
        rows.length === 0 ? (
            <p className="text-sm text-muted-foreground">{empty}</p>
        ) : (
            <ul className="divide-y text-sm">
                {rows.map((r) => (
                    <li key={r.key} className="py-2">
                        {r.node}
                    </li>
                ))}
            </ul>
        );
    const places = (rows: Place[]) =>
        list(
            rows.map((o) => ({
                key: o.id,
                node: (
                    <>
                        <span className="font-medium">{o.name}</span>
                        {o.code && (
                            <span className="text-muted-foreground">
                                {' '}
                                · {o.code}
                            </span>
                        )}
                        <div className="text-muted-foreground">
                            {[
                                o.officeTypeLabel,
                                o.department,
                                [
                                    o.building,
                                    o.floor && `floor ${o.floor}`,
                                    o.room && `room ${o.room}`,
                                ]
                                    .filter(Boolean)
                                    .join(', '),
                                o.responsible && `responsible ${o.responsible}`,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </div>
                    </>
                ),
            })),
            'None yet.',
        );

    switch (tab) {
        case 'overview':
            return (
                <div className="grid gap-4 text-sm md:grid-cols-2">
                    <dl className="grid grid-cols-[10rem_1fr] gap-x-3 gap-y-1">
                        {(
                            [
                                ['Manager', p.branch.manager],
                                ['Country', p.branch.country],
                                ['Region', p.branch.region],
                                ['City', p.branch.city],
                                ['Address', p.branch.address],
                                ['Telephone', p.branch.phone],
                                ['Email', p.branch.email],
                                ['Opened', p.branch.openedOn],
                            ] as const
                        ).map(([k, v]) => (
                            <div key={k} className="contents">
                                <dt className="text-muted-foreground">{k}</dt>
                                <dd>{v ?? '—'}</dd>
                            </div>
                        ))}
                    </dl>
                    <div className="grid gap-2">
                        <div>
                            {p.offices.length} offices · {p.stores.length}{' '}
                            stores · {p.staff.length} staff · {p.assets.length}{' '}
                            assets
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {p.assetStatusCounts.map((s) => (
                                <Badge key={s.status}>
                                    {s.status}: {s.count}
                                </Badge>
                            ))}
                        </div>
                        {p.branch.description && (
                            <p className="whitespace-pre-line">
                                {p.branch.description}
                            </p>
                        )}
                    </div>
                </div>
            );
        case 'offices':
            return (
                <>
                    {places(p.offices)}
                    {p.can.managePlaces && (
                        <Link
                            href={
                                placesIndex(
                                    { kind: 'office' },
                                    { query: { branch: p.branch.id } },
                                ).url
                            }
                            className="mt-3 inline-block text-sm underline"
                        >
                            Manage offices
                        </Link>
                    )}
                </>
            );
        case 'stores':
            return (
                <>
                    {places(p.stores)}
                    {p.can.managePlaces && (
                        <Link
                            href={
                                placesIndex(
                                    { kind: 'store' },
                                    { query: { branch: p.branch.id } },
                                ).url
                            }
                            className="mt-3 inline-block text-sm underline"
                        >
                            Manage stores
                        </Link>
                    )}
                </>
            );
        case 'departments':
            return list(
                p.departments.map((d) => ({
                    key: d.id,
                    node: (
                        <>
                            {d.name}{' '}
                            <span className="text-muted-foreground">
                                · {d.code}
                                {d.home ? ' · home branch' : ' · staff here'}
                            </span>
                        </>
                    ),
                })),
                'No department works here yet.',
            );
        case 'staff':
            return (
                <>
                    {list(
                        p.staff.map((s) => ({
                            key: s.id,
                            node: (
                                <>
                                    <span className="font-medium">
                                        {s.name}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {' '}
                                        ·{' '}
                                        {[
                                            s.employeeId,
                                            s.jobTitle,
                                            s.department,
                                            s.office,
                                            s.statusLabel,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                </>
                            ),
                        })),
                        'No staff here yet.',
                    )}
                    <Link
                        href={
                            staffIndex({ query: { branch: p.branch.id } }).url
                        }
                        className="mt-3 inline-block text-sm underline"
                    >
                        Open in Staff
                    </Link>
                </>
            );
        case 'assets':
            return list(
                p.assets.map((a) => ({
                    key: a.id,
                    node: (
                        <>
                            <Link
                                href={showAsset(a.id).url}
                                className="underline-offset-2 hover:underline"
                            >
                                {a.label}
                            </Link>
                            <span className="text-muted-foreground">
                                {' '}
                                ·{' '}
                                {[a.category, a.location, a.status]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </span>
                        </>
                    ),
                })),
                'No assets are accountable to this branch.',
            );
        case 'assignments':
            return (
                <p className="text-sm">
                    {p.assignments.staff} asset(s) assigned to staff ·{' '}
                    {p.assignments.offices} asset(s) assigned to offices and
                    stores of this branch.
                </p>
            );
        case 'transfers':
            return list(
                p.transfers.map((t) => ({
                    key: t.id,
                    node: (
                        <>
                            {t.reference} · {t.asset}{' '}
                            <span className="text-muted-foreground">
                                · {t.status}
                                {t.incoming ? ' · incoming' : ''}
                            </span>
                        </>
                    ),
                })),
                'No transfers.',
            );
        case 'maintenance':
            return list(
                p.maintenance.map((m) => ({
                    key: m.id,
                    node: (
                        <Link
                            href={showMaintenance(m.id).url}
                            className="underline-offset-2 hover:underline"
                        >
                            {m.reference} · {m.title} · {m.status}
                        </Link>
                    ),
                })),
                'No maintenance.',
            );
        case 'verification':
            return list(
                p.verifications.map((v) => ({
                    key: v.id,
                    node: (
                        <Link
                            href={showVerification(v.id).url}
                            className="underline-offset-2 hover:underline"
                        >
                            {v.reference} · {v.title} · {v.status}
                        </Link>
                    ),
                })),
                'No verification campaign in this branch yet.',
            );
        case 'reports':
            return (
                <p className="text-sm">
                    Branch reports are in the{' '}
                    <Link href={center().url} className="underline">
                        reporting centre
                    </Link>
                    ; what you see there is limited to the branches you reach.
                </p>
            );
        default:
            return list(
                p.activity.map((e, i) => ({
                    key: `${e.at}-${i}`,
                    node: (
                        <>
                            <span className="text-muted-foreground">
                                {e.at ? new Date(e.at).toLocaleString() : ''}
                            </span>{' '}
                            · {e.action} · {e.subject}
                            {e.by && (
                                <span className="text-muted-foreground">
                                    {' '}
                                    · {e.by}
                                </span>
                            )}
                        </>
                    ),
                })),
                'Nothing recorded yet.',
            );
    }
}
