<?php

namespace App\Petrol;

use App\Models\FuelDraw;
use App\Models\FuelPrice;
use App\Models\FuelSale;
use App\Models\MeterReading;
use App\Models\Nozzle;
use App\Models\SaleReversal;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Station;
use App\Support\Money;
use App\Support\Volume;

/**
 * At a "bills only" station the attendants record only the fuel billed to a
 * customer. Whatever else their meter interval shows was sold for cash, and
 * that cash is theirs to hand in: unrecorded litres at the price in force.
 *
 * Known once the interval has a closing reading (a handover, or the shift's
 * closing readings); until then nothing is counted for it.
 */
class MeteredCash
{
    /** @var array<string, bool> */
    private array $billsOnly = [];

    public function applies(Shift $shift): bool
    {
        return $this->billsOnly[$shift->branch_id] ??= Station::billsOnlyAt($shift->branch_id);
    }

    /**
     * True while the meter has not yet told what this attendant sold for
     * cash: a bills-only station with one of their pump intervals still
     * open (no handover and no closing reading yet). Their bag is unknown
     * until then, so it is never shown as empty or negative.
     */
    public function stillOpen(Shift $shift, string $attendantId): bool
    {
        if (! $this->applies($shift)) {
            return false;
        }
        $open = ShiftAssignment::query()->where('shift_id', $shift->id)->where('attendant_id', $attendantId)
            ->whereNotNull('opening_milli')->whereNull('closing_milli')->pluck('nozzle_id')->unique();
        if ($open->isEmpty()) {
            return false;
        }
        $closed = MeterReading::query()->where('shift_id', $shift->id)->where('kind', MeterReading::CLOSING)
            ->whereIn('nozzle_id', $open)->pluck('nozzle_id')->unique();

        return $open->count() > $closed->count();
    }

    /**
     * Cash owed per currency for one attendant on the shift (all their nozzles).
     *
     * @return array<string, int>
     */
    public function forAttendant(Shift $shift, string $attendantId): array
    {
        $owed = [];
        if (! $this->applies($shift)) {
            return $owed;
        }
        $assignments = ShiftAssignment::query()->where('shift_id', $shift->id)->where('attendant_id', $attendantId)->get();
        foreach ($assignments as $assignment) {
            $row = $this->forAssignment($shift, $assignment);
            if ($row !== null && $row['minor'] > 0) {
                $owed[$row['currency']] = ($owed[$row['currency']] ?? 0) + $row['minor'];
            }
        }

        return $owed;
    }

    /**
     * @return array{milli: int, currency: string, minor: int}|null null when the station records every sale or the interval is still open
     */
    public function forAssignment(Shift $shift, ShiftAssignment $assignment): ?array
    {
        if (! $this->applies($shift) || $assignment->opening_milli === null) {
            return null;
        }

        $closing = $assignment->closing_milli;
        $closedAt = $assignment->ended_at;
        if ($closing === null) {
            $reading = MeterReading::query()->where('shift_id', $shift->id)->where('nozzle_id', $assignment->nozzle_id)->where('kind', MeterReading::CLOSING)->first();
            if ($reading === null) {
                return null;
            }
            $closing = $reading->reading_milli;
            $closedAt = $reading->recorded_at;
        }

        $dispensed = max(0, $closing - $assignment->opening_milli);
        $unrecorded = max(0, $dispensed - $this->recorded($shift, $assignment) - $this->tested($shift, $assignment) - $this->reversed($shift, $assignment));

        $nozzle = Nozzle::query()->whereKey($assignment->nozzle_id)->first(['id', 'fuel_product_id']);
        $price = $nozzle === null ? null : FuelPrice::at($shift->branch_id, $nozzle->fuel_product_id, $closedAt ?? now());
        if ($price === null || $price->selling_price_minor < 1) {
            return ['milli' => $unrecorded, 'currency' => Money::currency(), 'minor' => 0];
        }

        return [
            'milli' => $unrecorded,
            'currency' => $price->currency ?: Money::currency(),
            'minor' => Volume::amount($unrecorded, $price->selling_price_minor),
        ];
    }

    /** Posted sales on this assignment, as Accountability counts them. */
    private function recorded(Shift $shift, ShiftAssignment $assignment): int
    {
        return (int) FuelSale::query()
            ->where('shift_id', $shift->id)
            ->where('status', FuelSale::POSTED)
            ->where('attendant_id', $assignment->attendant_id)
            ->where('nozzle_id', $assignment->nozzle_id)
            ->where(function ($query) use ($assignment) {
                $query->where('assignment_id', $assignment->id)
                    ->orWhere(fn ($fallback) => $fallback->whereNull('assignment_id')->where('sold_at', '>=', $assignment->started_at));
            })
            ->sum('quantity_milli');
    }

    /** Test draws on the nozzle while this attendant held it. */
    private function tested(Shift $shift, ShiftAssignment $assignment): int
    {
        return (int) FuelDraw::query()
            ->where('shift_id', $shift->id)
            ->where('nozzle_id', $assignment->nozzle_id)
            ->where('purpose', FuelDraw::TEST)
            ->whereIn('status', [FuelDraw::APPROVED, FuelDraw::RETURNED])
            ->when($assignment->started_at !== null, fn ($query) => $query->where('occurred_at', '>=', $assignment->started_at))
            ->when($assignment->ended_at !== null, fn ($query) => $query->where('occurred_at', '<=', $assignment->ended_at))
            ->sum('quantity_milli');
    }

    /** Cancelled sales of this assignment whose fuel did leave the nozzle. */
    private function reversed(Shift $shift, ShiftAssignment $assignment): int
    {
        return (int) SaleReversal::query()
            ->join('fuel_sales', 'fuel_sales.id', '=', 'sale_reversals.fuel_sale_id')
            ->where('sale_reversals.shift_id', $shift->id)
            ->where('sale_reversals.status', SaleReversal::APPROVED)
            ->whereNotIn('sale_reversals.type', [SaleReversal::NOT_DISPENSED, SaleReversal::DUPLICATE])
            ->where('fuel_sales.assignment_id', $assignment->id)
            ->sum('fuel_sales.quantity_milli');
    }
}
