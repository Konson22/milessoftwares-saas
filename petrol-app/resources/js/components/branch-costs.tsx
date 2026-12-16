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
                <table className="data-table">
                    <thead>
                        <tr>
                            <th>Currency</th>
                            <th className="text-right">Expenses</th>
                            <th className="text-right">
                                of which from the drawer
                            </th>
                            <th className="text-right">Staff pay</th>
                            <th className="text-right">Total spent</th>
                            <th className="text-right">Advances given</th>
                            <th className="text-right">Claims waiting</th>
                            <th className="text-right">Refused</th>
                        </tr>
                    </thead>
                    <tbody>
                        {costs.currencies.map((row) => {
                            const m = (minor: number) =>
                                formatMoney(minor, row.currency);

                            return (
                                <tr key={row.currency}>
                                    <td className="font-medium">
                                        {row.currency}
                                    </td>
                                    <td className="text-right">
                                        {m(row.expensesMinor)}
                                    </td>
                                    <td className="text-right">
                                        {m(row.fromDrawerMinor)}
                                    </td>
                                    <td className="text-right">
                                        {m(row.staffPayMinor)}
                                    </td>
                                    <td className="text-right font-semibold">
                                        {m(row.totalMinor)}
                                    </td>
                                    <td className="text-right">
                                        {m(row.advancesGivenMinor)}
                                    </td>
                                    <td className="text-right">
                                        {m(row.waitingMinor)}
                                    </td>
                                    <td className="text-right">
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
                    <table className="data-table">
                        <tbody>
                            {costs.categories.map((row) => (
                                <tr key={`${row.category}-${row.currency}`}>
                                    <td>{row.category}</td>
                                    <td className="text-muted-foreground">
                                        {row.count}
                                    </td>
                                    <td className="text-right">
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
