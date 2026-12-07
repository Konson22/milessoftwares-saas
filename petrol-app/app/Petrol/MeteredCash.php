<?php

namespace App\Petrol;

use App\Models\FuelDraw;
use App\Models\FuelPrice;
use App\Models\FuelSale;
use App\Models\MeterReading;
use App\Models\Nozzle;
use App\Models\PriceChangeReading;
use App\Models\SaleReversal;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Station;
use App\Support\Money;
use App\Support\Volume;
use Carbon\CarbonImmutable;

/**
 * At a "bills only" station the attendants record only the fuel billed to a
 * customer. Whatever else their meter interval shows was sold for cash, and
 * that cash is theirs to hand in: unrecorded litres at the price in force.
 *
 * Known once the interval has a closing reading (a handover, or the shift's
 * closing readings); until then nothing is counted for it.
 *
 * Where the customer pays the cashier (collection mode "cashier") the
 * attendant only fills the tank: that cash is expected in the cashier's
 * drawer, not in the attendant's bag, and the attendant has nothing to hand in.
 */
class MeteredCash
{
    /** @var array<string, bool> */
    private array $billsOnly = [];

    /** @var array<string, bool> */
    private array $cashier = [];

    public function applies(Shift $shift): bool
    {
        return $this->billsOnly[$shift->branch_id] ??= Station::billsOnlyAt($shift->branch_id);
    }

    /** Customers pay the cashier: the meter's cash is the drawer's, not the attendant's. */
    public function cashierCollects(Shift $shift): bool
    {
        return $this->cashier[$shift->branch_id] ??= Station::query()->where('branch_id', $shift->branch_id)->value('collection_mode') === Station::CASHIER;
    }

    /**
     * Cash the cashier's drawer should hold from the meter, per currency:
     * what was not billed, at a station where customers pay the cashier.
     *
     * @return array<string, int>
     */
    public function forCashier(Shift $shift): array
    {
        $owed = [];
        if (! $this->applies($shift) || ! $this->cashierCollects($shift)) {
            return $owed;
        }
        foreach (ShiftAssignment::query()->where('shift_id', $shift->id)->get() as $assignment) {
            $row = $this->forAssignment($shift, $assignment);
            if ($row !== null && $row['minor'] > 0) {
                $owed[$row['currency']] = ($owed[$row['currency']] ?? 0) + $row['minor'];
            }
        }

        return $owed;
    }

