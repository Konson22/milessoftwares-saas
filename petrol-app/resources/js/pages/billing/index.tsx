import { Head, Link, router } from '@inertiajs/react';
import { FileText, Plus, Search } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Select } from '@/components/field';
import { formatMoney } from '@/lib/money';
import { show } from '@/routes/billing';
import { create as createInvoice, index as invoices } from '@/routes/invoices';
import {
    create as createQuotation,
    index as quotations,
} from '@/routes/quotations';
import {
    DocumentStatus,
    Pager,
    type BillingRow,
    type Paginated,
    STATUSES,
    shortDate,
} from './shared';

type Props = {
    type: 'quotation' | 'invoice';
    filters: { status: string; q: string };
    documents: Paginated<BillingRow>;
    totals:
        | { currency: string; outstandingMinor: number; overdueMinor: number }[]
        | null;
    canManage: boolean;
};

export default function BillingIndex({
    type,
    filters,
    documents,
    totals,
    canManage,
}: Props) {
    const isInvoice = type === 'invoice';
    const list = isInvoice ? invoices : quotations;
    const [q, setQ] = useState(filters.q);

    const go = (change: Partial<Props['filters']>) => {
        const query = { ...filters, ...change };
        router.get(
            list.url(),
            Object.fromEntries(
                Object.entries(query).filter(([, value]) => value !== ''),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const search = (event: FormEvent) => {
        event.preventDefault();
        go({ q });
    };

    return (
        <>
            <Head title={isInvoice ? 'Invoices' : 'Quotations'} />
            <PageHeader
                title={isInvoice ? 'Invoices' : 'Quotations'}
                description={
                    isInvoice
                        ? 'Bills to customers. An issued invoice is on the customer’s account until it is paid; every payment gets a receipt.'
                        : 'Price offers to customers. A quotation changes no balance; when the customer accepts, turn it into an invoice.'
                }
                actions={
                    canManage ? (
                        <Button asChild>
                            <Link
                                href={
                                    isInvoice
                                        ? createInvoice()
                                        : createQuotation()
                                }
                            >
                                <Plus className="size-4" aria-hidden />
                                {isInvoice ? 'New invoice' : 'New quotation'}
                            </Link>
                        </Button>
                    ) : undefined
                }
            />

            {totals && totals.length > 0 && (
                <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {totals.map((row) => (
                        <div key={row.currency} className="border bg-card p-3">
                            <p className="text-xs text-muted-foreground">
                                Outstanding ({row.currency})
                            </p>
                            <p className="text-lg font-semibold tabular-nums">
                                {formatMoney(
                                    row.outstandingMinor,
                                    row.currency,
                                )}
                            </p>
                            {row.overdueMinor > 0 && (
                                <p className="text-xs text-red-700">
                                    {formatMoney(
                                        row.overdueMinor,
                                        row.currency,
                                    )}{' '}
                                    overdue
                                </p>
                            )}
                        </div>
                    ))}
                </div>
            )}

            <div className="mb-4 flex flex-wrap items-center gap-2 border bg-card p-2">
                <form onSubmit={search} className="flex flex-1 gap-2">
                    <Input
                        value={q}
                        onChange={(event) => setQ(event.target.value)}
                        placeholder="Number or customer"
                        className="max-w-xs"
                        aria-label="Search"
                    />
                    <Button type="submit" variant="outline" size="sm">
                        <Search className="size-4" aria-hidden />
                        Search
                    </Button>
                </form>
                <Select
                    aria-label="Status"
                    className="w-44"
                    value={filters.status}
                    onChange={(event) => go({ status: event.target.value })}
                    placeholder="All statuses"
                    options={STATUSES[type].map((status) => ({
                        value: status,
                        label: status.replace('_', ' '),
                    }))}
                />
            </div>

            <Panel>
                <PanelBody className="p-0">
                    {documents.data.length === 0 ? (
                        <div className="flex flex-col items-center gap-2 p-10 text-center text-sm text-muted-foreground">
                            <FileText className="size-8" aria-hidden />
                            {filters.q || filters.status
                                ? 'Nothing matches.'
                                : isInvoice
                                  ? 'No invoices yet.'
                                  : 'No quotations yet.'}
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="border-b bg-muted text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-medium">
                                            Number
                                        </th>
                                        <th className="px-3 py-2 text-left font-medium">
                                            Customer
                                        </th>
                                        <th className="px-3 py-2 text-left font-medium">
                                            Date
                                        </th>
                                        {isInvoice && (
                                            <th className="px-3 py-2 text-left font-medium">
                                                Due
                                            </th>
                                        )}
                                        <th className="px-3 py-2 text-left font-medium">
                                            Status
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            Total
                                        </th>
                                        {isInvoice && (
                                            <th className="px-3 py-2 text-right font-medium">
                                                Balance
                                            </th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody>
                                    {documents.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="border-b last:border-0 hover:bg-muted"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                <Link
                                                    href={show(row.id)}
                                                    className="underline-offset-2 hover:underline"
                                                >
                                                    {row.number}
                                                </Link>
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.customerName}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {shortDate(row.issueDate)}
                                            </td>
                                            {isInvoice && (
                                                <td
                                                    className={
                                                        row.overdue
                                                            ? 'px-3 py-2 whitespace-nowrap text-red-700'
                                                            : 'px-3 py-2 whitespace-nowrap'
                                                    }
                                                >
                                                    {row.dueDate
                                                        ? shortDate(row.dueDate)
                                                        : '—'}
                                                </td>
                                            )}
                                            <td className="px-3 py-2">
                                                <DocumentStatus
                                                    status={row.status}
                                                    overdue={row.overdue}
                                                />
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatMoney(
                                                    row.totalMinor,
                                                    row.currency,
                                                )}
                                            </td>
                                            {isInvoice && (
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {row.balanceMinor > 0
                                                        ? formatMoney(
                                                              row.balanceMinor,
                                                              row.currency,
                                                          )
                                                        : '—'}
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </PanelBody>
            </Panel>
            <Pager page={documents} />
        </>
    );
}
