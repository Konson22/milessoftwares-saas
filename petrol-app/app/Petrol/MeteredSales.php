<?php

namespace App\Petrol;

use App\Models\FuelSale;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Support\Volume;
use Illuminate\Support\Facades\DB;

/**
 * Bills-only stations: the litres a meter interval shows beyond the bills
 * were sold for cash. Once the interval has a closing reading they are
 * posted as metered sales, one per price period, so book stock, revenue,
 * cost of sales and Finance see them (audit 2026-12-07, G9). The stock
 * ledger stays the one source of book stock for both ways of working.
 *
 * Posted when the interval closes (handover, end of dispensing, break cover,
 * shift submit) and checked again on every meter correction and at approval.
 * If the figures changed, the old metered sales are voided (stock restored)
 * and new ones posted: never edited. An approved shift is never touched.
 */
class MeteredSales
{
    public function __construct(
        private readonly MeteredCash $metered,
        private readonly Sales $sales,
    ) {}

    public function sync(Shift $shift, User $by): void
    {
        if (! $this->metered->applies($shift) || $shift->isApproved()) {
            return;
        }
        foreach (ShiftAssignment::query()->where('shift_id', $shift->id)->get() as $assignment) {
            $this->syncAssignment($shift, $assignment, $by);
        }
    }

    /**
     * Back-fill (G9) for a shift approved before metered sales existed:
     * post what each interval sold for cash, only where nothing metered was
     * ever posted for it. Returns the planned (or posted) sales.
     *
     * @return list<array{assignment: string, litres: string, minor: int, currency: string}>
     */
    public function backfill(Shift $shift, User $by, bool $apply): array
    {
        if (! $this->metered->applies($shift)) {
            return [];
        }
        $plan = [];
        foreach (ShiftAssignment::query()->where('shift_id', $shift->id)->get() as $assignment) {
            if (FuelSale::query()->where('assignment_id', $assignment->id)->where('source', FuelSale::METERED)->exists()) {
                continue;
            }
            $figures = $this->metered->forAssignment($shift, $assignment);
            foreach ($figures['segments'] ?? [] as $segment) {
                if ($segment['milli'] > 0 && $segment['price'] !== null && $segment['price']->selling_price_minor > 0) {
                    $plan[] = ['assignment' => $assignment->id, 'litres' => Volume::toLitres($segment['milli']), 'minor' => (int) $segment['minor'], 'currency' => (string) $figures['currency']];
                }
            }
            if ($apply) {
                $this->syncAssignment($shift, $assignment, $by, true);
            }
        }

        return $plan;
    }

    public function syncAssignment(Shift $shift, ShiftAssignment $assignment, User $by, bool $backfill = false): void
    {
        if (! $this->metered->applies($shift) || ($shift->isApproved() && ! $backfill)) {
            return;
        }

        DB::transaction(function () use ($shift, $assignment, $by) {
            $figures = $this->metered->forAssignment($shift, $assignment);
            $wanted = [];
            foreach ($figures['segments'] ?? [] as $segment) {
                if ($segment['milli'] > 0 && $segment['price'] !== null && $segment['price']->selling_price_minor > 0) {
                    $wanted[] = $segment;
                }
            }

            $posted = FuelSale::query()
                ->where('assignment_id', $assignment->id)
                ->where('source', FuelSale::METERED)
                ->where('status', FuelSale::POSTED)
                ->orderBy('sold_at')
                ->lockForUpdate()
                ->get();

            $have = $posted->map(fn (FuelSale $sale) => $sale->quantity_milli.'@'.$sale->price_id)->values()->all();
            $want = array_map(fn (array $segment) => $segment['milli'].'@'.$segment['price']->id, $wanted);
            if ($have === $want) {
                return;
            }

            foreach ($posted as $sale) {
                $this->sales->void($sale, $by, 'Meter figures changed: the metered sale is posted again.');
            }

            $round = FuelSale::query()->where('assignment_id', $assignment->id)->where('source', FuelSale::METERED)->count();
            $cashier = $this->metered->cashierCollects($shift);
            foreach ($wanted as $i => $segment) {
                $this->sales->postMetered($shift, $assignment, $segment['milli'], $segment['price'], $segment['at'], $by,
                    'metered:'.$assignment->id.':'.$round.':'.$i, $cashier);
            }
        });
    }
}
