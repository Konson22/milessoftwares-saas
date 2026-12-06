import { Head, Link, router } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    HandCoins,
    Printer,
    TriangleAlert,
    Users,
    Wallet,
} from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import type { HandIn } from '@/lib/attendant-cash';
import { formatMoney } from '@/lib/money';
import { desk, records } from '@/routes/cash';

type Line = {
    currency: string;
    cashSoldMinor: number;
    handedInMinor: number;
    countedAtCloseMinor: number;
    shortMinor: number;
    heldMinor: number;
    handIns: number;
};

type Props = {
    date: string;
    today: string;
    shifts: {
        id: string;
        number: string;
        status: string;
        cashier: string | null;
    }[];
    attendants: {
        attendantId: string;
        name: string;
        shifts: number;
        sales: number;
        litres: string;
        currencies: Line[];
    }[];
    handIns: (HandIn & { shift: string })[];
};

const time = (iso: string | null) =>
    iso
        ? new Date(iso).toLocaleTimeString([], {
              hour: '2-digit',
              minute: '2-digit',
          })
        : '';

const shiftDay = (date: string, days: number) => {
    const d = new Date(`${date}T12:00:00`);
    d.setDate(d.getDate() + days);
    return d.toISOString().slice(0, 10);
};

const STATUS: Record<
    string,
    { label: string; tone: 'success' | 'warning' | 'danger' | 'neutral' }
> = {
    pending: { label: 'Waiting to count', tone: 'warning' },
    confirmed: { label: 'Counted', tone: 'success' },
    disputed: { label: 'Counted short', tone: 'danger' },
    rejected: { label: 'Refused', tone: 'neutral' },
};

/**
 * The cashier's record of a day: what each pump attendant handed in, every
 * hand-in with its time, and what is still with them. Printable.
 */
