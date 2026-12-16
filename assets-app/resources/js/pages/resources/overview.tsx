import { Head, Link } from '@inertiajs/react';
import {
    ArrowLeftRight,
    BarChart3,
    Boxes,
    ClipboardCheck,
    Coins,
    Handshake,
    QrCode,
    ShieldAlert,
    UserX,
    Wrench,
} from 'lucide-react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Badge } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { RentalTiles } from '@/pages/reports/rentals';
import { show as exceptionShow } from '@/routes/exceptions';
import {
    index as maintenanceIndex,
    show as maintenanceShow,
} from '@/routes/maintenance';
import { index as rentalsIndex } from '@/routes/rentals';
import {
    costs,
    index as reports,
    rentals as rentalReport,
} from '@/routes/reports';
import {
    index as register,
    labels as labelsPage,
    show as resourceShow,
} from '@/routes/resources';
import { index as transfers } from '@/routes/transfers';
import { index as verifications } from '@/routes/verifications';

type Row = { id: string; label: string; location: string | null };

type Props = {
    totals: {
        assets: number;
        inService: number;
        outOfService: number;
        noCustodian: number;
    };
    byStage: Record<string, number>;
    byAvailability: Record<string, number>;
    byCondition: Record<string, number>;
    byCategory: { name: string; count: number }[];
    labels: {
        stage: Record<string, string>;
        availability: Record<string, string>;
        condition: Record<string, string>;
    };
    attention: {
        outOfService: (Row & { status: string; note: string | null })[];
        issues: {
            id: string;
            reference: string;
            title: string;
            severity: string;
            asset: string | null;
        }[];
        maintenanceOverdue: {
            id: string;
            reference: string;
            title: string;
            dueOn: string | null;
            asset: string | null;
        }[];
        documents: {
            id: string;
            name: string;
            resourceId: string;
            asset: string | null;
            expiresOn: string | null;
            expired: boolean;
        }[];
    };
    pending: {
        transfers: number;
        disposals: number;
        verifications: number;
        maintenance: number;
    };
    rentals: RentalTiles | null;
    reports: {
        assets: boolean;
        costs: boolean;
        rentals: boolean;
        labels: boolean;
    };
};

/** A breakdown as solid bars: one row per value, its count and share. */
function Breakdown({
    title,
    counts,
    labels,
    total,
}: {
    title: string;
    counts: Record<string, number>;
    labels: Record<string, string>;
    total: number;
}) {
    const rows = Object.keys(labels)
        .map((key) => ({ key, label: labels[key], n: counts[key] ?? 0 }))
        .filter((r) => r.n > 0);

    return (
        <Panel>
            <PanelHeader title={title} />
            <PanelBody className="grid gap-2 text-sm">
                {rows.length === 0 && (
                    <p className="text-muted-foreground">No assets yet.</p>
                )}
                {rows.map((r) => (
                    <div key={r.key} className="grid gap-1">
                        <div className="flex justify-between">
                            <span>{r.label}</span>
                            <span className="tabular-nums">{r.n}</span>
                        </div>
                        <div className="h-2 rounded bg-muted">
                            <div
                                className="h-2 rounded bg-primary"
                                style={{
                                    width: `${total > 0 ? Math.round((r.n / total) * 100) : 0}%`,
                                }}
                            />
                        </div>
                    </div>
                ))}
            </PanelBody>
        </Panel>
    );
}

function Attention({
    title,
    empty,
    children,
    count,
}: {
    title: string;
    empty: string;
    count: number;
    children: React.ReactNode;
}) {
    return (
        <Panel>
            <PanelHeader title={`${title} (${count})`} />
            <PanelBody className="grid gap-2 text-sm">
                {count === 0 ? (
                    <p className="text-muted-foreground">{empty}</p>
                ) : (
                    children
                )}
            </PanelBody>
        </Panel>
    );
}

