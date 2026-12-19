import { Head, Link } from '@inertiajs/react';
import { NotebookPen } from 'lucide-react';
import { Amount } from '@/components/amount';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import { PeriodFilter } from '@/components/period-filter';
import { SearchField } from '@miles/ui/components/search-field';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { useCan } from '@/lib/access';
import { sourceLabel, sourceTypeLabel } from '@/lib/format';
import { create, index, show } from '@/routes/journals';

type Journal = {
    id: string;
    number: string;
    date: string;
    memo: string;
    source: string;
    sourceType: string;
    sourceReference: string | null;
    totalMinor: number;
    reversed: boolean;
    reversal: boolean;
};

const columns: DataTableColumn<Journal>[] = [
    {
        accessorKey: 'number',
        header: 'Journal',
        cell: ({ row }) => (
            <Link
                href={show(row.original.id)}
                className="font-mono text-xs text-primary hover:underline"
            >
                {row.original.number}
            </Link>
        ),
    },
    {
        accessorKey: 'date',
        header: 'Date',
        cell: ({ row }) => (
            <span className="tabular-nums">{row.original.date}</span>
        ),
    },
    {
        accessorKey: 'memo',
        header: 'Memo',
        enableSorting: false,
        cell: ({ row }) => (
            <div className="max-w-96">
                <span className="block truncate">{row.original.memo}</span>
                {row.original.sourceReference && (
                    <span className="block text-xs text-muted-foreground">
                        {row.original.sourceReference}
                    </span>
                )}
            </div>
        ),
    },
    {
        accessorKey: 'sourceType',
        header: 'Kind',
        cell: ({ row }) => (
            <span className="space-x-1">
                <span className="text-sm">
                    {sourceTypeLabel(row.original.sourceType)}
                </span>
                {row.original.reversed && (
                    <StatusBadge tone="warning">Reversed</StatusBadge>
                )}
            </span>
        ),
    },
    {
        accessorKey: 'source',
        header: 'From',
        cell: ({ row }) => (
            <StatusBadge
                tone={row.original.source === 'finance' ? 'neutral' : 'info'}
            >
                {sourceLabel(row.original.source)}
            </StatusBadge>
        ),
    },
    {
        accessorKey: 'totalMinor',
        header: 'Amount',
        meta: { align: 'right' },
        cell: ({ row }) => <Amount minor={row.original.totalMinor} />,
    },
];

type Props = {
    from: string;
    to: string;
    search: string;
    journals: {
        id: string;
        number: string;
        date: string;
        memo: string;
        source: string;
        sourceType: string;
        sourceReference: string | null;
        totalMinor: number;
        reversed: boolean;
        reversal: boolean;
    }[];
};

/**
 * Everything posted in a period, newest first.
 */
export default function Journals({ from, to, search, journals }: Props) {
    const can = useCan();

    return (
        <>
            <Head title="Journals" />
            <PageHeader
                title="Journals"
                description="Every entry in the books. Entries from products are posted automatically."
                actions={
                    (can('finance.journals.post') ||
                        can('finance.journals.prepare')) && (
                        <Button asChild>
                            <Link href={create()}>
                                <NotebookPen className="size-4" aria-hidden />
                                New journal
                            </Link>
                        </Button>
                    )
                }
            />

            <Panel>
                <PanelToolbar>
                    <PeriodFilter form={index.form()} from={from} to={to}>
                        <SearchField
                            name="search"
                            defaultValue={search}
                            placeholder="Number, memo or reference"
                            aria-label="Search journals"
                            className="w-64"
                        />
                    </PeriodFilter>
                </PanelToolbar>
                <DataTable
                    columns={columns}
                    data={journals}
                    empty="No journals in this period."
                    getRowId={(journal) => journal.id}
                />
            </Panel>
        </>
    );
}