    /**
     * True while the meter has not yet told what this attendant sold for
     * cash: a bills-only station with one of their pump intervals still
     * open (no handover and no closing reading yet). Their bag is unknown
     * until then, so it is never shown as empty or negative.
     */
    public function stillOpen(Shift $shift, string $attendantId): bool
    {
        if (! $this->applies($shift) || $this->cashierCollects($shift)) {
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
        // Customers paid the cashier: the attendant holds none of it.
        if (! $this->applies($shift) || $this->cashierCollects($shift)) {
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
     * Unbilled litres of one assignment interval and their cash, priced per
     * price period: a price change during the shift left a reading on the
     * nozzle (PriceChangeReading), and the litres on each side of it carry
     * their own price (audit 2026-12-07, G1). Metered sales posted for the
     * interval (MeteredSales) are not "recorded" litres: they are this result.
     *
     * @return array{milli: int, currency: string, minor: int, segments: list<array{milli: int, minor: int, price: ?FuelPrice, from: \DateTimeInterface|null, at: \DateTimeInterface}>}|null null when the station records every sale or the interval is still open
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
        $closedAt ??= now();
        $startedAt = $assignment->started_at ?? $shift->opened_at;

        $nozzle = Nozzle::query()->whereKey($assignment->nozzle_id)->first(['id', 'fuel_product_id']);

        // Meter points: the opening, each price change inside the interval, the closing.
        $points = [['milli' => (int) $assignment->opening_milli, 'at' => $startedAt, 'price_id' => null]];
        $changes = PriceChangeReading::query()
            ->where('shift_id', $shift->id)
            ->where('nozzle_id', $assignment->nozzle_id)
            ->when($startedAt !== null, fn ($query) => $query->where('recorded_at', '>', $startedAt))
            ->where('recorded_at', '<', $closedAt)
            ->orderBy('recorded_at')
            ->get();
        foreach ($changes as $change) {
            $last = $points[array_key_last($points)]['milli'];
            $points[] = ['milli' => max($last, min((int) $change->reading_milli, (int) $closing)), 'at' => $change->recorded_at, 'price_id' => $change->price_id];
        }
        $points[] = ['milli' => max($points[array_key_last($points)]['milli'], (int) $closing), 'at' => $closedAt, 'price_id' => null];

        $recorded = $this->recordedRows($shift, $assignment, $closedAt);
        $segments = [];
        $carry = 0;
        $count = count($points) - 1;
        for ($i = 0; $i < $count; $i++) {
            $from = $points[$i];
            $to = $points[$i + 1];
            $first = $i === 0;
            $last = $i === $count - 1;
            $inside = 0;
            foreach ($recorded as $row) {
                $afterStart = $first || $row['at'] === null || $row['at'] >= $from['at'];
                $beforeEnd = $last || ($row['at'] !== null && $row['at'] < $to['at']);
                if ($afterStart && $beforeEnd) {
                    $inside += $row['milli'];
                }
            }
            $dispensed = max(0, $to['milli'] - $from['milli']);
            // Bills timed just after a boundary can belong to the litres before it: carry any excess forward.
            $unrecorded = $dispensed - $inside - $carry;
            $carry = $unrecorded < 0 ? -$unrecorded : 0;
            $unrecorded = max(0, $unrecorded);

            // A period that began at a price change carries that price; the
            // first carries the price at the interval's start (with no change,
            // the price at closing, as before).
            $price = null;
            if ($nozzle !== null) {
                $price = $from['price_id'] !== null
                    ? FuelPrice::query()->whereKey($from['price_id'])->first()
                    : FuelPrice::at($shift->branch_id, $nozzle->fuel_product_id, $count === 1 ? $closedAt : ($from['at'] ?? $closedAt));
            }
            $minor = $price === null || $price->selling_price_minor < 1 ? 0 : Volume::amount($unrecorded, $price->selling_price_minor);
            $segments[] = ['milli' => $unrecorded, 'minor' => $minor, 'price' => $price, 'from' => $from['at'], 'at' => $to['at']];
        }

        $currency = Money::currency();
        foreach ($segments as $segment) {
            if ($segment['price'] !== null) {
                $currency = $segment['price']->currency ?: Money::currency();
            }
        }

        return [
            'milli' => array_sum(array_column($segments, 'milli')),
            'currency' => $currency,
            'minor' => array_sum(array_column($segments, 'minor')),
            'segments' => $segments,
        ];
    }

    /**
     * Litres this interval accounts for other than cash: posted bills (not
     * metered sales), approved test draws, and cancelled sales whose fuel left
     * the nozzle, each with the time it happened.
     *
     * @return list<array{milli: int, at: \DateTimeInterface|null}>
     */
    private function recordedRows(Shift $shift, ShiftAssignment $assignment, \DateTimeInterface $closedAt): array
    {
        $rows = [];
        $sales = FuelSale::query()
            ->where('shift_id', $shift->id)
            ->where('status', FuelSale::POSTED)
            ->where('source', '!=', FuelSale::METERED)
            ->where('attendant_id', $assignment->attendant_id)
            ->where('nozzle_id', $assignment->nozzle_id)
            ->where(function ($query) use ($assignment) {
                $query->where('assignment_id', $assignment->id)
                    ->orWhere(fn ($fallback) => $fallback->whereNull('assignment_id')->where('sold_at', '>=', $assignment->started_at));
            })
            ->get(['quantity_milli', 'sold_at']);
        foreach ($sales as $sale) {
            $rows[] = ['milli' => (int) $sale->quantity_milli, 'at' => $sale->sold_at];
        }

        $draws = FuelDraw::query()
            ->where('shift_id', $shift->id)
            ->where('nozzle_id', $assignment->nozzle_id)
            ->where('purpose', FuelDraw::TEST)
            ->whereIn('status', [FuelDraw::APPROVED, FuelDraw::RETURNED])
            ->when($assignment->started_at !== null, fn ($query) => $query->where('occurred_at', '>=', $assignment->started_at))
            ->when($assignment->ended_at !== null, fn ($query) => $query->where('occurred_at', '<=', $assignment->ended_at))
            ->get(['quantity_milli', 'occurred_at']);
        foreach ($draws as $draw) {
            $rows[] = ['milli' => (int) $draw->quantity_milli, 'at' => $draw->occurred_at];
        }

        $reversed = SaleReversal::query()
            ->join('fuel_sales', 'fuel_sales.id', '=', 'sale_reversals.fuel_sale_id')
            ->where('sale_reversals.shift_id', $shift->id)
            ->where('sale_reversals.status', SaleReversal::APPROVED)
            ->whereNotIn('sale_reversals.type', [SaleReversal::NOT_DISPENSED, SaleReversal::DUPLICATE])
            ->where('fuel_sales.assignment_id', $assignment->id)
            ->where('fuel_sales.source', '!=', FuelSale::METERED)
            ->get(['fuel_sales.quantity_milli', 'fuel_sales.sold_at']);
        foreach ($reversed as $row) {
            $rows[] = ['milli' => (int) $row->quantity_milli, 'at' => $row->sold_at === null ? null : CarbonImmutable::parse($row->sold_at)];
        }

        return $rows;
    }
}