export default function CashRecords({
    date,
    today,
    shifts,
    attendants,
    handIns,
}: Props) {
    const go = (next: string) =>
        router.get(
            records.url({ query: { date: next } }),
            {},
            { preserveScroll: true },
        );

    // Totals per currency over everyone.
    const totals = new Map<string, Line>();
    for (const row of attendants) {
        for (const line of row.currencies) {
            const sum = totals.get(line.currency) ?? {
                currency: line.currency,
                cashSoldMinor: 0,
                handedInMinor: 0,
                countedAtCloseMinor: 0,
                shortMinor: 0,
                heldMinor: 0,
                handIns: 0,
            };
            sum.cashSoldMinor += line.cashSoldMinor;
            sum.handedInMinor += line.handedInMinor;
            sum.countedAtCloseMinor += line.countedAtCloseMinor;
            sum.shortMinor += line.shortMinor;
            sum.heldMinor += line.heldMinor;
            sum.handIns += line.handIns;
            totals.set(line.currency, sum);
        }
    }
    const lines = [...totals.values()];
    const money = (minor: number, code: string) => formatMoney(minor, code);
    const each = (pick: (line: Line) => number) =>
        lines.length === 0
            ? '—'
            : lines.map((line) => money(pick(line), line.currency)).join(' · ');
    const waiting = handIns.filter((row) => row.status === 'pending').length;
    const short = lines.some((line) => line.shortMinor > 0);
    const label = new Date(`${date}T12:00:00`).toLocaleDateString([], {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });

    return (
        <>
            <Head title={`Hand-ins · ${date}`} />
            <PageHeader
                title="Hand-in records"
                description={`${label}. Money each pump attendant handed in to the cashier, over all of the day's shifts.`}
                actions={
                    <div className="flex flex-wrap items-center gap-2 print:hidden">
                        <Button variant="outline" asChild>
                            <Link href={desk.url()}>
                                <Wallet className="size-4" aria-hidden />
                                Cash desk
                            </Link>
                        </Button>
                        <Button onClick={() => window.print()}>
                            <Printer className="size-4" aria-hidden />
                            Print
                        </Button>
                    </div>
                }
            />

            <div className="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                <Button
                    variant="outline"
                    size="icon"
                    aria-label="Day before"
                    onClick={() => go(shiftDay(date, -1))}
                >
                    <ChevronLeft className="size-4" aria-hidden />
                </Button>
                <Input
                    type="date"
                    value={date}
                    max={today}
                    onChange={(event) =>
                        event.target.value && go(event.target.value)
                    }
                    aria-label="Day"
                    className="w-44"
                />
                <Button
                    variant="outline"
                    size="icon"
                    aria-label="Day after"
                    disabled={date >= today}
                    onClick={() => go(shiftDay(date, 1))}
                >
                    <ChevronRight className="size-4" aria-hidden />
                </Button>
                {date !== today && (
                    <Button variant="ghost" onClick={() => go(today)}>
                        Today
                    </Button>
                )}
                <span className="ml-auto text-sm text-muted-foreground">
                    {shifts.length === 0
                        ? 'No shift this day'
                        : shifts
                              .map(
                                  (shift) =>
                                      `Shift ${shift.number}${shift.cashier ? ` (cashier ${shift.cashier})` : ''}`,
                              )
                              .join(' · ')}
                </span>
            </div>

            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="Handed in"
                    value={each((line) => line.handedInMinor)}
                    hint="Counted by the cashier"
                    icon={HandCoins}
                    accent="emerald"
                />
                <StatCard
                    label="Hand-ins"
                    value={handIns.length}
                    hint={
                        waiting > 0
                            ? `${waiting} waiting to be counted`
                            : 'All counted'
                    }
                    icon={Wallet}
                    accent={waiting > 0 ? 'amber' : 'blue'}
                />
                <StatCard
                    label="Attendants"
                    value={attendants.length}
                    hint="Worked a pump this day"
                    icon={Users}
                    accent="slate"
                />
                <StatCard
                    label="Short or still held"
                    value={each((line) => line.shortMinor + line.heldMinor)}
                    hint="Counted short, or not handed in"
                    icon={TriangleAlert}
                    accent={
                        short || lines.some((line) => line.heldMinor > 0)
                            ? 'amber'
                            : 'slate'
                    }
                />
            </div>

            <Panel className="mt-4">
                <PanelHeader
                    title="By attendant"
                    description="Cash taken at the pump, what they handed in, what was counted at closing, and what is short or still with them."
                />
                {attendants.length === 0 ? (
                    <PanelBody>
                        <EmptyState
                            icon={Users}
                            title="Nobody worked a pump this day"
                        />
                    </PanelBody>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b bg-slate-50 text-xs tracking-wide text-slate-600 uppercase">
                                <tr>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Attendant
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        Hand-ins
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        Cash taken
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        Handed in
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        At closing
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        Short
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        Still held
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {attendants.flatMap((row) =>
                                    (row.currencies.length === 0
                                        ? [null]
                                        : row.currencies
                                    ).map((line, index) => (
                                        <tr
                                            key={`${row.attendantId}-${line?.currency ?? 'none'}`}
                                            className="align-top"
                                        >
                                            <td className="px-4 py-3">
                                                {index === 0 && (
                                                    <>
                                                        <p className="font-medium">
                                                            {row.name}
                                                        </p>
                                                        <p className="text-xs text-muted-foreground">
                                                            {row.litres} L ·{' '}
                                                            {row.sales} bills or
                                                            sales
                                                        </p>
                                                    </>
                                                )}
                                            </td>
                                            {line === null ? (
                                                <td
                                                    colSpan={6}
                                                    className="px-4 py-3 text-right text-muted-foreground"
                                                >
                                                    No cash
                                                </td>
                                            ) : (
                                                <>
                                                    <td className="px-4 py-3 text-right tabular-nums">
                                                        {line.handIns}
                                                    </td>
                                                    <td className="px-4 py-3 text-right tabular-nums">
                                                        {money(
                                                            line.cashSoldMinor,
                                                            line.currency,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right font-semibold text-emerald-700 tabular-nums">
                                                        {money(
                                                            line.handedInMinor,
                                                            line.currency,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right tabular-nums">
                                                        {money(
                                                            line.countedAtCloseMinor,
                                                            line.currency,
                                                        )}
                                                    </td>
                                                    <td
                                                        className={`px-4 py-3 text-right tabular-nums ${line.shortMinor > 0 ? 'font-semibold text-red-700' : 'text-muted-foreground'}`}
                                                    >
                                                        {money(
                                                            line.shortMinor,
                                                            line.currency,
                                                        )}
                                                    </td>
                                                    <td
                                                        className={`px-4 py-3 text-right tabular-nums ${line.heldMinor > 0 ? 'font-semibold text-amber-700' : 'text-muted-foreground'}`}
                                                    >
                                                        {money(
                                                            Math.max(
                                                                0,
                                                                line.heldMinor,
                                                            ),
                                                            line.currency,
                                                        )}
                                                    </td>
                                                </>
                                            )}
                                        </tr>
                                    )),
                                )}
                            </tbody>
                            {lines.length > 0 && (
                                <tfoot className="border-t-2 bg-slate-50 font-semibold">
                                    {lines.map((line) => (
                                        <tr key={line.currency}>
                                            <td className="px-4 py-2.5">
                                                Total {line.currency}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {line.handIns}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {money(
                                                    line.cashSoldMinor,
                                                    line.currency,
                                                )}
                                            </td>
                                            <td className="px-4 py-2.5 text-right text-emerald-700 tabular-nums">
                                                {money(
                                                    line.handedInMinor,
                                                    line.currency,
                                                )}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {money(
                                                    line.countedAtCloseMinor,
                                                    line.currency,
                                                )}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {money(
                                                    line.shortMinor,
                                                    line.currency,
                                                )}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {money(
                                                    Math.max(0, line.heldMinor),
                                                    line.currency,
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tfoot>
                            )}
                        </table>
                    </div>
                )}
            </Panel>

            <Panel className="mt-4">
                <PanelHeader
                    title="Every hand-in"
                    description="Newest first. What the attendant said they brought, and what the cashier counted."
                />
                {handIns.length === 0 ? (
                    <PanelBody>
                        <EmptyState
                            icon={HandCoins}
                            title="No hand-ins this day"
                        />
                    </PanelBody>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b bg-slate-50 text-xs tracking-wide text-slate-600 uppercase">
                                <tr>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Time
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Attendant
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Received by
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        Brought
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        Counted
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Status
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {handIns.map((row) => {
                                    const status = STATUS[row.status] ?? {
                                        label: row.status,
                                        tone: 'neutral' as const,
                                    };
                                    const off =
                                        row.countedMinor !== null &&
                                        row.countedMinor !== row.declaredMinor;
                                    return (
                                        <tr key={row.id}>
                                            <td className="px-4 py-3 whitespace-nowrap tabular-nums">
                                                {time(row.at)}
                                                <p className="text-xs text-muted-foreground">
                                                    Shift {row.shift}
                                                    {row.number
                                                        ? ` · ${row.number}`
                                                        : ''}
                                                </p>
                                            </td>
                                            <td className="px-4 py-3 font-medium">
                                                {row.attendant}
                                            </td>
                                            <td className="px-4 py-3">
                                                {row.cashier ?? '—'}
                                                {row.countedAt && (
                                                    <p className="text-xs text-muted-foreground">
                                                        counted{' '}
                                                        {time(row.countedAt)}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right tabular-nums">
                                                {money(
                                                    row.declaredMinor,
                                                    row.currency,
                                                )}
                                            </td>
                                            <td
                                                className={`px-4 py-3 text-right font-semibold tabular-nums ${off ? 'text-red-700' : ''}`}
                                            >
                                                {row.countedMinor === null
                                                    ? '—'
                                                    : money(
                                                          row.countedMinor,
                                                          row.currency,
                                                      )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <StatusBadge tone={status.tone}>
                                                    {status.label}
                                                </StatusBadge>
                                                {row.note && (
                                                    <p className="mt-1 text-xs text-muted-foreground">
                                                        {row.note}
                                                    </p>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>
        </>
    );
}
