import {
    createPaginatedRowModel,
    createSortedRowModel,
    FlexRender,
    rowPaginationFeature,
    rowSortingFeature,
    sortFn_alphanumeric,
    tableFeatures,
    useTable,
} from '@tanstack/react-table';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';
import { ArrowDown, ArrowUp, ChevronsUpDown } from 'lucide-react';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Button } from '@miles/ui/components/ui/button';

const features = tableFeatures({
    rowSortingFeature,
    rowPaginationFeature,
    sortedRowModel: createSortedRowModel(),
    paginatedRowModel: createPaginatedRowModel(),
    sortFns: { alphanumeric: sortFn_alphanumeric },
    columnMeta: {} as { align?: 'right' },
});

export type DataTableFeatures = typeof features;
export type DataTableColumn<T extends Record<string, unknown>> = ColumnDef<
    DataTableFeatures,
    T
>;

/**
 * A Finance table with click-to-sort headers and paging, on the shared table
 * markup. Sorting and paging are in the browser, so use it for lists the
 * page already holds in full; searches and period filters stay with the page.
 */
export function DataTable<T extends Record<string, unknown>>({
    columns,
    data,
    empty,
    pageSize = 25,
    getRowId,
    rowOverride,
}: {
    columns: DataTableColumn<T>[];
    data: T[];
    empty: string;
    pageSize?: number;
    getRowId?: (row: T) => string;
    /** A node that takes a row's place across all columns, e.g. an edit form. */
    rowOverride?: (item: T) => ReactNode | null;
}) {
    const table = useTable({
        features,
        columns,
        data,
        getRowId,
        initialState: { pagination: { pageIndex: 0, pageSize } },
    });
    const rows = table.getRowModel().rows;
    const pages = table.getPageCount();
    const page = table.store.state.pagination.pageIndex;

    return (
        <>
            <Table>
                <TableHeader>
                    {table.getHeaderGroups().map((group) => (
                        <TableRow key={group.id}>
                            {group.headers.map((header) => {
                                const sorted = header.column.getIsSorted();
                                const right =
                                    header.column.columnDef.meta?.align ===
                                    'right';

                                return (
                                    <TableHead
                                        key={header.id}
                                        className={right ? 'text-right' : ''}
                                        aria-sort={
                                            sorted === 'asc'
                                                ? 'ascending'
                                                : sorted === 'desc'
                                                  ? 'descending'
                                                  : undefined
                                        }
                                    >
                                        {header.column.getCanSort() ? (
                                            <button
                                                type="button"
                                                onClick={header.column.getToggleSortingHandler()}
                                                className={`group inline-flex items-center gap-1 ${right ? 'flex-row-reverse' : ''} hover:text-foreground ${sorted ? 'text-foreground' : ''}`}
                                            >
                                                <FlexRender header={header} />
                                                {sorted === 'asc' ? (
                                                    <ArrowUp
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                ) : sorted === 'desc' ? (
                                                    <ArrowDown
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                ) : (
                                                    <ChevronsUpDown
                                                        className="size-3.5 opacity-0 group-hover:opacity-100"
                                                        aria-hidden
                                                    />
                                                )}
                                            </button>
                                        ) : (
                                            <FlexRender header={header} />
                                        )}
                                    </TableHead>
                                );
                            })}
                        </TableRow>
                    ))}
                </TableHeader>
                <TableBody>
                    {rows.length === 0 && (
                        <TableEmpty colSpan={columns.length}>
                            {empty}
                        </TableEmpty>
                    )}
                    {rows.map((row) => {
                        const override = rowOverride?.(row.original);

                        if (override) {
                            return (
                                <TableRow
                                    key={row.id}
                                    className="hover:bg-transparent"
                                >
                                    <TableCell
                                        colSpan={columns.length}
                                        className="bg-muted p-4"
                                    >
                                        {override}
                                    </TableCell>
                                </TableRow>
                            );
                        }

                        return (
                            <TableRow key={row.id}>
                                {row.getAllCells().map((cell) => (
                                    <TableCell
                                        key={cell.id}
                                        className={
                                            cell.column.columnDef.meta
                                                ?.align === 'right'
                                                ? 'text-right'
                                                : ''
                                        }
                                    >
                                        <FlexRender cell={cell} />
                                    </TableCell>
                                ))}
                            </TableRow>
                        );
                    })}
                </TableBody>
            </Table>
            {pages > 1 && (
                <div className="flex items-center justify-between gap-3 border-t px-4 py-2.5 text-sm text-muted-foreground">
                    <span className="tabular-nums">
                        {data.length} rows · page {page + 1} of {pages}
                    </span>
                    <div className="flex gap-2">
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => table.previousPage()}
                            disabled={!table.getCanPreviousPage()}
                        >
                            Previous
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => table.nextPage()}
                            disabled={!table.getCanNextPage()}
                        >
                            Next
                        </Button>
                    </div>
                </div>
            )}
        </>
    );
}
