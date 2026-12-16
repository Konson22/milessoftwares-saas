<?php

namespace App\Petrol;

use App\Models\CreditEntry;
use App\Models\Expense;
use App\Models\FuelReceipt;
use App\Models\FuelSale;
use App\Models\Shift;
use App\Models\StaffPayment;
use App\Models\Tank;
use App\Support\BusinessDate;
use App\Support\Money;

/**
 * Figures for the dashboard and the reports page. They read posted rows only.
 */
class Reports
{
    /**
     * @return array{count: int, total_minor: int, milli: int}
     */
    public function todaySales(string $branchId): array
    {
        return $this->salesBetween($branchId, BusinessDate::today(), BusinessDate::today());
    }

    public function lowTanks(string $branchId, int $percent): int
    {
        return Tank::query()
            ->where('branch_id', $branchId)
            ->where('status', Tank::ACTIVE)
            ->get()
            ->filter(fn (Tank $tank) => $tank->isLow($percent))
            ->count();
    }

    public function pendingApprovals(string $branchId): int
    {
        return Shift::query()
            ->where('branch_id', $branchId)
            ->whereIn('status', [Shift::CLOSING_SUBMITTED, Shift::UNDER_REVIEW])
            ->count();
    }

    public function creditOutstanding(): int
    {
        return (int) CreditEntry::query()->sum('amount_minor');
    }

    /**
     * @return array<string, mixed>
     */
    public function period(string $branchId, string $from, string $to, int $lowPercent): array
    {
        $sales = $this->salesBetween($branchId, $from, $to);
        [$start, $end] = BusinessDate::range($from, $to);

        $rows = FuelSale::query()
            ->with(['payments', 'product', 'nozzle', 'attendant'])
            ->where('branch_id', $branchId)
            ->where('status', FuelSale::POSTED)
            ->whereBetween('sold_at', [$start, $end])
            ->get();

        $cost = (int) $rows->sum('cost_minor');
        // Spent in the workspace currency only: claims waiting or refused are
        // not spent, and other currencies are never added to it (see
        // BranchCosts for each currency). Staff pay is a cost; advances are not.
        $books = Money::currency();
        $expenses = (int) Expense::query()
            ->where('branch_id', $branchId)
            ->whereDate('incurred_on', '>=', $from)
            ->whereDate('incurred_on', '<=', $to)
            ->spent()
            ->where(fn ($row) => $row->whereNull('currency')->orWhere('currency', $books))
            ->sum('amount_minor');
        $staffPay = (int) StaffPayment::query()
            ->where('branch_id', $branchId)
            ->where('status', StaffPayment::APPROVED)
            ->where('currency', $books)
            ->whereDate('period_to', '>=', $from)
            ->whereDate('period_to', '<=', $to)
            ->sum('gross_minor');

        $byNozzle = [];
        $byAttendant = [];
        $nozzles = [];
        $attendants = [];
        $products = [];
        $payments = [];
        $days = [];
        $timezone = BusinessDate::timezone();
        $add = function (array &$into, string $key, FuelSale $sale, array $extra = []): void {
            $into[$key] ??= ['totalMinor' => 0, 'milli' => 0, 'count' => 0, 'costMinor' => 0] + $extra;
            $into[$key]['totalMinor'] += $sale->total_minor;
            $into[$key]['milli'] += $sale->quantity_milli;
            $into[$key]['count']++;
            $into[$key]['costMinor'] += (int) $sale->cost_minor;
        };
        foreach ($rows as $sale) {
            $byNozzle[$sale->nozzle->code] = ($byNozzle[$sale->nozzle->code] ?? 0) + $sale->total_minor;
            $byAttendant[$sale->attendant->name] = ($byAttendant[$sale->attendant->name] ?? 0) + $sale->total_minor;
            $add($nozzles, $sale->nozzle->code, $sale, ['product' => $sale->product->name]);
            $add($attendants, $sale->attendant_id, $sale, ['name' => $sale->attendant->name]);
            $add($products, $sale->product->name, $sale);
            $date = $sale->sold_at->setTimezone($timezone)->toDateString();
            $days[$date] ??= ['totalMinor' => 0, 'milli' => 0, 'grades' => []];
            $days[$date]['totalMinor'] += $sale->total_minor;
            $days[$date]['milli'] += $sale->quantity_milli;
            $days[$date]['grades'][$sale->product->name] = ($days[$date]['grades'][$sale->product->name] ?? 0) + $sale->total_minor;
            $paid = 0;
            foreach ($sale->payments as $payment) {
                $payments[$payment->kind] = ($payments[$payment->kind] ?? 0) + $payment->amount_minor;
                $paid += $payment->amount_minor;
            }
            // Metered sales posted at closing carry no payment rows: settled by the count.
            if ($paid === 0) {
                $payments['metered'] = ($payments['metered'] ?? 0) + $sale->total_minor;
            }
        }

        $receipts = FuelReceipt::query()
            ->with(['supplier:id,name', 'tank:id,code,fuel_product_id', 'tank.product:id,name'])
            ->where('branch_id', $branchId)
            ->whereBetween('received_at', [$start, $end])
            ->orderBy('received_at')
            ->get(['id', 'number', 'supplier_id', 'tank_id', 'status', 'declared_milli', 'measured_milli', 'discrepancy_milli', 'total_minor', 'received_at']);

        $shifts = Shift::query()
            ->where('branch_id', $branchId)
            ->where('status', Shift::APPROVED)
            ->whereDate('business_date', '>=', $from)
            ->whereDate('business_date', '<=', $to)
            ->orderBy('business_date')
            ->get(['id', 'number', 'business_date', 'cash_difference_minor', 'expected_cash_minor']);

        return [
            'sales' => $sales,
            'cost_minor' => $cost,
            'expenses_minor' => $expenses,
            'staff_pay_minor' => $staffPay,
            'profit_minor' => $sales['total_minor'] - $cost - $expenses - $staffPay,
            'by_nozzle' => $byNozzle,
            'by_attendant' => $byAttendant,
            'nozzles' => $nozzles,
            'attendants' => $attendants,
            'products' => $products,
            'payments' => $payments,
            'days' => $days,
            'receipts' => $receipts,
            'shifts' => $shifts,
            'tanks' => Tank::query()->with('product')->where('branch_id', $branchId)->orderBy('code')->get(),
            'low_percent' => $lowPercent,
        ];
    }

    /**
     * @return array{count: int, total_minor: int, milli: int}
     */
    private function salesBetween(string $branchId, string $from, string $to): array
    {
        [$start, $end] = BusinessDate::range($from, $to);
        $query = FuelSale::query()
            ->where('branch_id', $branchId)
            ->where('status', FuelSale::POSTED)
            ->whereBetween('sold_at', [$start, $end]);

        return [
            'count' => (clone $query)->count(),
            'total_minor' => (int) (clone $query)->sum('total_minor'),
            'milli' => (int) (clone $query)->sum('quantity_milli'),
        ];
    }
}
