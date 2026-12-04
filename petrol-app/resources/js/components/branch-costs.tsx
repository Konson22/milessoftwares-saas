import { formatMoney } from '@/lib/money';

export type BranchCostsData = {
    currencies: {
        currency: string;
        expensesMinor: number;
        fromDrawerMinor: number;
        waitingMinor: number;
        refusedMinor: number;
        staffPayMinor: number;
        staffPaidOutMinor: number;
        advancesGivenMinor: number;
        totalMinor: number;
    }[];
    categories: {
        category: string;
        currency: string;
        count: number;
        minor: number;
    }[];
};

/**
 * What the station spent, one block per currency: expenses, staff pay and
 * advances, then expenses by category. Currencies are never added together.
 */
export function BranchCosts({ costs }: { costs: BranchCostsData }) {
    if (costs.currencies.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                Nothing spent in this period.
            </p>
        );
    }

    return (
        <div className="grid gap-4">
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="text-left text-muted-foreground">
                        <tr>
                            <th className="py-1 pr-3">Currency</th>
                            <th className="py-1 pr-3 text-right">Expenses</th>
                            <th className="py-1 pr-3 text-right">
                                of which from the drawer
                            </th>
                            <th className="py-1 pr-3 text-right">Staff pay</th>
                            <th className="py-1 pr-3 text-right">
                                Total spent
                            </th>
                            <th className="py-1 pr-3 text-right">
                                Advances given
                            </th>
                            <th className="py-1 pr-3 text-right">
                                Claims waiting
                            </th>
                            <th className="py-1 pr-3 text-right">Refused</th>
                        </tr>
                    </thead>
                    <tbody>
                        {costs.currencies.map((row) => {
                            const m = (minor: number) =>
                                formatMoney(minor, row.currency);

                            return (
                                <tr key={row.currency} className="border-t">
                                    <td className="py-1 pr-3 font-medium">
                                        {row.currency}
                                    </td>
                                    <td className="py-1 pr-3 text-right">
                                        {m(row.expensesMinor)}
                                    </td>
                                    <td className="py-1 pr-3 text-right">
                                        {m(row.fromDrawerMinor)}
                                    </td>
                                    <td className="py-1 pr-3 text-right">
                                        {m(row.staffPayMinor)}
                                    </td>
                                    <td className="py-1 pr-3 text-right font-semibold">
                                        {m(row.totalMinor)}
                                    </td>
                                    <td className="py-1 pr-3 text-right">
                                        {m(row.advancesGivenMinor)}
                                    </td>
                                    <td className="py-1 pr-3 text-right">
                                        {m(row.waitingMinor)}
                                    </td>
                                    <td className="py-1 pr-3 text-right">
                                        {m(row.refusedMinor)}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            {costs.categories.length > 0 && (
                <div>
                    <p className="mb-1 font-medium">Expenses by category</p>
                    <table className="w-full text-sm">
                        <tbody>
                            {costs.categories.map((row) => (
                                <tr
                                    key={`${row.category}-${row.currency}`}
                                    className="border-t"
                                >
                                    <td className="py-1 pr-3">
                                        {row.category}
                                    </td>
                                    <td className="py-1 pr-3 text-muted-foreground">
                                        {row.count}
                                    </td>
                                    <td className="py-1 pr-3 text-right">
                                        {formatMoney(row.minor, row.currency)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <p className="text-xs text-muted-foreground">
                Staff pay is counted for the period it covers. Advances are not
                a cost: they come back out of later pay.
            </p>
        </div>
    );
}
