import { Head, Link } from '@inertiajs/react';
import { Inbox } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Badge } from '@/components/fields';
import { PageHeader } from '@/components/page-header';

type Row = {
    type: string;
    typeLabel: string;
    id: string;
    reference: string;
    title: string;
    requestedBy: string | null;
    since: string | null;
    due: string | null;
    overdue: boolean;
    step: string | null;
    waitingFor: string | null;
    approvedBy: string[];
    mine: boolean;
    url: string;
};

type Props = {
    rows: Row[];
    counts: { mine: number; overdue: number; all: number };
};

/**
 * The approvals inbox (ADR-0039 D2, brief §11): every request waiting for
 * a decision, from every workflow. Decisions are taken on the record.
 */
export default function ApprovalsInbox({ rows, counts }: Props) {
    const [tab, setTab] = useState<'mine' | 'overdue' | 'all'>(
        counts.mine > 0 ? 'mine' : 'all',
    );
    const shown = rows.filter((r) =>
        tab === 'mine' ? r.mine : tab === 'overdue' ? r.overdue : true,
    );

    return (
        <>
            <Head title="Approvals" />
            <PageHeader
                title="Approvals"
                description="Requests, transfers, policy exceptions, maintenance, disposals, verification findings and returns waiting for a decision. Open one to decide it."
            />
            <nav className="mb-5 flex flex-wrap gap-6 border-b" role="tablist">
                {(
                    [
                        ['mine', `For me to decide (${counts.mine})`],
                        ['overdue', `Overdue (${counts.overdue})`],
                        ['all', `All pending (${counts.all})`],
                    ] as const
                ).map(([key, label]) => (
                    <button
                        key={key}
                        type="button"
                        role="tab"
                        aria-selected={tab === key}
                        onClick={() => setTab(key)}
                        className={`-mb-px border-b-2 px-1 pb-2.5 text-sm font-medium ${
                            tab === key
                                ? 'border-primary text-primary'
                                : 'border-transparent text-muted-foreground hover:text-foreground'
                        }`}
                    >
                        {label}
                    </button>
                ))}
            </nav>
            <Panel>
                {shown.length === 0 ? (
                    <PanelBody>
                        <EmptyState icon={Inbox} title="Nothing waiting here" />
                    </PanelBody>
                ) : (
                    <ul className="divide-y">
                        {shown.map((r) => (
                            <li
                                key={`${r.type}:${r.id}`}
                                className="flex flex-wrap items-center gap-3 px-4 py-3 text-sm"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Badge tone="info">{r.typeLabel}</Badge>
                                        <Link
                                            href={r.url}
                                            className="font-medium underline-offset-2 hover:underline"
                                        >
                                            {r.reference} · {r.title}
                                        </Link>
                                    </div>
                                    <div className="text-muted-foreground">
                                        {r.requestedBy && (
                                            <>by {r.requestedBy} · </>
                                        )}
                                        {r.since &&
                                            new Date(
                                                r.since,
                                            ).toLocaleDateString()}
                                        {r.step && <> · {r.step}</>}
                                        {r.approvedBy.length > 0 && (
                                            <>
                                                {' '}
                                                · approved by{' '}
                                                {r.approvedBy.join(', ')}
                                            </>
                                        )}
                                        {r.waitingFor && (
                                            <> · waiting for {r.waitingFor}</>
                                        )}
                                    </div>
                                </div>
                                {r.overdue ? (
                                    <Badge tone="danger">
                                        Overdue since {r.due}
                                    </Badge>
                                ) : (
                                    r.due && <Badge>Due {r.due}</Badge>
                                )}
                                {r.mine && (
                                    <Badge tone="warning">
                                        Yours to decide
                                    </Badge>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
        </>
    );
}
