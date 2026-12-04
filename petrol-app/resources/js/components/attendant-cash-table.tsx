import { formatMoney } from '@/lib/money';

type Line = {
    currency: string;
    cashSoldMinor: number;
    handedInMinor: number;
    countedAtCloseMinor: number;
    shortMinor: number;
    heldMinor: number;
};

type Row = {
    attendantId: string;
    name: string;
    sales: number;
    litres: string;
    shifts?: number;
    currencies: Line[];
};

/**
 * Each attendant's cash, one line per currency: sold for cash, handed in
 * during the shift, counted at closing, counted short, and not accounted
 * for. Currencies are never added together.
 */
export function AttendantCashTable({ rows }: { rows: Row[] }) {
    if (rows.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                No attendant cash in this period.
            </p>
        );
    }
    const money = (minor: number, currency: string) =>
        formatMoney(minor, currency);

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead className="text-left text-muted-foreground">
                    <tr>
                        <th className="py-1 pr-3">Attendant</th>
                        <th className="py-1 pr-3">Currency</th>
                        <th className="py-1 pr-3 text-right">Cash sold</th>
                        <th className="py-1 pr-3 text-right">Handed in</th>
                        <th className="py-1 pr-3 text-right">
                            Counted at closing
                        </th>
                        <th className="py-1 pr-3 text-right">Short at count</th>
                        <th className="py-1 pr-3 text-right">
                            Not accounted for
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.flatMap((row) =>
                        row.currencies.map((line, index) => (
                            <tr
                                key={`${row.attendantId}-${line.currency}`}
                                className="border-t"
                            >
                                <td className="py-1 pr-3">
                                    {index === 0 && (
                                        <>
                                            <span className="font-medium">
                                                {row.name}
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                {row.shifts !== undefined &&
                                                    `${row.shifts} shifts · `}
                                                {row.sales} sales · {row.litres}{' '}
                                                L
                                            </span>
                                        </>
                                    )}
                                </td>
                                <td className="py-1 pr-3">{line.currency}</td>
                                <td className="py-1 pr-3 text-right">
                                    {money(line.cashSoldMinor, line.currency)}
                                </td>
                                <td className="py-1 pr-3 text-right">
                                    {money(line.handedInMinor, line.currency)}
                                </td>
                                <td className="py-1 pr-3 text-right">
                                    {money(
                                        line.countedAtCloseMinor,
                                        line.currency,
                                    )}
                                </td>
                                <td className="py-1 pr-3 text-right">
                                    {line.shortMinor > 0
                                        ? money(line.shortMinor, line.currency)
                                        : '—'}
                                </td>
                                <td
                                    className={`py-1 pr-3 text-right ${line.heldMinor > 0 ? 'font-semibold text-red-700' : ''}`}
                                >
                                    {money(line.heldMinor, line.currency)}
                                </td>
                            </tr>
                        )),
                    )}
                </tbody>
            </table>
        </div>
    );
}
