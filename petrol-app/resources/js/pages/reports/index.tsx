import { Form, Head, Link } from '@inertiajs/react';
import {
    Droplets,
    Fuel,
    Printer,
    Receipt,
    TrendingDown,
    TrendingUp,
    Wallet,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { PageHeader } from '@/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@/components/stat-card';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { AttendantCashTable } from '@/components/attendant-cash-table';
import { BranchCosts } from '@/components/branch-costs';
import type { BranchCostsData } from '@/components/branch-costs';
import { useMoney } from '@/lib/use-money';
import { index } from '@/routes/reports';
import { show as showShift } from '@/routes/shifts';
import {
    Empty,
    gradeColors,
    SalesTrend,
    SegmentedBar,
    shortDate,
    type Day,
} from '../overview/charts';

type Line = {
    totalMinor: number;
    litres: string;
    count: number;
    marginMinor: number;
};

type Period = {
    sales: { count: number; total_minor: number; milli: number };
    litres: string;
    costMinor: number;
    expensesMinor: number;
    staffPayMinor: number;
    costs: BranchCostsData;
    profitMinor: number;
    days: Day[];
    products: (Line & { name: string })[];
    nozzles: (Line & { code: string; product: string })[];
    attendants: (Line & { id: string; name: string })[];
    payments: { kind: string; totalMinor: number }[];
    attendantCash: Parameters<typeof AttendantCashTable>[0]['rows'];
    receipts: {
        id: string;
        number: string;
        date: string;
        supplier: string | null;
        tank: string | null;
        product: string | null;
        status: string;
        declared: string;
        measured: string;
        discrepancy: string;
        totalMinor: number;
    }[];
    shifts: {
        id: string;
        number: string;
        date: string;
        expectedMinor: number | null;
        differenceMinor: number | null;
    }[];
    tanks: {
        code: string;
        product: string;
        quantity: string;
        capacity: string;
        fill: number;
        low: boolean;
    }[];
};

type Previous = {
    salesMinor: number;
    litres: string;
    count: number;
    profitMinor: number;
};

const PAYMENTS: Record<string, { label: string; color: string }> = {
    cash: { label: 'Cash', color: 'var(--viz-1)' },
    mobile_money: { label: 'Mobile money', color: 'var(--viz-3)' },
    bank_transfer: { label: 'Bank transfer', color: 'var(--viz-axis)' },
    credit: { label: 'Customer credit', color: 'var(--viz-2)' },
    metered: { label: 'Metered (counted at closing)', color: 'var(--viz-4)' },
};

const RECEIPT_TONES = {
    approved: 'success',
    pending: 'warning',
    rejected: 'danger',
} as const;

const SECTIONS = [
    { id: 'sales', label: 'Sales' },
    { id: 'products', label: 'Products' },
    { id: 'forecourt', label: 'Nozzles & attendants' },
    { id: 'shifts', label: 'Shifts' },
    { id: 'deliveries', label: 'Deliveries' },
    { id: 'stock', label: 'Stock' },
    { id: 'costs', label: 'Costs' },
    { id: 'cash', label: "Attendants' cash" },
];

export default function Reports({
    from,
    to,
    stationName,
    presets,
    previous,
    period,
}: {
    from: string;
    to: string;
    stationName: string | null;
    presets: { label: string; from: string; to: string }[];
    previous: Previous;
    period: Period;
}) {
    const money = useMoney();
    const sales = period.sales.total_minor;
    const active = presets.find(
        (preset) => preset.from === from && preset.to === to,
    );
    const range =
        from === to ? longDate(from) : `${longDate(from)} to ${longDate(to)}`;
    const colors = gradeColors([
        ...period.products.map((product) => product.name),
        ...period.tanks.map((tank) => tank.product),
    ]);
    const grossMinor = sales - period.costMinor;
    const average = period.sales.count
        ? Math.round(sales / period.sales.count)
        : 0;
    const perLitre =
        period.sales.milli > 0
            ? Math.round((sales * 1000) / period.sales.milli)
            : 0;

    return (
        <>
            <Head title="Reports" />
            <PageHeader
                title="Station report"
                description={`${stationName ? `${stationName} · ` : ''}${active ? `${active.label} · ` : ''}${range}`}
            />

            {/* Range */}
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 border bg-card p-2 print:hidden">
                <div className="flex flex-wrap items-center gap-1">
                    {presets.map((preset) => (
                        <Button
                            key={preset.label}
                            size="sm"
                            variant={
                                active?.label === preset.label
                                    ? 'default'
                                    : 'ghost'
                            }
                            asChild
                        >
                            <Link
                                href={index({
                                    query: {
                                        from: preset.from,
                                        to: preset.to,
                                    },
                                })}
                                preserveScroll
                            >
                                {preset.label}
                            </Link>
                        </Button>
                    ))}
                </div>
                <Form
                    {...index.form()}
                    className="flex flex-wrap items-center gap-2"
                >
                    <Input
                        name="from"
                        type="date"
                        defaultValue={from}
                        aria-label="From"
                        className="h-8 w-auto"
                    />
                    <span className="text-xs text-muted-foreground">to</span>
                    <Input
                        name="to"
                        type="date"
                        defaultValue={to}
                        aria-label="To"
                        className="h-8 w-auto"
                    />
                    <Button type="submit" size="sm" variant="outline">
                        Show
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => window.print()}
                    >
                        <Printer className="size-4" aria-hidden />
                        Print
                    </Button>
                </Form>
            </div>

            {/* Jump to a section */}
            <nav
                aria-label="Sections"
                className="mb-4 flex gap-1 overflow-x-auto border-b pb-px text-sm print:hidden"
            >
                {SECTIONS.map((section) => (
                    <a
                        key={section.id}
                        href={`#${section.id}`}
                        className="shrink-0 border-b-2 border-transparent px-2 py-1.5 text-muted-foreground hover:border-foreground hover:text-foreground"
                    >
                        {section.label}
                    </a>
                ))}
            </nav>

            {/* Headline figures */}
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="Fuel sales"
                    value={money(sales)}
                    icon={Fuel}
                    hint={
                        <Change
                            now={sales}
                            before={previous.salesMinor}
                            label="previous period"
                        />
                    }
                />
                <StatCard
                    label="Litres sold"
                    value={`${litres(period.litres)} L`}
                    icon={Droplets}
                    hint={
                        <Change
                            now={Number(period.litres)}
                            before={Number(previous.litres)}
                            label="previous period"
                        />
                    }
                />
                <StatCard
                    label="Net profit"
                    value={
                        <span
                            className={cn(
                                period.profitMinor < 0 &&
                                    'text-[var(--status-danger)]',
                            )}
                        >
                            {money(period.profitMinor)}
                        </span>
                    }
                    icon={Wallet}
                    hint={
                        sales > 0
                            ? `${pct(period.profitMinor, sales)} of sales, after fuel cost, expenses and staff pay`
                            : 'Sales minus fuel cost, expenses and staff pay'
                    }
                />
                <StatCard
                    label="Average sale"
                    value={money(average)}
                    icon={Receipt}
                    hint={`${period.sales.count.toLocaleString()} sale${period.sales.count === 1 ? '' : 's'} · ${money(perLitre)} a litre on average`}
                />
            </div>

            {/* Trend and profit and loss */}
            <div
                id="sales"
                className="mt-4 grid scroll-mt-4 gap-4 xl:grid-cols-3"
            >
                <Panel className="xl:col-span-2">
                    <PanelHeader
                        title="Daily sales"
                        description={
                            period.days.length > 0 &&
                            period.days[0].date !== from
                                ? `The last ${period.days.length} days of the range`
                                : 'By fuel grade, posted sales only'
                        }
                    />
                    <PanelBody>
                        <SalesTrend
                            series={period.days}
                            colors={colors}
                            money={money}
                            from={from}
                        />
                    </PanelBody>
                </Panel>
                <Panel>
                    <PanelHeader
                        title="Profit and loss"
                        description="Workspace currency"
                    />
                    <PanelBody>
                        <dl className="grid text-sm tabular-nums">
                            <Statement
                                label="Fuel sales"
                                value={money(sales)}
                            />
                            <Statement
                                label="Cost of fuel sold"
                                value={`− ${money(period.costMinor)}`}
                                muted
                            />
                            <Statement
                                label="Gross margin"
                                value={money(grossMinor)}
                                note={
                                    sales > 0
                                        ? pct(grossMinor, sales)
                                        : undefined
                                }
                                total
                            />
                            <Statement
                                label="Expenses"
                                value={`− ${money(period.expensesMinor)}`}
                                muted
                            />
                            <Statement
                                label="Staff pay"
                                value={`− ${money(period.staffPayMinor)}`}
                                muted
                            />
                            <Statement
                                label="Net profit"
                                value={money(period.profitMinor)}
                                note={
                                    sales > 0
                                        ? pct(period.profitMinor, sales)
                                        : undefined
                                }
                                total
                                strong
                                bad={period.profitMinor < 0}
                            />
                        </dl>
                        <p className="mt-3 text-xs text-muted-foreground">
                            Previous period: {money(previous.salesMinor)} sales,{' '}
                            {money(previous.profitMinor)} net profit.
                        </p>
                    </PanelBody>
                </Panel>
            </div>

            {/* Products and payments */}
            <div
                id="products"
                className="mt-4 grid scroll-mt-4 gap-4 xl:grid-cols-3"
            >
                <Panel className="xl:col-span-2">
                    <PanelHeader title="By fuel grade" />
                    <PanelBody>
                        <Ranked
                            rows={period.products.map((row) => ({
                                key: row.name,
                                label: (
                                    <span className="flex items-center gap-2">
                                        <span
                                            className="size-2.5 rounded-sm"
                                            style={{
                                                background: colors[row.name],
                                            }}
                                            aria-hidden
                                        />
                                        {row.name}
                                    </span>
                                ),
                                line: row,
                            }))}
                            total={sales}
                            money={money}
                            nameHeader="Grade"
                            empty="No posted sales in this period."
                            withMargin
                        />
                    </PanelBody>
                </Panel>
                <Panel>
                    <PanelHeader title="How sales were paid" />
                    <PanelBody>
                        <SegmentedBar
                            money={money}
                            parts={period.payments.map((payment) => ({
                                name:
                                    PAYMENTS[payment.kind]?.label ??
                                    payment.kind,
                                totalMinor: payment.totalMinor,
                                color:
                                    PAYMENTS[payment.kind]?.color ??
                                    'var(--viz-axis)',
                            }))}
                        />
                    </PanelBody>
                </Panel>
            </div>

            {/* Nozzles and attendants */}
            <div
                id="forecourt"
                className="mt-4 grid scroll-mt-4 gap-4 xl:grid-cols-2"
            >
                <Panel>
                    <PanelHeader
                        title="By nozzle"
                        description={`${period.nozzles.length} nozzle${period.nozzles.length === 1 ? '' : 's'} sold fuel`}
                    />
                    <PanelBody>
                        <Ranked
                            rows={period.nozzles.map((row) => ({
                                key: row.code,
                                label: (
                                    <span>
                                        <span className="font-medium">
                                            {row.code}
                                        </span>{' '}
                                        <span className="text-xs text-muted-foreground">
                                            {row.product}
                                        </span>
                                    </span>
                                ),
                                line: row,
                            }))}
                            total={sales}
                            money={money}
                            nameHeader="Nozzle"
                            empty="No nozzle sold fuel in this period."
                        />
                    </PanelBody>
                </Panel>
                <Panel>
                    <PanelHeader
                        title="By attendant"
                        description={`${period.attendants.length} attendant${period.attendants.length === 1 ? '' : 's'} sold fuel`}
                    />
                    <PanelBody>
                        <Ranked
                            rows={period.attendants.map((row) => ({
                                key: row.id,
                                label: (
                                    <span className="flex items-center gap-2">
                                        <span
                                            className="grid size-6 shrink-0 place-items-center rounded-full bg-muted text-[10px] font-semibold"
                                            aria-hidden
                                        >
                                            {initials(row.name)}
                                        </span>
                                        {row.name}
                                    </span>
                                ),
                                line: row,
                            }))}
                            total={sales}
                            money={money}
                            nameHeader="Attendant"
                            empty="No attendant sold fuel in this period."
                        />
                    </PanelBody>
                </Panel>
            </div>

            {/* Shifts and deliveries */}
            <div className="mt-4 grid gap-4 xl:grid-cols-2">
                <ShiftsPanel shifts={period.shifts} money={money} />
                <DeliveriesPanel receipts={period.receipts} money={money} />
            </div>

            {/* Stock */}
            <Panel id="stock" className="mt-4 scroll-mt-4">
                <PanelHeader
                    title="Tank stock now"
                    description="Book stock today, not at the end of the range"
                    actions={
                        period.tanks.some((tank) => tank.low) ? (
                            <StatusBadge tone="warning">
                                {period.tanks.filter((tank) => tank.low).length}{' '}
                                low
                            </StatusBadge>
                        ) : undefined
                    }
                />
                <PanelBody>
                    {period.tanks.length === 0 ? (
                        <Empty>No tanks at this station.</Empty>
                    ) : (
                        <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                            {period.tanks.map((tank) => (
                                <li
                                    key={tank.code}
                                    className={cn(
                                        'border p-3',
                                        tank.low && 'border-amber-300',
                                    )}
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="flex items-center gap-2 text-sm font-medium">
                                            <span
                                                className="size-2.5 rounded-sm"
                                                style={{
                                                    background:
                                                        colors[tank.product],
                                                }}
                                                aria-hidden
                                            />
                                            {tank.code}
                                        </span>
                                        {tank.low ? (
                                            <StatusBadge tone="warning">
                                                Low
                                            </StatusBadge>
                                        ) : (
                                            <span className="text-xs text-muted-foreground tabular-nums">
                                                {tank.fill}%
                                            </span>
                                        )}
                                    </div>
                                    <p className="mt-0.5 text-xs text-muted-foreground">
                                        {tank.product}
                                    </p>
                                    <div
                                        className="mt-2 h-2 bg-muted"
                                        role="img"
                                        aria-label={`${tank.code} ${tank.fill}% full`}
                                    >
                                        <div
                                            className={cn(
                                                'h-full',
                                                tank.low
                                                    ? 'bg-amber-500'
                                                    : 'bg-[var(--viz-1)]',
                                            )}
                                            style={{ width: `${tank.fill}%` }}
                                        />
                                    </div>
                                    <p className="mt-1.5 text-xs tabular-nums">
                                        <span className="font-medium">
                                            {litres(tank.quantity)} L
                                        </span>{' '}
                                        <span className="text-muted-foreground">
                                            of {litres(tank.capacity)} L
                                        </span>
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </PanelBody>
            </Panel>

            <Panel id="costs" className="mt-4 scroll-mt-4">
                <PanelHeader
                    title="Expenses and staff costs"
                    description="One line per currency; currencies are never added together"
                />
                <PanelBody>
                    <BranchCosts costs={period.costs} />
                </PanelBody>
            </Panel>
            <Panel id="cash" className="mt-4 scroll-mt-4">
                <PanelHeader
                    title="Attendants' cash"
                    description="Sold for cash, handed in, counted, and what is still out"
                />
                <PanelBody>
                    <AttendantCashTable rows={period.attendantCash} />
                </PanelBody>
            </Panel>
        </>
    );
}

function ShiftsPanel({
    shifts,
    money,
}: {
    shifts: Period['shifts'];
    money: (minor: number) => string;
}) {
    const [all, setAll] = useState(false);
    const short = shifts.reduce(
        (sum, shift) => sum + Math.min(0, shift.differenceMinor ?? 0),
        0,
    );
    const over = shifts.reduce(
        (sum, shift) => sum + Math.max(0, shift.differenceMinor ?? 0),
        0,
    );
    const balanced = shifts.filter(
        (shift) => (shift.differenceMinor ?? 0) === 0,
    ).length;
    const shown = all ? shifts : shifts.slice(-8).reverse();

    return (
        <Panel id="shifts" className="scroll-mt-4">
            <PanelHeader
                title="Approved shifts"
                description="Cash counted against what the shift should hold"
            />
            <PanelBody>
                <div className="grid grid-cols-3 gap-px border bg-border">
                    <Figure label="Shifts" value={String(shifts.length)} />
                    <Figure
                        label="Short"
                        value={money(-short)}
                        tone={short < 0 ? 'bad' : undefined}
                    />
                    <Figure
                        label="Over"
                        value={money(over)}
                        tone={over > 0 ? 'warn' : undefined}
                    />
                </div>
                {shifts.length === 0 ? (
                    <Empty>No approved shifts in this period.</Empty>
                ) : (
                    <>
                        <p className="mt-3 text-xs text-muted-foreground">
                            {balanced} of {shifts.length} balanced to the unit.
                        </p>
                        <table className="data-table mt-2 tabular-nums">
                            <thead>
                                <tr>
                                    <th>Shift</th>
                                    <th>Day</th>
                                    <th className="text-right">Expected</th>
                                    <th className="text-right">Difference</th>
                                </tr>
                            </thead>
                            <tbody>
                                {shown.map((shift) => (
                                    <tr key={shift.id}>
                                        <td>
                                            <Link
                                                href={showShift(shift.id)}
                                                className="font-medium hover:underline"
                                            >
                                                {shift.number}
                                            </Link>
                                        </td>
                                        <td className="text-muted-foreground">
                                            {shortDate(shift.date)}
                                        </td>
                                        <td className="text-right">
                                            {shift.expectedMinor === null
                                                ? '—'
                                                : money(shift.expectedMinor)}
                                        </td>
                                        <td
                                            className={cn(
                                                'py-1.5 text-right font-medium',
                                                (shift.differenceMinor ?? 0) <
                                                    0 && 'text-red-700',
                                                (shift.differenceMinor ?? 0) >
                                                    0 && 'text-amber-700',
                                            )}
                                        >
                                            {shift.differenceMinor === null
                                                ? '—'
                                                : signed(
                                                      shift.differenceMinor,
                                                      money,
                                                  )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {shifts.length > 8 && (
                            <Button
                                variant="ghost"
                                size="sm"
                                className="mt-2 print:hidden"
                                onClick={() => setAll(!all)}
                            >
                                {all
                                    ? 'Show the latest 8'
                                    : `Show all ${shifts.length}`}
                            </Button>
                        )}
                    </>
                )}
            </PanelBody>
        </Panel>
    );
}

function DeliveriesPanel({
    receipts,
    money,
}: {
    receipts: Period['receipts'];
    money: (minor: number) => string;
}) {
    const received = receipts.filter(
        (receipt) => receipt.status !== 'rejected',
    );
    const measured = received.reduce(
        (sum, receipt) => sum + Number(receipt.measured),
        0,
    );
    const value = received.reduce(
        (sum, receipt) => sum + receipt.totalMinor,
        0,
    );
    const discrepancy = received.reduce(
        (sum, receipt) => sum + Number(receipt.discrepancy),
        0,
    );

    return (
        <Panel id="deliveries" className="scroll-mt-4">
            <PanelHeader
                title="Fuel deliveries"
                description="Tanker receipts, measured into the tanks"
            />
            <PanelBody>
                <div className="grid grid-cols-3 gap-px border bg-border">
                    <Figure
                        label="Deliveries"
                        value={String(received.length)}
                    />
                    <Figure
                        label="Measured"
                        value={`${litres(String(measured))} L`}
                    />
                    <Figure label="Value" value={money(value)} />
                </div>
                {receipts.length === 0 ? (
                    <Empty>No deliveries in this period.</Empty>
                ) : (
                    <>
                        <p className="mt-3 text-xs text-muted-foreground">
                            Measured against declared:{' '}
                            <span
                                className={cn(
                                    'font-medium tabular-nums',
                                    discrepancy < 0 && 'text-red-700',
                                )}
                            >
                                {discrepancy > 0 ? '+' : ''}
                                {litres(String(discrepancy))} L
                            </span>
                        </p>
                        <div className="overflow-x-auto">
                            <table className="data-table mt-2 tabular-nums">
                                <thead>
                                    <tr>
                                        <th>Receipt</th>
                                        <th>Tank</th>
                                        <th className="text-right">Measured</th>
                                        <th className="text-right">Value</th>
                                        <th className="text-right">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {[...receipts].reverse().map((receipt) => (
                                        <tr key={receipt.id}>
                                            <td>
                                                <p className="font-medium">
                                                    {receipt.number}
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    {shortDate(receipt.date)}
                                                    {receipt.supplier
                                                        ? ` · ${receipt.supplier}`
                                                        : ''}
                                                </p>
                                            </td>
                                            <td>
                                                {receipt.tank ?? '—'}
                                                <p className="text-xs text-muted-foreground">
                                                    {receipt.product}
                                                </p>
                                            </td>
                                            <td className="text-right">
                                                {litres(receipt.measured)} L
                                            </td>
                                            <td className="text-right">
                                                {money(receipt.totalMinor)}
                                            </td>
                                            <td className="text-right">
                                                <StatusBadge
                                                    tone={
                                                        RECEIPT_TONES[
                                                            receipt.status as keyof typeof RECEIPT_TONES
                                                        ] ?? 'neutral'
                                                    }
                                                >
                                                    {capitalize(receipt.status)}
                                                </StatusBadge>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}
            </PanelBody>
        </Panel>
    );
}

/** A ranked table with a share bar under each name. */
function Ranked({
    rows,
    total,
    money,
    nameHeader,
    empty,
    withMargin,
}: {
    rows: { key: string; label: ReactNode; line: Line }[];
    total: number;
    money: (minor: number) => string;
    nameHeader: string;
    empty: string;
    withMargin?: boolean;
}) {
    if (rows.length === 0) {
        return <Empty>{empty}</Empty>;
    }
    const top = Math.max(...rows.map((row) => row.line.totalMinor), 1);

    return (
        <div className="overflow-x-auto">
            <table className="data-table tabular-nums">
                <thead>
                    <tr>
                        <th>{nameHeader}</th>
                        <th className="text-right">Sales</th>
                        <th className="text-right">Litres</th>
                        {withMargin && <th className="text-right">Margin</th>}
                        <th className="text-right">Amount</th>
                        <th className="w-14 text-right">Share</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.key}>
                            <td className="min-w-40">
                                {row.label}
                                <div className="mt-1.5 h-1.5 bg-muted">
                                    <div
                                        className="h-full bg-[var(--viz-1)]"
                                        style={{
                                            width: `${(row.line.totalMinor * 100) / top}%`,
                                        }}
                                    />
                                </div>
                            </td>
                            <td className="text-right text-muted-foreground">
                                {row.line.count.toLocaleString()}
                            </td>
                            <td className="text-right">
                                {litres(row.line.litres)} L
                            </td>
                            {withMargin && (
                                <td className="text-right">
                                    {money(row.line.marginMinor)}
                                    <p className="text-xs text-muted-foreground">
                                        {row.line.totalMinor > 0
                                            ? pct(
                                                  row.line.marginMinor,
                                                  row.line.totalMinor,
                                              )
                                            : '—'}
                                    </p>
                                </td>
                            )}
                            <td className="text-right font-medium">
                                {money(row.line.totalMinor)}
                            </td>
                            <td className="text-right text-xs text-muted-foreground">
                                {total > 0
                                    ? pct(row.line.totalMinor, total)
                                    : '—'}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/** Up or down against the same number of days before; an icon, not colour alone. */
function Change({
    now,
    before,
    label,
}: {
    now: number;
    before: number;
    label: string;
}) {
    if (before === 0) {
        return <span>Nothing in the {label} to compare</span>;
    }
    const change = Math.round(((now - before) * 100) / Math.abs(before));
    const Icon = change >= 0 ? TrendingUp : TrendingDown;

    return (
        <span className="flex items-center gap-1">
            <Icon
                className={cn(
                    'size-3.5',
                    change >= 0 ? 'text-emerald-700' : 'text-red-700',
                )}
                aria-hidden
            />
            <span
                className={cn(
                    'font-medium tabular-nums',
                    change >= 0 ? 'text-emerald-700' : 'text-red-700',
                )}
            >
                {change > 0 ? '+' : ''}
                {change}%
            </span>
            against the {label}
        </span>
    );
}

function Statement({
    label,
    value,
    note,
    muted,
    total,
    strong,
    bad,
}: {
    label: string;
    value: string;
    note?: string;
    muted?: boolean;
    total?: boolean;
    strong?: boolean;
    bad?: boolean;
}) {
    return (
        <div
            className={cn(
                'flex items-baseline justify-between gap-3 py-1.5',
                total && 'border-t font-medium',
                strong &&
                    'border-t-2 border-foreground text-base font-semibold',
            )}
        >
            <dt className={cn(muted && 'pl-3 text-muted-foreground')}>
                {label}
            </dt>
            <dd className="flex items-baseline gap-2">
                {note && (
                    <span className="text-xs font-normal text-muted-foreground">
                        {note}
                    </span>
                )}
                <span
                    className={cn(
                        muted && 'text-muted-foreground',
                        bad && 'text-red-700',
                    )}
                >
                    {value}
                </span>
            </dd>
        </div>
    );
}

function Figure({
    label,
    value,
    tone,
}: {
    label: string;
    value: string;
    tone?: 'bad' | 'warn';
}) {
    return (
        <div className="bg-card px-3 py-2">
            <p className="text-xs text-muted-foreground">{label}</p>
            <p
                className={cn(
                    'mt-0.5 font-semibold tabular-nums',
                    tone === 'bad' && 'text-red-700',
                    tone === 'warn' && 'text-amber-700',
                )}
            >
                {value}
            </p>
        </div>
    );
}

function pct(part: number, whole: number): string {
    return `${Math.round((part * 100) / whole)}%`;
}

function signed(minor: number, money: (minor: number) => string): string {
    return minor > 0 ? `+${money(minor)}` : money(minor);
}

/** "12,480" from "12480.250": whole litres read better in a report. */
function litres(value: string): string {
    return Math.round(Number(value)).toLocaleString();
}

/** "1 Dec 2026" from "2026-12-01", read as a calendar date. */
function longDate(date: string): string {
    const [y, m, d] = date.split('-').map(Number);

    return new Date(y, m - 1, d).toLocaleDateString([], {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase())
        .join('');
}

function capitalize(text: string): string {
    return text.charAt(0).toUpperCase() + text.slice(1);
}
