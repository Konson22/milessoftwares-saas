<?php

namespace App\Petrol;

use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Station;
use App\Models\StockMovement;
use App\Models\Tank;
use App\Models\TankChart;
use App\Models\TankMeasurement;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Volume;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Events\Outbox;

/**
 * A dip is evidence. It stores the book quantity beside the physical
 * quantity, under the tank lock, and does not post a stock movement.
 *
 * Posting the adjustment later moves stock by the variance as it stood at
 * the dip: sales and deliveries recorded since then are already in the
 * book, so recomputing against today's book would erase the difference.
 */
class Measurements
{
    public function __construct(
        private readonly Calibration $charts,
        private readonly ShiftExceptions $exceptions,
        private readonly Audit $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array{method: string, litres: ?string, depth_mm: ?int, water_mm: ?int, temperature_c: ?string, notes: ?string, evidence: ?string}  $input
     */
    public function record(Tank $tank, array $input, User $by, ?string $shiftId): TankMeasurement
    {
        return DB::transaction(function () use ($tank, $input, $by, $shiftId) {
            $locked = Tank::query()->whereKey($tank->id)->lockForUpdate()->firstOrFail();
            $chart = null;
            $method = $input['method'];
            if ($method === TankMeasurement::DIPSTICK) {
                $chart = TankChart::query()->where('tank_id', $locked->id)->where('status', TankChart::ACTIVE)->first();
                if ($chart === null || $input['depth_mm'] === null) {
                    throw ValidationException::withMessages(['depth_mm' => 'A dipstick reading needs a depth and an active calibration chart.']);
                }
                $measured = $this->charts->volumeAt($chart, $input['depth_mm']);
            } else {
                if ($input['litres'] === null || $input['litres'] === '') {
                    throw ValidationException::withMessages(['litres' => 'Enter the measured litres.']);
                }
                try {
                    $measured = Volume::toMilli($input['litres']);
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(['litres' => $e->getMessage()]);
                }
            }
            if ($measured < 0 || $measured > $locked->capacity_milli) {
                throw ValidationException::withMessages(['litres' => 'The reading is outside the tank capacity.']);
            }

            $waterMilli = null;
            if ($input['water_mm'] !== null && $chart !== null) {
                try {
                    $waterMilli = $this->charts->volumeAt($chart, $input['water_mm']);
                } catch (ValidationException) {
                    $waterMilli = null;
                }
            }

            $measurement = TankMeasurement::query()->create([
                'branch_id' => $locked->branch_id,
                'tank_id' => $locked->id,
                'chart_id' => $chart?->id,
                'shift_id' => $shiftId,
                'method' => $method,
                'depth_mm' => $input['depth_mm'],
                'temperature_c' => $input['temperature_c'],
                'water_mm' => $input['water_mm'],
                'water_milli' => $waterMilli,
                'measured_milli' => $measured,
                'book_milli' => $locked->quantity_milli,
                'variance_milli' => $measured - $locked->quantity_milli,
                'status' => TankMeasurement::RECORDED,
                'measured_by' => $by->id,
                'measured_at' => now(),
                'notes' => $input['notes'],
                'evidence' => $input['evidence'],
                'count_position' => $this->countsPosted($locked->id),
            ]);
            $this->flagWater($locked, $input['water_mm'], $by);
            $this->flagVariance($locked, $measurement, $by);
            $this->audit->record($by, 'tank.measured', $measurement, null, [
                'measured_milli' => $measured,
                'book_milli' => $locked->quantity_milli,
            ], $locked->branch_id);

            return $measurement;
        });
    }

    /**
     * @param  array{method: string, litres: ?string, depth_mm: ?int, water_mm: ?int, temperature_c: ?string, notes: ?string, evidence: ?string}  $input
     */
    public function correct(TankMeasurement $measurement, array $input, User $by): TankMeasurement
    {
        $tank = Tank::query()->whereKey($measurement->tank_id)->firstOrFail();
        $created = $this->record($tank, $input, $by, $measurement->shift_id);
        $created->forceFill(['correction_of' => $measurement->id, 'notes' => trim(($input['notes'] ?? '').' Correction of an earlier reading')])->save();

        return $created;
    }

    public function verify(TankMeasurement $measurement, User $by): TankMeasurement
    {
        if ($measurement->measured_by === $by->id) {
            throw ValidationException::withMessages(['measurement' => 'Someone else has to verify a reading you recorded.']);
        }
        if ($measurement->status !== TankMeasurement::RECORDED) {
            throw ValidationException::withMessages(['measurement' => 'This reading is not waiting for verification.']);
        }
        $measurement->forceFill([
            'status' => TankMeasurement::VERIFIED,
            'verified_by' => $by->id,
            'verified_at' => now(),
        ])->save();
        $this->audit->record($by, 'tank.measurement.verified', $measurement, null, ['status' => TankMeasurement::VERIFIED], $measurement->branch_id);

        return $measurement;
    }

    /**
     * The only path from a dip to the stock ledger. The dip itself stays as recorded.
     */
    public function postAdjustment(TankMeasurement $measurement, User $by, string $reason): TankMeasurement
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the book is being adjusted to this dip.']);
        }

