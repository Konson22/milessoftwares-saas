<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\FuelReceipt;
use App\Models\Shift;
use App\Models\Station;
use App\Models\Tank;
use App\Petrol\AttendantCash;
use App\Petrol\BranchCosts;
use App\Petrol\Reports;
use App\Support\BusinessDate;
use App\Support\Volume;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    use WorksInBranch;

    /** The daily chart stops at this many days; the figures still cover the whole range. */
    private const CHART_DAYS = 92;

    public function index(Request $request, Reports $reports): Response
    {
        $today = BusinessDate::today();
        $from = $request->string('from')->toString() ?: substr($today, 0, 8).'01';
        $to = $request->string('to')->toString() ?: $today;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $station = Station::query()->where('branch_id', $this->branchId())->first();
        $period = $reports->period($this->branchId(), $from, $to, $station->low_stock_percent ?? 15);

        // The same number of days just before, for the change on the headline figures.
        $start = CarbonImmutable::parse($from);
        $length = $start->diffInDays(CarbonImmutable::parse($to)) + 1;
        $previous = $reports->period(
            $this->branchId(),
            $start->subDays($length)->toDateString(),
            $start->subDay()->toDateString(),
            $station->low_stock_percent ?? 15,
        );

        $month = CarbonImmutable::parse($today);
        $grades = array_keys($period['products']);
        sort($grades);

        return Inertia::render('reports/index', [
            'from' => $from,
            'to' => $to,
            'stationName' => $station?->name,
            'presets' => [
                ['label' => 'Today', 'from' => $today, 'to' => $today],
                ['label' => '7 days', 'from' => $month->subDays(6)->toDateString(), 'to' => $today],
                ['label' => 'This month', 'from' => $month->startOfMonth()->toDateString(), 'to' => $today],
                ['label' => 'Last month', 'from' => $month->subMonthNoOverflow()->startOfMonth()->toDateString(), 'to' => $month->subMonthNoOverflow()->endOfMonth()->toDateString()],
                ['label' => '90 days', 'from' => $month->subDays(89)->toDateString(), 'to' => $today],
            ],
            'previous' => [
                'salesMinor' => $previous['sales']['total_minor'],
                'litres' => Volume::toLitres($previous['sales']['milli']),
                'count' => $previous['sales']['count'],
                'profitMinor' => $previous['profit_minor'],
            ],
            'period' => [
                'sales' => $period['sales'],
                'litres' => Volume::toLitres($period['sales']['milli']),
                'costMinor' => $period['cost_minor'],
                'expensesMinor' => $period['expenses_minor'],
                'staffPayMinor' => $period['staff_pay_minor'],
                'costs' => app(BranchCosts::class)->period($this->branchId(), $from, $to),
                'profitMinor' => $period['profit_minor'],
                'days' => $this->days($period['days'], $grades, $from, $to),
                'products' => $this->lines($period['products'], fn (string $name) => ['name' => $name]),
                'nozzles' => $this->lines($period['nozzles'], fn (string $code, array $row) => ['code' => $code, 'product' => $row['product']]),
                'attendants' => $this->lines($period['attendants'], fn (string $id, array $row) => ['id' => $id, 'name' => $row['name']]),
                'payments' => collect($period['payments'])
                    ->map(fn (int $minor, string $kind) => ['kind' => $kind, 'totalMinor' => $minor])
                    ->sortByDesc('totalMinor')
                    ->values(),
                'attendantCash' => app(AttendantCash::class)->period($this->branchId(), $from, $to),
                'receipts' => $period['receipts']->map(fn (FuelReceipt $receipt) => [
                    'id' => $receipt->id,
                    'number' => $receipt->number,
                    'date' => $receipt->received_at->setTimezone(BusinessDate::timezone())->toDateString(),
                    'supplier' => $receipt->supplier?->name,
                    'tank' => $receipt->tank?->code,
                    'product' => $receipt->tank?->product?->name,
                    'status' => $receipt->status,
                    'declared' => Volume::toLitres($receipt->declared_milli),
                    'measured' => Volume::toLitres($receipt->measured_milli),
                    'discrepancy' => Volume::toLitres($receipt->discrepancy_milli),
                    'totalMinor' => $receipt->total_minor,
                ]),
                'shifts' => $period['shifts']->map(fn (Shift $shift) => [
                    'id' => $shift->id,
                    'number' => $shift->number,
                    'date' => $shift->business_date->toDateString(),
                    'expectedMinor' => $shift->expected_cash_minor,
                    'differenceMinor' => $shift->cash_difference_minor,
                ]),
                'tanks' => $period['tanks']->map(fn (Tank $tank) => [
                    'code' => $tank->code,
                    'product' => $tank->product->name,
                    'quantity' => Volume::toLitres($tank->quantity_milli),
                    'capacity' => Volume::toLitres($tank->capacity_milli),
                    'fill' => $tank->capacity_milli > 0 ? (int) min(100, max(0, round($tank->quantity_milli * 100 / $tank->capacity_milli))) : 0,
                    'low' => $tank->isLow($period['low_percent']),
                ]),
            ],
        ]);
    }

    /**
     * Sales lines ranked by amount, with litres and gross margin.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function lines(array $rows, callable $label): array
    {
        uasort($rows, fn (array $a, array $b) => $b['totalMinor'] <=> $a['totalMinor']);
        $lines = [];
        foreach ($rows as $key => $row) {
            $lines[] = $label((string) $key, $row) + [
                'totalMinor' => $row['totalMinor'],
                'litres' => Volume::toLitres($row['milli']),
                'count' => $row['count'],
                'marginMinor' => $row['totalMinor'] - $row['costMinor'],
            ];
        }

        return $lines;
    }

    /**
     * Every day of the range (the last CHART_DAYS of a longer one), with each grade.
     *
     * @param  array<string, array{totalMinor: int, milli: int, grades: array<string, int>}>  $days
     * @param  list<string>  $grades
     * @return list<array<string, mixed>>
     */
    private function days(array $days, array $grades, string $from, string $to): array
    {
        $end = CarbonImmutable::parse($to);
        $start = CarbonImmutable::parse($from);
        if ($start->diffInDays($end) >= self::CHART_DAYS) {
            $start = $end->subDays(self::CHART_DAYS - 1);
        }

        $series = [];
        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $series[] = [
                'date' => $date,
                'totalMinor' => $days[$date]['totalMinor'] ?? 0,
                'litres' => Volume::toLitres($days[$date]['milli'] ?? 0),
                'grades' => array_map(fn (string $name) => ['name' => $name, 'totalMinor' => $days[$date]['grades'][$name] ?? 0], $grades),
            ];
        }

        return $series;
    }
}
