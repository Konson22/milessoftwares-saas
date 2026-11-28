import { ArrowLeftRight } from 'lucide-react';
import { Head } from '@inertiajs/react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import type { TransferRow } from '@/components/accountability';
import { TransferTable } from '@/components/accountability';
import { Pagination } from '@/components/entries-table';
import { PageHeader } from '@/components/page-header';
import { Tabs } from '@/components/work';
import type { Paginated } from '@/lib/logbook';
import { index } from '@/routes/transfers';

type Props = {
    tab: string;
    counts: Record<string, number>;
    transfers: Paginated<TransferRow>;
    conditions: Record<string, string>;
};

const TABS = [
    { value: 'open', label: 'In progress' },
    { value: 'to_approve', label: 'To approve' },
    { value: 'to_receive', label: 'To receive' },
    { value: 'done', label: 'Done' },
    { value: 'any', label: 'All' },
];

/** Asset transfers (ADR-0034 phase 3). Requested from an asset's page. */
export default function TransfersIndex({
    tab,
    counts,
    transfers,
    conditions,
}: Props) {
    return (
        <>
            <Head title="Transfers" />
            <PageHeader
                title="Transfers"
                description="Assets moving to another custodian or place. Ask for one from the asset's Transfers tab."
            />
            <Tabs
                items={TABS.map((t) => ({
                    label:
                        counts[t.value] !== undefined
                            ? `${t.label} (${counts[t.value]})`
                            : t.label,
                    href: index({ query: { tab: t.value } }).url,
                    active: tab === t.value,
                }))}
            />
            <Panel>
                {transfers.data.length === 0 ? (
                    <PanelBody>
                        <EmptyState
                            icon={ArrowLeftRight}
                            title="No transfers here"
                        >
                            Transfers show here once requested.
                        </EmptyState>
                    </PanelBody>
                ) : (
                    <TransferTable
                        rows={transfers.data}
                        conditions={conditions}
                    />
                )}
                <Pagination page={transfers} />
            </Panel>
        </>
    );
}
