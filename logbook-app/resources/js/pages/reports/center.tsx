import { Head, Link } from '@inertiajs/react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { PageHeader } from '@/components/page-header';
import * as center from '@/routes/reports/center';

type Props = {
    groups: Record<string, { key: string; title: string }[]>;
    links: { group: string; title: string; url: string }[];
    canExport: boolean;
};

const ORDER = [
    'Asset reports',
    'Custody and allocation',
    'Movement',
    'Movement reports',
    'Maintenance',
    'Verification',
    'Governance',
    'Governance reports',
];

/**
 * The reporting centre (ADR-0039 D3, brief §25): every report in one
 * place, grouped as the RFP lists them. Each opens as a filtered table
 * that prints and exports to CSV, Excel and PDF.
 */
export default function ReportCenter({ groups, links, canExport }: Props) {
    const names = Array.from(
        new Set([
            ...ORDER,
            ...Object.keys(groups),
            ...links.map((l) => l.group),
        ]),
    ).filter(
        (g) => (groups[g]?.length ?? 0) > 0 || links.some((l) => l.group === g),
    );

    return (
        <>
            <Head title="Reporting centre" />
            <PageHeader
                title="Reporting centre"
                description={
                    canExport
                        ? 'Every report shows only what your branch reaches. Exports (CSV, Excel, PDF) are recorded in the audit trail.'
                        : 'Every report shows only what your branch reaches.'
                }
            />
            <div className="grid gap-4 md:grid-cols-2">
                {names.map((group) => (
                    <Panel key={group}>
                        <PanelHeader title={group} />
                        <PanelBody>
                            <ul className="grid gap-1.5 text-sm">
                                {links
                                    .filter((l) => l.group === group)
                                    .map((l) => (
                                        <li key={l.url}>
                                            <Link
                                                href={l.url}
                                                className="underline-offset-2 hover:underline"
                                            >
                                                {l.title}
                                            </Link>
                                        </li>
                                    ))}
                                {(groups[group] ?? []).map((r) => (
                                    <li key={r.key}>
                                        <Link
                                            href={center.show(r.key).url}
                                            className="underline-offset-2 hover:underline"
                                        >
                                            {r.title}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </PanelBody>
                    </Panel>
                ))}
            </div>
        </>
    );
}
