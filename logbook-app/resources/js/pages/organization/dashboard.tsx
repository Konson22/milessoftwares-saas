import { Head, Link, router } from '@inertiajs/react';
import {
    Boxes,
    Building2,
    ClipboardList,
    PackageOpen,
    ShieldAlert,
    Users,
} from 'lucide-react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { SelectField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { index as approvals } from '@/routes/approvals';
import { index as handovers } from '@/routes/handovers';
import { index as maintenance } from '@/routes/maintenance';
import { dashboard } from '@/routes/organization';
import { index as policyExceptions } from '@/routes/policy-exceptions';
import { show as report } from '@/routes/reports/center';
import { index as requests } from '@/routes/requests';
import { index as assets } from '@/routes/resources';

type Figure = {
    key: string;
    label: string;
    value: number;
    /** Asset-list filters for asset figures; a page key for work figures. */
    link: Record<string, string> | string | null;
};

type Breakdown = {
    key: string;
    title: string;
    rows: {
        label: string;
        value: number;
        link: Record<string, string> | null;
    }[];
};

type Props = {
    branch: string | null;
    canSeeAll: boolean;
    branches: { value: string; label: string }[];
    dashboard: {
        organization: Figure[];
        assignment: Figure[];
        status: Figure[];
        work: Figure[];
        breakdowns: Breakdown[];
    };
};

const WORK: Record<string, () => { url: string; method: 'get' }> = {
    requests: () => requests(),
    approvals: () => approvals(),
    handovers: () => handovers(),
    'policy-exceptions': () => policyExceptions(),
    maintenance: () => maintenance(),
    'reports/center/warranty_expiry': () => report('warranty_expiry'),
};

/**
 * The main account dashboard, or one branch's (ADR-0040 O5, brief §20).
 * Assignment and status are separate rows: an asset assigned to an office
 * may also be under repair. Every asset is counted once in each.
 */
export default function OrganizationDashboard({
    branch,
    canSeeAll,
    branches,
    dashboard: d,
}: Props) {
    const withBranch = (filters: Record<string, string>) =>
        branch ? { ...filters, branch } : filters;
    const assetLink = (link: Figure['link']) =>
        link !== null && typeof link === 'object'
            ? assets({ query: withBranch(link) })
            : undefined;
    const workLink = (link: Figure['link']) =>
        typeof link === 'string' && WORK[link] ? WORK[link]() : undefined;

    return (
        <>
            <Head title="Organization dashboard" />
            <PageHeader
                title={
                    branch
                        ? `${branches.find((b) => b.value === branch)?.label ?? 'Branch'} dashboard`
                        : 'Organization dashboard'
                }
                description="Assets by who holds them and by the state they are in, with the work waiting. Every figure opens the records behind it."
                actions={
                    branches.length > 1 ? (
                        <div className="w-64">
                            <SelectField
                                label="Branch"
                                value={branch ?? ''}
                                onChange={(value) =>
                                    router.get(
                                        dashboard({
                                            query: value
                                                ? { branch: value }
                                                : {},
                                        }).url,
                                    )
                                }
                                options={branches}
                                empty={
                                    canSeeAll
                                        ? 'Whole organization'
                                        : 'All my branches'
                                }
                            />
                        </div>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                <Row title="Organization">
                    {d.organization.map((f) => (
                        <StatCard
                            key={f.key}
                            label={f.label}
                            value={f.value}
                            icon={
                                f.key === 'staff'
                                    ? Users
                                    : f.key === 'assets'
                                      ? Boxes
                                      : Building2
                            }
                            accent="blue"
                            href={assetLink(f.link)}
                        />
                    ))}
                </Row>
                <Row
                    title="Assignment"
                    hint="Who or what holds the assets in use."
                >
                    {d.assignment.map((f) => (
                        <StatCard
                            key={f.key}
                            label={f.label}
                            value={f.value}
                            icon={PackageOpen}
                            accent={
                                f.key === 'unallocated' || f.key === 'store'
                                    ? 'slate'
                                    : 'emerald'
                            }
                            href={assetLink(f.link)}
                        />
                    ))}
                </Row>
                <Row
                    title="Status"
                    hint="The state they are in, whoever holds them."
                >
                    {d.status.map((f) => (
                        <StatCard
                            key={f.key}
                            label={f.label}
                            value={f.value}
                            icon={ShieldAlert}
                            accent={
                                f.value === 0
                                    ? 'slate'
                                    : ['lost', 'damaged'].includes(f.key)
                                      ? 'red'
                                      : 'amber'
                            }
                            href={assetLink(f.link)}
                        />
                    ))}
                </Row>
                <Row title="Waiting">
                    {d.work.map((f) => (
                        <StatCard
                            key={f.key}
                            label={f.label}
                            value={f.value}
                            icon={ClipboardList}
                            accent={f.value > 0 ? 'amber' : 'slate'}
                            href={workLink(f.link)}
                        />
                    ))}
                </Row>
                <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    {d.breakdowns
                        .filter((b) => b.rows.length > 0)
                        .map((b) => (
                            <Panel key={b.key}>
                                <PanelHeader title={b.title} />
                                <PanelBody className="p-0">
                                    <ul className="divide-y text-sm">
                                        {b.rows.map((r) => (
                                            <li
                                                key={r.label}
                                                className="flex items-center justify-between px-4 py-2"
                                            >
                                                {r.link ? (
                                                    <Link
                                                        href={
                                                            assets({
                                                                query: withBranch(
                                                                    r.link,
                                                                ),
                                                            }).url
                                                        }
                                                        className="hover:underline"
                                                    >
                                                        {r.label}
                                                    </Link>
                                                ) : (
                                                    <span>{r.label}</span>
                                                )}
                                                <span className="font-medium tabular-nums">
                                                    {r.value}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </PanelBody>
                            </Panel>
                        ))}
                </div>
            </div>
        </>
    );
}

function Row({
    title,
    hint,
    children,
}: {
    title: string;
    hint?: string;
    children: React.ReactNode;
}) {
    return (
        <section className="grid gap-2">
            <div>
                <h2 className="text-sm font-semibold">{title}</h2>
                {hint && (
                    <p className="text-xs text-muted-foreground">{hint}</p>
                )}
            </div>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
                {children}
            </div>
        </section>
    );
}