        return DB::transaction(function () use ($measurement, $by, $reason) {
            $locked = TankMeasurement::query()->whereKey($measurement->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === TankMeasurement::APPROVED) {
                return $locked;
            }
            if ($locked->status !== TankMeasurement::VERIFIED) {
                throw ValidationException::withMessages(['measurement' => 'Verify the reading before posting it to stock.']);
            }
            if ($locked->measured_by === $by->id) {
                throw ValidationException::withMessages(['measurement' => 'Someone else has to post an adjustment for a reading you took.']);
            }
            if (StockMovement::query()->where('idempotency_key', 'count:'.$locked->id)->exists()) {
                return $locked;
            }
            $tank = Tank::query()->whereKey($locked->tank_id)->lockForUpdate()->firstOrFail();
            if ($locked->count_position !== null && $this->countsPosted($tank->id) > $locked->count_position) {
                throw ValidationException::withMessages(['measurement' => 'A later dip was already posted to this tank. Take a new dip instead of posting this one.']);
            }
            // The difference found at the dip, not against today's book.
            $variance = (int) $locked->variance_milli;
            if ($tank->quantity_milli + $variance < 0) {
                throw ValidationException::withMessages(['measurement' => 'Posting this dip would take the tank below zero. Check the sales recorded since the dip.']);
            }
            if ($variance !== 0) {
                $tank->quantity_milli += $variance;
                $tank->save();
                $movement = StockMovement::query()->create([
                    'branch_id' => $tank->branch_id,
                    'tank_id' => $tank->id,
                    'kind' => StockMovement::COUNT,
                    'quantity_milli' => $variance,
                    'unit_cost_minor' => $tank->average_cost_minor,
                    'reference_type' => TankMeasurement::class,
                    'reference_id' => $locked->id,
                    'idempotency_key' => 'count:'.$locked->id,
                    'notes' => mb_substr('Approved dip adjustment: '.$reason, 0, 250),
                    'created_by' => $by->id,
                    'occurred_at' => now(),
                ]);
                $amount = Volume::amount($variance, $tank->average_cost_minor);
                if ($amount !== 0) {
                    $this->outbox->record('finance', 'finance.stock.adjusted', 1, 'stock_adjustment:count:'.$movement->id, [
                        'reference' => $tank->code,
                        'branch_id' => $tank->branch_id,
                        'currency' => Money::currency(),
                        'adjusted_on' => BusinessDate::today(),
                        'kind' => 'count',
                        'amount_minor' => $amount,
                        'reason' => 'Approved dip '.$tank->name,
                        'lines' => [[
                            'description' => $tank->name,
                            'quantity' => (float) Volume::toLitres($variance),
                            'amount_minor' => $amount,
                        ]],
                    ]);
                }
            }
            $locked->forceFill([
                'status' => TankMeasurement::APPROVED,
                'approved_by' => $by->id,
                'approved_at' => now(),
                'adjustment_milli' => $variance,
                'adjustment_reason' => mb_substr($reason, 0, 250),
            ])->save();
            $this->audit->record($by, 'tank.adjusted', $locked, ['book_milli' => $tank->quantity_milli - $variance], [
                'book_milli' => $tank->quantity_milli,
                'adjustment_milli' => $variance,
                'variance_at_dip_milli' => $locked->variance_milli,
                'reason' => $reason,
            ], $tank->branch_id);

            return $locked;
        });
    }

    public function clearWater(Tank $tank, User $by, string $note): Tank
    {
        $flaggedBy = TankMeasurement::query()
            ->where('tank_id', $tank->id)
            ->whereNotNull('water_mm')
            ->latest('measured_at')
            ->value('measured_by');
        if ($flaggedBy === $by->id) {
            throw ValidationException::withMessages(['note' => 'Someone other than the person who measured the water has to clear the hold.']);
        }
        $tank->forceFill(['water_alert' => false])->save();
        $this->audit->record($by, 'tank.water.cleared', $tank, ['water_alert' => true], ['water_alert' => false, 'note' => $note], $tank->branch_id);

        return $tank;
    }

    private function flagWater(Tank $tank, ?int $waterMm, User $by): void
    {
        if ($waterMm === null) {
            return;
        }
        $limit = Station::query()->where('branch_id', $tank->branch_id)->value('water_alert_mm');
        if ($limit === null || $waterMm < (int) $limit) {
            return;
        }
        $tank->forceFill(['water_alert' => true])->save();
        $shift = Shift::query()->where('branch_id', $tank->branch_id)->where('status', Shift::OPEN)->first();
        $this->exceptions->raise(
            $tank->branch_id,
            $shift,
            'water',
            ShiftException::CRITICAL,
            $tank->code.' has '.$waterMm.' mm of water, above the station limit of '.$limit.' mm. Dispensing is held until a supervisor clears the tank.',
            $by,
            'water:'.$tank->id.':'.($shift?->id ?? now()->format('Y-m-d')),
            ['source_type' => 'tank', 'source_id' => $tank->id, 'tank_id' => $tank->id, 'expected' => (int) $limit, 'actual' => $waterMm, 'unit' => 'mm'],
        );
    }

    /**
     * A dip further from the book than the station accepts opens a tank
     * exception. It stays open whether or not the adjustment is posted:
     * posting corrects the book, it does not explain the loss.
     */
    private function flagVariance(Tank $tank, TankMeasurement $measurement, User $by): void
    {
        $tolerance = Station::query()->where('branch_id', $tank->branch_id)->first()?->tolerances()
            ?? Tolerances::from(null);
        if (abs($measurement->variance_milli) <= $tolerance->dip($measurement->book_milli)) {
            return;
        }
        $shift = $measurement->shift_id === null ? null : Shift::query()->whereKey($measurement->shift_id)->first();
        $this->exceptions->raise(
            $tank->branch_id,
            $shift,
            'tank_variance',
            ShiftException::CRITICAL,
            $tank->code.' dip shows '.Volume::toLitres($measurement->measured_milli).' L against '.Volume::toLitres($measurement->book_milli).' L on the books.',
            $by,
            'tank_variance:'.($measurement->correction_of ?? $measurement->id),
            [
                'source_type' => 'tank_measurement',
                'source_id' => $measurement->id,
                'tank_id' => $tank->id,
                'expected' => $measurement->book_milli,
                'actual' => $measurement->measured_milli,
                'unit' => ShiftException::LITRES,
            ],
        );
    }

    private function countsPosted(string $tankId): int
    {
        return StockMovement::query()->where('tank_id', $tankId)->where('kind', StockMovement::COUNT)->count();
    }
}
