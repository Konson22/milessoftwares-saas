<?php

namespace App\Petrol;

use App\Models\Expense;
use App\Models\StaffAdvance;
use App\Models\StaffPayment;
use App\Support\Money;

/**
 * What a station spent over a period, each currency on its own: expenses by
 * category (approved or recorded before approvals; claims still waiting
 * and refused ones shown apart), staff pay by the period it covers, and
 * advances given. Advances are not a cost: they come back out of pay.
 */
class BranchCosts
{
    /** Expense statuses that count as spent. */
    public const SPENT = [Expense::APPROVED, Expense::RECORDED];

    /**
     * @return array{currencies: list<array<string, mixed>>, categories: list<array<string, mixed>>}
     */
    public function period(string $branchId, string $from, string $to): array
    {
        $books = Money::currency();
        $expenses = Expense::query()->where('branch_id', $branchId)
            ->whereDate('incurred_on', '>=', $from)->whereDate('incurred_on', '<=', $to)
            ->get(['category', 'currency', 'amount_minor', 'approval_status', 'paid_from', 'payment_status']);
        $pay = StaffPayment::query()->where('branch_id', $branchId)->where('status', StaffPayment::APPROVED)
            ->whereDate('period_to', '>=', $from)->whereDate('period_to', '<=', $to)
            ->get(['currency', 'gross_minor', 'net_minor', 'advance_minor', 'paid_from']);
        $advances = StaffAdvance::query()->where('branch_id', $branchId)->where('status', StaffAdvance::APPROVED)
            ->whereDate('decided_at', '>=', $from)->whereDate('decided_at', '<=', $to)
            ->get(['currency', 'amount_minor']);

        $code = fn (?string $currency) => strtoupper($currency ?: $books);
        $codes = collect([...$expenses->pluck('currency'), ...$pay->pluck('currency'), ...$advances->pluck('currency')])
            ->map($code)->unique()->sort()->values();

        $currencies = $codes->map(function (string $currency) use ($expenses, $pay, $advances, $code) {
            $mine = $expenses->filter(fn (Expense $row) => $code($row->currency) === $currency);
            $spent = $mine->filter(fn (Expense $row) => $row->isSpent());
            $payHere = $pay->where('currency', $currency);
            $staff = (int) $payHere->sum('gross_minor');

            return [
                'currency' => $currency,
                'expensesMinor' => (int) $spent->sum('amount_minor'),
                'fromDrawerMinor' => (int) $spent->where('paid_from', Expense::CASH)->sum('amount_minor'),
                'waitingMinor' => (int) $mine->filter(fn (Expense $row) => in_array($row->approval_status, Expense::OPEN, true)
                    || ($row->paid_from === Expense::CASH && $row->approval_status === Expense::APPROVED && $row->payment_status === Expense::UNPAID))->sum('amount_minor'),
                'refusedMinor' => (int) $mine->where('approval_status', Expense::REJECTED)->sum('amount_minor'),
                'staffPayMinor' => $staff,
                'staffPaidOutMinor' => (int) $payHere->sum('net_minor'),
                'advancesGivenMinor' => (int) $advances->where('currency', $currency)->sum('amount_minor'),
                'totalMinor' => (int) $spent->sum('amount_minor') + $staff,
            ];
        })->values()->all();

        $categories = $expenses->filter(fn (Expense $row) => $row->isSpent())
            ->groupBy(fn (Expense $row) => $row->category.'|'.$code($row->currency))
            ->map(function ($rows, string $key) {
                [$category, $currency] = explode('|', $key);

                return ['category' => $category, 'currency' => $currency, 'count' => $rows->count(), 'minor' => (int) $rows->sum('amount_minor')];
            })
            ->sortBy([['currency', 'asc'], ['minor', 'desc']])->values()->all();

        return ['currencies' => $currencies, 'categories' => $categories];
    }
}
