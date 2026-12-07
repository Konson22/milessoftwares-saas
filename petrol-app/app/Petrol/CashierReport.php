<?php

namespace App\Petrol;

use App\Models\CashierSession;
use App\Models\CashMovement;
use App\Models\Expense;
use App\Models\Shift;
use App\Models\User;
use App\Support\Money;

/**
 * The cashier's daily report (audit 2026-12-07, G17): for one station and
 * business date (the date each shift opened), every cashier session with
 * its cash per currency (opening, hand-ins, expenses, to safe, payouts,
 * adjustments, should hold, counted, difference), and the expenses paid
 * from the drawer. Shown on screen, as PDF and as CSV.
 */
class CashierReport
{
    /** Movement kinds grouped into the report's columns. */
    private const COLUMNS = [
        'handIns' => [CashMovement::REMITTANCE],
        'sales' => [CashMovement::SALE, CashMovement::SALE_VOID, CashMovement::CUSTOMER_PAYMENT],
        'expenses' => [CashMovement::EXPENSE, CashMovement::PETTY_TRANSFER],
        'toSafe' => [CashMovement::TO_SAFE],
        'payouts' => [CashMovement::PAYOUT, CashMovement::SUPPLIER_PAYMENT, CashMovement::STAFF_PAY, CashMovement::STAFF_ADVANCE],
        'adjustments' => [CashMovement::ADJUSTMENT],
    ];

    /**
     * @return array{date: string, rows: list<array<string, mixed>>, expenses: list<array<string, mixed>>}
     */
    public function day(string $branchId, string $date): array
    {
        $books = Money::currency();
        $shifts = Shift::query()->where('branch_id', $branchId)->whereDate('business_date', $date)->orderBy('opened_at')->get();
        $sessions = CashierSession::query()->whereIn('shift_id', $shifts->pluck('id'))->orderBy('opened_at')->get();
        $movements = CashMovement::query()->whereIn('shift_id', $shifts->pluck('id'))->get();
        $names = User::query()->whereIn('id', $sessions->pluck('cashier_user_id'))->pluck('name', 'id');
        $numbers = $shifts->pluck('number', 'id');

        $rows = [];
        foreach ($sessions as $session) {
            $mine = $movements->where('cashier_session_id', $session->id);
            $codes = array_values(array_unique([...array_keys($session->opening ?? []), ...array_keys($session->counted ?? []),
                ...$mine->map(fn (CashMovement $m) => $m->currency ?: $books)->all()]));
            sort($codes);
            foreach ($codes as $code) {
                $inCode = $mine->filter(fn (CashMovement $m) => ($m->currency ?: $books) === $code);
                $row = [
                    'shift' => $numbers[$session->shift_id] ?? '',
                    'cashier' => $names[$session->cashier_user_id] ?? '',
                    'from' => $session->opened_at->format('H:i'),
                    'to' => $session->closed_at?->format('H:i'),
                    'currency' => $code,
                    'opening' => (int) ($session->opening[$code] ?? 0),
                ];
                foreach (self::COLUMNS as $column => $kinds) {
                    $row[$column] = (int) $inCode->whereIn('kind', $kinds)->sum('amount_minor');
                }
                $row['expected'] = $session->expected[$code] ?? null;
                $row['counted'] = $session->counted[$code] ?? null;
                $row['difference'] = $row['expected'] !== null && $row['counted'] !== null ? $row['counted'] - $row['expected'] : null;
                $rows[] = $row;
            }
        }

        $expenses = Expense::query()->whereIn('paid_shift_id', $shifts->pluck('id'))->orderBy('paid_at')->get();
        $people = User::query()->whereIn('id', $expenses->flatMap(fn (Expense $e) => [$e->paid_by, $e->approved_by])->filter()->unique())->pluck('name', 'id');

        return [
            'date' => $date,
            'rows' => $rows,
            'expenses' => $expenses->map(fn (Expense $e) => [
                'reference' => $e->reference,
                'category' => $e->category,
                'description' => $e->description,
                'payee' => $e->payee,
                'currency' => $e->currency ?: $books,
                'paid' => (int) $e->paid_minor,
                'status' => $e->payment_status,
                'selfAuthorised' => (bool) $e->self_authorised,
                'approvedBy' => $people[$e->approved_by] ?? null,
                'paidBy' => $people[$e->paid_by] ?? null,
            ])->values()->all(),
        ];
    }

    /** CSV (opens in Excel); amounts in major units. */
    public function csv(array $report): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Cashier report', $report['date']], escape: '\\');
        fputcsv($out, ['Shift', 'Cashier', 'From', 'To', 'Currency', 'Opening', 'Hand-ins', 'Sales at desk', 'Expenses', 'To safe', 'Payouts', 'Adjustments', 'Should hold', 'Counted', 'Difference'], escape: '\\');
        foreach ($report['rows'] as $row) {
            $m = fn (?int $minor) => $minor === null ? '' : Money::toMajor($minor, $row['currency']);
            fputcsv($out, [$row['shift'], $row['cashier'], $row['from'], $row['to'], $row['currency'], $m($row['opening']), $m($row['handIns']), $m($row['sales']),
                $m($row['expenses']), $m($row['toSafe']), $m($row['payouts']), $m($row['adjustments']), $m($row['expected']), $m($row['counted']), $m($row['difference'])], escape: '\\');
        }
        fputcsv($out, [], escape: '\\');
        fputcsv($out, ['Expenses paid', 'Category', 'Description', 'Payee', 'Currency', 'Amount', 'Status', 'Authorised', 'Paid by'], escape: '\\');
        foreach ($report['expenses'] as $row) {
            fputcsv($out, [$row['reference'], $row['category'], $row['description'], $row['payee'], $row['currency'], Money::toMajor($row['paid'], $row['currency']),
                $row['status'], $row['selfAuthorised'] ? 'cashier (within limit)' : ($row['approvedBy'] ?? ''), $row['paidBy']], escape: '\\');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
