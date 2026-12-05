import { Head, Link, router } from '@inertiajs/react';
import { ReceiptText, Search } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { formatMoney } from '@/lib/money';
import { show } from '@/routes/billing';
import { show as customerPage } from '@/routes/customers';
import { index, pdf, print } from '@/routes/payment-receipts';
import {
    methodLabel,
    Pager,
    shortDate,
    type Paginated,
    type ReceiptRow,
} from './shared';

export default function Receipts({
    filters,
    receipts,
}: {
    filters: { q: string };
    receipts: Paginated<ReceiptRow>;
}) {
    const [q, setQ] = useState(filters.q);
    const search = (event: FormEvent) => {
        event.preventDefault();
        router.get(index.url(), q ? { q } : {}, {
            preserveState: true,
            replace: true,
        });
    };

    return (
        <>
            <Head title="Receipts" />
            <PageHeader title="Receipts" />
            <p className="mb-3 text-sm text-muted-foreground">
                Every customer payment at this station, on an invoice or on
                account. Print or download any receipt again.
            </p>
            <form
                onSubmit={search}
                className="mb-4 flex gap-2 border bg-card p-2"
            >
                <Input
                    value={q}
                    onChange={(event) => setQ(event.target.value)}
                    placeholder="Receipt number or customer"
                    className="max-w-xs"
                    aria-label="Search"
                />
                <Button type="submit" variant="outline" size="sm">
                    <Search className="size-4" aria-hidden />
                    Search
                </Button>
            </form>
            <Panel>
                <PanelBody className="p-0">
                    {receipts.data.length === 0 ? (
                        <div className="flex flex-col items-center gap-2 p-10 text-sm text-muted-foreground">
                            <ReceiptText className="size-8" aria-hidden />
                            {filters.q
                                ? 'Nothing matches.'
                                : 'No payments yet.'}
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="border-b bg-muted text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-medium">
                                            Receipt
                                        </th>
                                        <th className="px-3 py-2 text-left font-medium">
                                            Date
                                        </th>
                                        <th className="px-3 py-2 text-left font-medium">
                                            Customer
                                        </th>
                                        <th className="px-3 py-2 text-left font-medium">
                                            For
                                        </th>
                                        <th className="px-3 py-2 text-left font-medium">
                                            Method
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            Amount
                                        </th>
                                        <th className="px-3 py-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {receipts.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="border-b last:border-0 hover:bg-muted"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {row.number ?? '—'}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {shortDate(row.at)}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Link
                                                    href={customerPage(
                                                        row.customerId,
                                                    )}
                                                    className="underline-offset-2 hover:underline"
                                                >
                                                    {row.customerName}
                                                </Link>
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.invoice ? (
                                                    <Link
                                                        href={show(
                                                            row.invoice.id,
                                                        )}
                                                        className="underline"
                                                    >
                                                        {row.invoice.number}
                                                    </Link>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        On account
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 capitalize">
                                                {methodLabel(row.method)}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatMoney(
                                                    row.amountMinor,
                                                    row.currency,
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right whitespace-nowrap">
                                                <a
                                                    href={print.url(row.id)}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="mr-3 underline"
                                                >
                                                    Print
                                                </a>
                                                <a
                                                    href={pdf.url(row.id)}
                                                    className="underline"
                                                >
                                                    PDF
                                                </a>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </PanelBody>
            </Panel>
            <Pager page={receipts} />
        </>
    );
}
