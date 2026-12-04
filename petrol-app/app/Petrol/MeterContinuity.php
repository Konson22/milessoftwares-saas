<?php

namespace App\Petrol;

use App\Models\MeterReading;
use App\Models\Nozzle;
use App\Models\NozzleEvent;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Station;
use App\Models\User;
use App\Support\Volume;

/**
 * The meter on a nozzle only moves forward between shifts unless someone
 * records why (a reset, a replacement, a rollover, a calibration). An
 * opening that does not start where the last closing ended is a gap: fuel
 * may have left the nozzle while no shift was counting, or the meter was
 * changed without a record. The opening is kept as read, so the station can
 * trade, and the gap is an exception that stays until someone settles it.
 */
class MeterContinuity
{
    public function __construct(private readonly ShiftExceptions $exceptions) {}

    /**
     * Where the next opening should start, and how that was worked out.
     *
     * @return array{milli: ?int, basis: string, reading_id: ?string, event_id: ?string}
     */
    public function expected(string $nozzleId, ?string $exceptShiftId = null): array
    {
        $closing = MeterReading::query()
            ->where('nozzle_id', $nozzleId)
            ->where('kind', MeterReading::CLOSING)
            ->when($exceptShiftId !== null, fn ($query) => $query->where('shift_id', '!=', $exceptShiftId))
            ->orderByDesc('recorded_at')
            ->first();
        $opening = MeterReading::query()
            ->where('nozzle_id', $nozzleId)
            ->where('kind', MeterReading::OPENING)
            ->when($exceptShiftId !== null, fn ($query) => $query->where('shift_id', '!=', $exceptShiftId))
            ->orderByDesc('recorded_at')
            ->first();

        $last = $closing;
        $basis = 'closing';
        // A later shift opened on this nozzle and never closed it.
        if ($opening !== null && ($closing === null || $opening->recorded_at->gt($closing->recorded_at))
            && $opening->shift_id !== $closing?->shift_id) {
            $last = $opening;
            $basis = 'unclosed_opening';
        }

        $event = NozzleEvent::query()
            ->where('nozzle_id', $nozzleId)
            ->whereNotNull('approved_at')
            ->when($last !== null, fn ($query) => $query->where('effective_at', '>=', $last->recorded_at))
            ->when($exceptShiftId !== null, fn ($query) => $query->where(fn ($q) => $q->whereNull('shift_id')->orWhere('shift_id', '!=', $exceptShiftId)))
            ->orderByDesc('effective_at')
            ->first();
        if ($event !== null) {
            return ['milli' => (int) $event->next_milli, 'basis' => 'event', 'reading_id' => $last?->id, 'event_id' => $event->id];
        }
        if ($last === null) {
            return ['milli' => null, 'basis' => 'new', 'reading_id' => null, 'event_id' => null];
        }

        return ['milli' => $last->reading_milli, 'basis' => $basis, 'reading_id' => $last->id, 'event_id' => null];
    }

    /**
     * Check the opening just written for a shift.
     */
    public function check(Shift $shift, Nozzle $nozzle, int $openingMilli, array $expected, User $by): ?ShiftException
    {
        if ($expected['basis'] === 'new' || $expected['milli'] === null) {
            return null;
        }
        $label = $nozzle->code ?? $nozzle->name ?? 'Nozzle';

        if ($expected['basis'] === 'unclosed_opening') {
            // The previous shift on this nozzle never recorded a closing:
            // what it dispensed is unknown, so the gap cannot be measured.
            $this->exceptions->raise($shift->branch_id, $shift, 'meter_missing_closing', ShiftException::WARNING,
                $label.' has no closing reading from its previous shift. Litres dispensed before this opening are not accounted for.',
                $by, 'meter_missing_closing:'.$expected['reading_id'], [
                    'source_type' => 'meter_reading',
                    'source_id' => $expected['reading_id'],
                    'nozzle_id' => $nozzle->id,
                    'expected' => $expected['milli'],
                    'actual' => $openingMilli,
                    'unit' => ShiftException::LITRES,
                ]);
        }

        $gap = $openingMilli - $expected['milli'];
        $tolerance = Station::query()->where('branch_id', $shift->branch_id)->first()?->tolerances()->meterGap() ?? 0;
        $key = 'meter_gap:'.$shift->id.':'.$nozzle->id;
        if (abs($gap) <= $tolerance) {
            // A corrected opening that now matches keeps its exception, with
            // the new figures, for a reviewer to close.
            if (ShiftException::query()->where('dedupe_key', $key)->exists()) {
                return $this->exceptions->raise($shift->branch_id, $shift, 'meter_gap', ShiftException::WARNING,
                    $label.' opening was corrected to '.Volume::toLitres($openingMilli).' L and now matches the last reading.',
                    $by, $key, ['nozzle_id' => $nozzle->id, 'expected' => $expected['milli'], 'actual' => $openingMilli, 'unit' => ShiftException::LITRES]);
            }

            return null;
        }
        $direction = $gap > 0
            ? 'is '.Volume::toLitres($gap).' L above where the meter last stopped. Fuel may have been dispensed between shifts.'
            : 'is '.Volume::toLitres(-$gap).' L below where the meter last stopped, with no reset or replacement recorded.';

        return $this->exceptions->raise($shift->branch_id, $shift, 'meter_gap', ShiftException::CRITICAL,
            $label.' opened at '.Volume::toLitres($openingMilli).' L, which '.$direction,
            $by, $key, [
                'source_type' => 'nozzle',
                'source_id' => $nozzle->id,
                'nozzle_id' => $nozzle->id,
                'expected' => $expected['milli'],
                'actual' => $openingMilli,
                'unit' => ShiftException::LITRES,
                'evidence' => array_filter([
                    'basis' => $expected['basis'],
                    'previous_reading_id' => $expected['reading_id'],
                    'event_id' => $expected['event_id'],
                ]),
            ]);
    }
}
