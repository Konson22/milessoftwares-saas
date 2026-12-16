import { Head, Link, router } from '@inertiajs/react';
import { Panel, PanelHeader } from '@miles/ui/components/panel';
import { cn } from '@miles/ui/lib/utils';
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

type Href = { url: string; method: 'get' };

const WORK: Record<string, () => Href> = {
    requests: () => requests(),
    approvals: () => approvals(),
    handovers: () => handovers(),
    'policy-exceptions': () => policyExceptions(),
    maintenance: () => maintenance(),
    'reports/center/warranty_expiry': () => report('warranty_expiry'),
};

// Statuses that mean an asset is not where or how it should be.
const ALARMING = ['lost', 'damaged'];

/**
 * The organization's front page for administrators: the whole account, or
 * one branch (ADR-0040 O5, brief §20), on one screen. Assignment and status
 * are separate lists: an asset assigned to an office may also be under
 * repair. Every asset is counted once in each, and every figure opens the
 * records behind it.
 */
export default function OrganizationDashboard({
    branch,
    canSeeAll,
    branches,
    dashboard: d,
}: Props) {
    const withBranch = (filters: Record<string, string>) =>
        branch ? { ...filters, branch } : filters;
    const assetLink = (link: Figure['link']): Href | undefined =>
        link !== null && typeof link === 'object'
            ? assets({ query: withBranch(link) })
            : undefined;
    const workLink = (link: Figure['link']): Href | undefined =>
        typeof link === 'string' && WORK[link] ? WORK[link]() : undefined;
    const name = branch
        ? (branches.find((b) => b.value === branch)?.label ?? 'Branch')
        : 'Organization';
    const waiting = d.work.reduce((sum, f) => sum + f.value, 0);

    return (
        <>
            <Head title={`${name} overview`} />
            <PageHeader
                title={`${name} overview`}
                actions={
                    branches.length > 1 ? (
                        <div className="w-56">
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

            <div className="grid gap-3">
                <Panel aria-label="Organization in figures">
                    <dl className="grid grid-cols-2 gap-px bg-border sm:grid-cols-3 lg:grid-cols-5">
                        {d.organization.map((f) => (
                            <Tile
                                key={f.key}
                                figure={f}
                                href={assetLink(f.link)}
                            />
                        ))}
                    </dl>
                </Panel>

                <div className="grid gap-3 lg:grid-cols-3">
                    <Panel>
                        <PanelHeader
                            title="Who holds the assets"
                            description="Assets in use, each counted once."
                        />
                        <Rows
                            rows={d.assignment.map((f) => ({
                                ...f,
                                href: assetLink(f.link),
                                // "Of which in stores" is part of Unallocated.
                                nested: f.key === 'store',
                            }))}
                        />
                    </Panel>
                    <Panel>
                        <PanelHeader
                            title="Condition"
                            description="Whoever holds them."
                        />
                        <Rows
                            rows={d.status.map((f) => ({
                                ...f,
                                href: assetLink(f.link),
                                tone:
                                    f.value > 0 && ALARMING.includes(f.key)
                                        ? 'alarm'
                                        : undefined,
                            }))}
                        />
                    </Panel>
                    <Panel>
                        <PanelHeader
                            title="Waiting"
                            description={
                                waiting === 0
                                    ? 'Nothing is waiting.'
                                    : `${waiting} to look at.`
                            }
                        />
                        <Rows
                            rows={d.work.map((f) => ({
                                ...f,
                                href: workLink(f.link),
                                tone: f.value > 0 ? 'attention' : undefined,
                            }))}
                        />
                    </Panel>
                </div>

                {d.breakdowns.some((b) => b.rows.length > 0) && (
                    <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {d.breakdowns
                            .filter((b) => b.rows.length > 0)
                            .map((b) => (
                                <Panel key={b.key}>
                                    <PanelHeader title={b.title} />
                                    <Rows
                                        rows={b.rows.map((r) => ({
                                            key: r.label,
                                            label: r.label,
                                            value: r.value,
                                            href: r.link
                                                ? assets({
                                                      query: withBranch(r.link),
                                                  })
                                                : undefined,
                                        }))}
                                    />
                                </Panel>
                            ))}
                    </div>
                )}
            </div>
        </>
    );
}

/** One figure of the strip: label above, number below; a link when it has records. */
function Tile({ figure, href }: { figure: Figure; href?: Href }) {
    const body = (
        <>
            <dt className="text-xs text-muted-foreground">{figure.label}</dt>
            <dd className="mt-0.5 text-xl font-semibold tabular-nums">
                {figure.value}
            </dd>
        </>
    );

    return href ? (
        <Link
            href={href}
            className="block bg-card px-3 py-2 hover:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
        >
            {body}
        </Link>
    ) : (
        <div className="bg-card px-3 py-2">{body}</div>
    );
}

type Row = {
    key: string;
    label: string;
    value: number;
    href?: Href;
    nested?: boolean;
    tone?: 'alarm' | 'attention';
};

/** A label and its count per line; the whole line opens the records. */
function Rows({ rows }: { rows: Row[] }) {
    return (
        <ul className="divide-y text-sm">
            {rows.map((r) => {
                const content = (
                    <>
                        <span
                            className={cn(
                                'min-w-0 flex-1 truncate',
                                r.nested && 'pl-4 text-muted-foreground',
                            )}
                        >
                            {r.label}
                        </span>
                        <span
                            className={cn(
                                'tabular-nums',
                                r.value === 0
                                    ? 'text-muted-foreground'
                                    : 'font-semibold',
                                r.tone === 'alarm' && 'text-destructive',
                            )}
                        >
                            {r.value}
                        </span>
                    </>
                );
                const line = 'flex items-center gap-3 px-3 py-1.5';

                return (
                    <li
                        key={r.key}
                        className={cn(
                            r.tone === 'attention' &&
                                'border-l-2 border-l-primary',
                        )}
                    >
                        {r.href ? (
                            <Link
                                href={r.href}
                                className={cn(
                                    line,
                                    'hover:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                                )}
                            >
                                {content}
                            </Link>
                        ) : (
                            <div className={line}>{content}</div>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