/** The asset dashboard (ADR-0034 phase 4). */
export default function AssetOverview({
    totals,
    byStage,
    byAvailability,
    byCondition,
    byCategory,
    labels,
    attention,
    pending,
    rentals,
    reports: can,
}: Props) {
    const categoryLabels = Object.fromEntries(
        byCategory.map((c) => [c.name, c.name]),
    );
    const categoryCounts = Object.fromEntries(
        byCategory.map((c) => [c.name, c.count]),
    );

    return (
        <>
            <Head title="Asset dashboard" />
            <PageHeader
                title="Asset dashboard"
                description="The register at a glance and what needs attention now."
            />
            <div className="grid gap-6">
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <StatCard
                        label="Assets in service"
                        value={totals.inService}
                        hint={`${totals.assets} in the register`}
                        icon={Boxes}
                        accent="blue"
                        href={register()}
                    />
                    <StatCard
                        label="Out of service"
                        value={totals.outOfService}
                        hint="or under maintenance"
                        icon={ShieldAlert}
                        accent={totals.outOfService > 0 ? 'red' : 'emerald'}
                    />
                    <StatCard
                        label="Open maintenance"
                        value={pending.maintenance}
                        hint={`${attention.maintenanceOverdue.length} overdue shown below`}
                        icon={Wrench}
                        accent="amber"
                        href={maintenanceIndex()}
                    />
                    <StatCard
                        label="No custodian"
                        value={totals.noCustodian}
                        hint="nobody accountable today"
                        icon={UserX}
                        accent={totals.noCustodian > 0 ? 'amber' : 'slate'}
                    />
                </div>

                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <StatCard
                        label="Transfers waiting"
                        value={pending.transfers}
                        hint="approval or receipt"
                        icon={ArrowLeftRight}
                        accent="slate"
                        href={transfers()}
                    />
                    <StatCard
                        label="Open counts"
                        value={pending.verifications}
                        hint="verification counts"
                        icon={ClipboardCheck}
                        accent="slate"
                        href={verifications()}
                    />
                    <StatCard
                        label="Disposals waiting"
                        value={pending.disposals}
                        hint="approval or completion"
                        icon={Boxes}
                        accent="slate"
                        href={transfers()}
                    />
                    {rentals ? (
                        <StatCard
                            label="On hire"
                            value={rentals.hiredOut + rentals.hiredIn}
                            hint={`${rentals.overdue} overdue returns`}
                            icon={Handshake}
                            accent={rentals.overdue > 0 ? 'red' : 'slate'}
                            href={rentalsIndex({ query: { tab: 'on_hire' } })}
                        />
                    ) : (
                        <div />
                    )}
                </div>

                <div className="grid gap-6 lg:grid-cols-2 xl:grid-cols-4">
                    <Breakdown
                        title="By stage"
                        counts={byStage}
                        labels={labels.stage}
                        total={totals.assets}
                    />
                    <Breakdown
                        title="By availability"
                        counts={byAvailability}
                        labels={labels.availability}
                        total={totals.inService}
                    />
                    <Breakdown
                        title="By condition"
                        counts={byCondition}
                        labels={labels.condition}
                        total={totals.inService}
                    />
                    <Breakdown
                        title="By category"
                        counts={categoryCounts}
                        labels={categoryLabels}
                        total={totals.inService}
                    />
                </div>

                <div className="grid gap-6 lg:grid-cols-2">
                    <Attention
                        title="Out of service"
                        empty="Every asset in service can be used."
                        count={attention.outOfService.length}
                    >
                        {attention.outOfService.map((r) => (
                            <div key={r.id}>
                                <Link
                                    href={resourceShow(r.id)}
                                    className="font-medium hover:underline"
                                >
                                    {r.label}
                                </Link>{' '}
                                <Badge tone="danger">{r.status}</Badge>
                                <div className="text-xs text-muted-foreground">
                                    {[r.note, r.location]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </div>
                            </div>
                        ))}
                    </Attention>
                    <Attention
                        title="Serious open issues"
                        empty="No high or critical issue is open."
                        count={attention.issues.length}
                    >
                        {attention.issues.map((e) => (
                            <div key={e.id}>
                                <Link
                                    href={exceptionShow(e.id)}
                                    className="font-medium hover:underline"
                                >
                                    {e.reference}
                                </Link>{' '}
                                {e.title}{' '}
                                <Badge
                                    tone={
                                        e.severity === 'critical'
                                            ? 'danger'
                                            : 'warning'
                                    }
                                >
                                    {e.severity}
                                </Badge>
                                <div className="text-xs text-muted-foreground">
                                    {e.asset}
                                </div>
                            </div>
                        ))}
                    </Attention>
                    <Attention
                        title="Maintenance overdue"
                        empty="No maintenance is past its due date."
                        count={attention.maintenanceOverdue.length}
                    >
                        {attention.maintenanceOverdue.map((m) => (
                            <div key={m.id}>
                                <Link
                                    href={maintenanceShow(m.id)}
                                    className="font-medium hover:underline"
                                >
                                    {m.reference}
                                </Link>{' '}
                                {m.title}
                                <div className="text-xs text-muted-foreground">
                                    {m.asset} · due {m.dueOn}
                                </div>
                            </div>
                        ))}
                    </Attention>
                    <Attention
                        title="Documents expiring in 30 days"
                        empty="No document expires soon."
                        count={attention.documents.length}
                    >
                        {attention.documents.map((d) => (
                            <div key={d.id}>
                                <Link
                                    href={resourceShow(d.resourceId)}
                                    className="font-medium hover:underline"
                                >
                                    {d.asset}
                                </Link>{' '}
                                {d.name}{' '}
                                <Badge tone={d.expired ? 'danger' : 'warning'}>
                                    {d.expired ? 'Expired' : 'Expires'}{' '}
                                    {d.expiresOn}
                                </Badge>
                            </div>
                        ))}
                    </Attention>
                </div>

                <Panel>
                    <PanelHeader title="Asset reports" />
                    <PanelBody className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        {can.assets && (
                            <ReportLink
                                href={
                                    reports({ query: { view: 'assets' } }).url
                                }
                                icon={BarChart3}
                                title="Asset readings"
                                text="Entries, readings and fuel per asset"
                            />
                        )}
                        {can.costs && (
                            <ReportLink
                                href={costs().url}
                                icon={Coins}
                                title="Asset costs"
                                text="Purchase, maintenance and other, per currency"
                            />
                        )}
                        {can.rentals && (
                            <ReportLink
                                href={rentalReport().url}
                                icon={Handshake}
                                title="Rental report"
                                text="Days on hire, late returns, damage"
                            />
                        )}
                        <ReportLink
                            href={verifications().url}
                            icon={ClipboardCheck}
                            title="Verification counts"
                            text="Found, missing and damaged"
                        />
                        <ReportLink
                            href={transfers().url}
                            icon={ArrowLeftRight}
                            title="Transfers and disposals"
                            text="Who holds what, and what left"
                        />
                        {can.labels && (
                            <ReportLink
                                href={labelsPage().url}
                                icon={QrCode}
                                title="QR labels"
                                text="Print labels for scanning"
                            />
                        )}
                    </PanelBody>
                </Panel>
            </div>
        </>
    );
}

function ReportLink({
    href,
    icon: Icon,
    title,
    text,
}: {
    href: string;
    icon: React.ComponentType<{ className?: string }>;
    title: string;
    text: string;
}) {
    return (
        <Link
            href={href}
            className="flex items-start gap-3 rounded-md border p-3 hover:bg-muted"
        >
            <Icon className="mt-0.5 size-5 text-primary" />
            <span>
                <span className="block font-medium">{title}</span>
                <span className="block text-xs text-muted-foreground">
                    {text}
                </span>
            </span>
        </Link>
    );
}
