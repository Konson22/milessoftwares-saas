<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\CashTransfer;
use App\Models\FuelOrder;
use App\Models\Shift;
use App\Models\Station;
use App\Petrol\Permissions;
use App\Petrol\Reports;
use App\Support\Money;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    use WorksInBranch;

    public function __invoke(Reports $reports): Response
    {
        $branchId = $this->branchId();
        $station = Station::query()->where('branch_id', $branchId)->first();
        $shift = Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->first();

        return Inertia::render('home', [
            'station' => $station === null ? null : [
                'code' => $station->code,
                'hours' => $station->hours,
                'collectionMode' => $station->collection_mode,
                'active' => $station->active,
                'main' => $station->is_main,
            ],
            'shift' => $shift === null ? null : [
                'id' => $shift->id,
                'number' => $shift->number,
                'status' => $shift->status,
            ],
            'today' => $this->canHere(Permissions::SALES_VIEW) ? $reports->todaySales($branchId) : null,
            'lowTanks' => $station !== null && $this->canHere(Permissions::TANKS_VIEW)
                ? $reports->lowTanks($branchId, $station->low_stock_percent)
                : null,
            'pendingApprovals' => $this->canHere(Permissions::SHIFTS_APPROVE) ? $reports->pendingApprovals($branchId) : null,
            'creditMinor' => $this->canHere(Permissions::CUSTOMERS_VIEW) ? $reports->creditOutstanding() : null,
            'cashDesk' => $this->canHere(Permissions::CASH_CONFIRM) ? $this->cashDesk($branchId) : null,
            'orders' => $this->canHere(Permissions::ORDERS_VIEW) || $this->canHere(Permissions::ORDERS_CREATE)
                || $this->canHere(Permissions::ORDERS_DISPATCH) || $this->canHere(Permissions::ORDERS_COLLECT)
                ? $this->orders($branchId)
                : null,
            'canSetup' => $this->canHere(Permissions::STATIONS_MANAGE),
        ]);
    }

    /**
     * For whoever receives the attendants' cash: what is waiting to be
     * counted, and what came in today.
     *
     * @return array{waiting: int, waitingByCurrency: array<string, int>, receivedToday: array<string, int>}
     */
    private function cashDesk(string $branchId): array
    {
        $handIns = CashTransfer::query()->where('branch_id', $branchId)->where('kind', CashTransfer::REMITTANCE)
            ->where('source_type', CashTransfer::ATTENDANT);
        $waiting = (clone $handIns)->where('status', CashTransfer::PENDING)->get(['currency', 'declared_minor']);
        $today = (clone $handIns)->where('status', CashTransfer::CONFIRMED)->where('updated_at', '>=', now()->startOfDay())
            ->get(['currency', 'counted_minor', 'declared_minor']);
        $books = Money::currency();

        return [
            'waiting' => $waiting->count(),
            'waitingByCurrency' => $waiting->groupBy(fn ($row) => $row->currency ?: $books)->map(fn ($rows) => (int) $rows->sum('declared_minor'))->all(),
            'receivedToday' => $today->groupBy(fn ($row) => $row->currency ?: $books)
                ->map(fn ($rows) => (int) $rows->sum(fn ($row) => $row->counted_minor ?? $row->declared_minor))->all(),
        ];
    }

    /** @return array{requested: int, scheduled: int, loaded: int, dueOnDelivery: int} */
    private function orders(string $branchId): array
    {
        $counts = FuelOrder::query()->where('branch_id', $branchId)
            ->whereIn('status', [FuelOrder::REQUESTED, FuelOrder::SCHEDULED, FuelOrder::LOADED])
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'requested' => (int) ($counts[FuelOrder::REQUESTED] ?? 0),
            'scheduled' => (int) ($counts[FuelOrder::SCHEDULED] ?? 0),
            'loaded' => (int) ($counts[FuelOrder::LOADED] ?? 0),
            'dueOnDelivery' => FuelOrder::query()->where('branch_id', $branchId)->where('payment', FuelOrder::ON_DELIVERY)
                ->whereIn('status', [FuelOrder::LOADED, FuelOrder::DELIVERED])->whereColumn('paid_minor', '<', 'total_minor')->count(),
        ];
    }
}
