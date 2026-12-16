import { Head, Link, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import {
    Panel,
    PanelBody,
    PanelHeader,
    PanelToolbar,
} from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { SelectField, Status, TextField } from '@/components/fields';
import { formatDate, money } from '@/lib/procurement';
import { show as order } from '@/routes/orders';
import { exportEvents, exportMethod, index } from '@/routes/reports';

type SourcingFigures = {
    events: number;
    byMethod: {
        method: string;
        label: string;
        events: number;
        awarded: number;
        cancelled: number;
        averageOffers: number | null;
        belowMinimum: number;
        deviations: number;
    }[];
    late: { received: number; accepted: number };
    conflicts: { declared: number; events: number };
    cycleDays: { issuedToClosed: number | null; closedToAward: number | null };
    profiles: { name: string; events: number }[];
    suppliers: {
        active: number;
        complete: number;
        expired: number;
        missing: number;
        pending: number;
    };
    participation: {
        supplier: string;
        invited: number;
        offered: number;
        portal: number;
        awarded: number;
    }[];
};

type Props = {
    sourcing: SourcingFigures;
    by: string;
    from: string | null;
    to: string | null;
    currency: string;
    rows: {
        label: string;
        orders: number;
        committed: string;
        invoiced: string;
        paidExternally: string;
    }[];
    totals: {
        committedMinor: string;
        invoicedMinor: string;
        paidExternallyMinor: string;
        sentToFinanceMinor: string;
    };
    unpaidInvoices: {
        id: string;
        number: string;
        supplier: string;
        orderId: string;
        order: string;
        amount: string;
        currency: string;
        dueDate: string | null;
        matchStatus: string;
    }[];
};

const DIMENSIONS = [
    { value: 'supplier', label: 'Supplier' },
    { value: 'department', label: 'Department' },
    { value: 'method', label: 'Method' },
    { value: 'month', label: 'Month approved' },
];

export default function Reports({
    by,
    from,
    to,
    currency,
    rows,
    totals,
    unpaidInvoices,
    sourcing,
}: Props) {
    const [range, setRange] = useState({ from: from ?? '', to: to ?? '' });
    const go = (next: { by?: string; from?: string; to?: string }) =>
        router.get(
            index().url,
            {
                by: next.by ?? by,
                from: (next.from ?? range.from) || undefined,
                to: (next.to ?? range.to) || undefined,
            },
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title="Reports" />
            <PageHeader
                title="Reports"
                actions={
                    <>
                        <Button variant="outline" size="sm" asChild>
                            <a href={exportEvents().url}>
                                <Download /> Sourcing events (CSV)
                            </a>
                        </Button>
                        <Button variant="outline" size="sm" asChild>
                            <a href={exportMethod().url}>
                                <Download /> All orders (CSV)
                            </a>
                        </Button>
                    </>
                }
            />
            <div className="grid gap-6">
                <Panel>
                    <PanelBody>
                        <dl className="grid gap-4 sm:grid-cols-4">
                            {(
                                [
                                    ['Committed', totals.committedMinor],
                                    ['Invoiced', totals.invoicedMinor],
                                    [
                                        'Paid, recorded by hand (not verified)',
                                        totals.paidExternallyMinor,
                                    ],
                                    [
                                        'Sent to Finance',
                                        totals.sentToFinanceMinor,
                                    ],
                                ] as const
                            ).map(([label, value]) => (
                                <div key={label} className="grid gap-1">
                                    <dt className="text-xs text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd className="text-lg font-semibold tabular-nums">
                                        {money(value, currency)}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </PanelBody>
                </Panel>

                <Panel>
                    <PanelHeader
                        title="Spend"
                        description={`Approved orders not cancelled, in ${currency}.`}
                    />
                    <PanelToolbar className="flex flex-wrap items-end gap-4">
                        <SelectField
                            label="Group by"
                            value={by}
                            onChange={(v) => go({ by: v })}
                            options={DIMENSIONS}
                            className="w-48"
                        />
                        <TextField
                            label="Approved from"
                            type="date"
                            value={range.from}
                            onChange={(v) => setRange({ ...range, from: v })}
                        />
                        <TextField
                            label="to"
                            type="date"
                            value={range.to}
                            onChange={(v) => setRange({ ...range, to: v })}
                        />
                        <Button variant="outline" onClick={() => go({})}>
                            Apply
                        </Button>
                    </PanelToolbar>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {DIMENSIONS.find((d) => d.value === by)
                                        ?.label ?? by}
                                </TableHead>
                                <TableHead className="text-right">
                                    Orders
                                </TableHead>
                                <TableHead className="text-right">
                                    Committed
                                </TableHead>
                                <TableHead className="text-right">
                                    Invoiced
                                </TableHead>
                                <TableHead className="text-right">
                                    Paid (by hand)
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="text-muted-foreground"
                                    >
                                        No approved orders in this range.
                                    </TableCell>
                                </TableRow>
                            )}
                            {rows.map((row) => (
                                <TableRow key={row.label}>
                                    <TableCell>{row.label}</TableCell>
                                    <TableCell className="text-right">
                                        {row.orders}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {money(row.committed, currency)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {money(row.invoiced, currency)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {money(row.paidExternally, currency)}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Panel>

                <Panel>
                    <PanelHeader
                        title="Unpaid supplier invoices"
                        description="Not sent to Finance and not marked paid."
                    />
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Invoice</TableHead>
                                <TableHead>Order</TableHead>
                                <TableHead>Due</TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                                <TableHead>Match</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {unpaidInvoices.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="text-muted-foreground"
                                    >
                                        None.
                                    </TableCell>
                                </TableRow>
                            )}
                            {unpaidInvoices.map((inv) => (
                                <TableRow key={inv.id}>
                                    <TableCell>
                                        {inv.number}
                                        <span className="block text-xs text-muted-foreground">
                                            {inv.supplier}
                                        </span>
                                    </TableCell>
                                    <TableCell>
                                        <Link
                                            href={order(inv.orderId)}
                                            className="hover:underline"
                                        >
                                            {inv.order}
                                        </Link>
                                    </TableCell>
                                    <TableCell>
                                        {formatDate(inv.dueDate)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {money(inv.amount, inv.currency)}
                                    </TableCell>
                                    <TableCell>
                                        <Status value={inv.matchStatus} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Panel>
                <SourcingPanel figures={sourcing} />
            </div>
        </>
    );
}

const days = (value: number | null) =>
    value === null ? '—' : `${value} day${value === 1 ? '' : 's'}`;

/**
 * ADR-0041: how competitive sourcing was and how well the rules were kept,
 * for events created in the chosen period. Counts only, no bid prices.
 */
function SourcingPanel({ figures }: { figures: SourcingFigures }) {
    const s = figures.suppliers;

    return (
        <Panel>
            <PanelHeader
                title="Sourcing and compliance"
                description={`${figures.events} sourcing event${figures.events === 1 ? '' : 's'} created in the period.`}
            />
            {figures.byMethod.length > 0 && (
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Method</TableHead>
                            <TableHead className="text-right">Events</TableHead>
                            <TableHead className="text-right">
                                Awarded
                            </TableHead>
                            <TableHead className="text-right">
                                Cancelled
                            </TableHead>
                            <TableHead className="text-right">
                                Eligible offers per award
                            </TableHead>
                            <TableHead className="text-right">
                                Awarded with fewer offers than expected
                            </TableHead>
                            <TableHead className="text-right">
                                Expected choice set aside
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {figures.byMethod.map((m) => (
                            <TableRow key={m.method}>
                                <TableCell>{m.label}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {m.events}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {m.awarded}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {m.cancelled}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {m.averageOffers ?? '—'}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {m.belowMinimum}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {m.deviations}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            )}
            <PanelBody>
                <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <dt className="text-muted-foreground">
                            Late offers (accepted by exception)
                        </dt>
                        <dd className="tabular-nums">
                            {figures.late.received} ({figures.late.accepted})
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            Conflicts of interest declared
                        </dt>
                        <dd className="tabular-nums">
                            {figures.conflicts.declared} in{' '}
                            {figures.conflicts.events} event
                            {figures.conflicts.events === 1 ? '' : 's'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            Open for offers, on average
                        </dt>
                        <dd>{days(figures.cycleDays.issuedToClosed)}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            Closing to approved award, on average
                        </dt>
                        <dd>{days(figures.cycleDays.closedToAward)}</dd>
                    </div>
                    <div className="sm:col-span-2">
                        <dt className="text-muted-foreground">
                            Active suppliers' required documents (now)
                        </dt>
                        <dd className="tabular-nums">
                            {s.complete} of {s.active} complete · {s.expired}{' '}
                            expired · {s.missing} missing or rejected ·{' '}
                            {s.pending} waiting for verification
                        </dd>
                    </div>
                    <div className="sm:col-span-2">
                        <dt className="text-muted-foreground">
                            Events following a policy profile
                        </dt>
                        <dd>
                            {figures.profiles.length === 0
                                ? 'None'
                                : figures.profiles
                                      .map((p) => `${p.name}: ${p.events}`)
                                      .join(' · ')}
                        </dd>
                    </div>
                </dl>
                {figures.participation.length > 0 && (
                    <table className="mt-6 w-full text-sm">
                        <caption className="mb-2 text-left text-muted-foreground">
                            Supplier participation (most invited)
                        </caption>
                        <thead>
                            <tr className="border-b text-left text-muted-foreground">
                                <th className="py-1 font-normal">Supplier</th>
                                <th className="py-1 text-right font-normal">
                                    Invited
                                </th>
                                <th className="py-1 text-right font-normal">
                                    Offered
                                </th>
                                <th className="py-1 text-right font-normal">
                                    Through the portal
                                </th>
                                <th className="py-1 text-right font-normal">
                                    Awarded
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {figures.participation.map((p) => (
                                <tr key={p.supplier} className="border-b">
                                    <td className="py-1">{p.supplier}</td>
                                    <td className="py-1 text-right tabular-nums">
                                        {p.invited}
                                    </td>
                                    <td className="py-1 text-right tabular-nums">
                                        {p.offered}
                                    </td>
                                    <td className="py-1 text-right tabular-nums">
                                        {p.portal}
                                    </td>
                                    <td className="py-1 text-right tabular-nums">
                                        {p.awarded}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </PanelBody>
        </Panel>
    );
}
