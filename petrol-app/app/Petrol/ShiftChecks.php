<?php

namespace App\Petrol;

use App\Models\Device;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Station;
use App\Models\User;
use App\Support\Money;
use App\Support\Volume;

/**
 * What a closing has to explain: litres the meters show against litres
 * accounted for (sales, approved tests, dispensed sales later reversed),
 * and the cash counted against the cash expected, per currency.
 *
 * A difference inside the station's tolerance is shown but needs nobody.
 * Above it, an exception is opened (or updated, never duplicated). Running
 * the checks again after a correction updates the figures; it never closes
 * an exception on its own.
 */
class ShiftChecks
{
    public function __construct(
        private readonly Reconciliation $reconciliation,
        private readonly ShiftExceptions $exceptions,
        private readonly AttendantCash $attendantCash,
    ) {}

    public function run(Shift $shift, User $by): void
    {
        $shift->unsetRelation('readings')->unsetRelation('sales')->unsetRelation('assignments');
        $tolerances = Station::query()->where('branch_id', $shift->branch_id)->first()?->tolerances() ?? Tolerances::from(null);
        $figures = $this->reconciliation->detail($shift);

        foreach ($figures['nozzles'] as $row) {
            if ($row['dispensed'] === null) {
                continue;
            }
            $accounted = $row['sold'] + $row['tested'] + $row['reversed'];
            $difference = $row['dispensed'] - $accounted;
            $key = 'fuel_variance:'.$shift->id.':'.$row['nozzle_id'];
            $facts = [
                'source_type' => 'nozzle',
                'source_id' => $row['nozzle_id'],
                'nozzle_id' => $row['nozzle_id'],
                'expected' => $accounted,
                'actual' => $row['dispensed'],
                'unit' => ShiftException::LITRES,
                'evidence' => [
                    'opening_milli' => $row['opening'],
                    'closing_milli' => $row['closing'],
                    'sold_milli' => $row['sold'],
                    'tested_milli' => $row['tested'],
                    'reversed_dispensed_milli' => $row['reversed'],
                ],
            ];
            // Bills-only: litres beyond the bills were sold for cash, and the
            // attendant's cash count carries them. Only bills above the meter are wrong.
            $inside = $figures['billsOnly']
                ? $difference >= -$tolerances->fuel($row['dispensed'])
                : abs($difference) <= $tolerances->fuel($row['dispensed']);
            if ($inside) {
                if (ShiftException::query()->where('dedupe_key', $key)->exists()) {
                    $this->exceptions->raise($shift->branch_id, $shift, 'fuel_variance', ShiftException::WARNING,
                        $row['code'].': the corrected figures are now inside the station tolerance.', $by, $key, $facts);
                }

                continue;
            }
            $what = $difference > 0
                ? Volume::toLitres($difference).' L more than the sales, tests and reversals recorded'
                : Volume::toLitres(-$difference).' L less than the sales recorded';
            $this->exceptions->raise($shift->branch_id, $shift, 'fuel_variance', ShiftException::CRITICAL,
                $row['code'].' metered '.Volume::toLitres($row['dispensed']).' L, '.$what.'.', $by, $key, $facts);
        }

        // Phones that said, since the shift opened, that they still hold
        // unsent items: their sales are not in these figures yet.
        $holding = Device::query()
            ->where('branch_id', $shift->branch_id)
            ->where('pending_count', '>', 0)
            ->where('last_seen_at', '>=', $shift->opened_at)
            ->get();
        if ($holding->isNotEmpty()) {
            $this->exceptions->raise($shift->branch_id, $shift, 'offline_pending', ShiftException::WARNING,
                $holding->count().' phone(s) still held '.$holding->sum('pending_count').' unsent item(s) when last heard from. Sales on them are not in this closing.',
                $by, 'offline_pending:'.$shift->id, [
                    'source_type' => 'shift',
                    'source_id' => $shift->id,
                    'expected' => 0,
                    'actual' => (int) $holding->sum('pending_count'),
                    'unit' => 'count',
                    'evidence' => ['devices' => $holding->pluck('id')->all()],
                ]);
        }

        // Cash still in an attendant's bag at closing never reached the drawer:
        // it is not in the drawer count, so it has to be explained.
        foreach ($this->attendantCash->shift($shift) as $attendant) {
            foreach ($attendant['currencies'] as $row) {
                $key = 'attendant_cash_held:'.$shift->id.':'.$attendant['attendantId'].':'.$row['currency'];
                if ($row['heldMinor'] <= 0 && ! ShiftException::query()->where('dedupe_key', $key)->exists()) {
                    continue;
                }
                $this->exceptions->raise($shift->branch_id, $shift, 'attendant_cash_held',
                    $row['heldMinor'] > 0 ? ShiftException::CRITICAL : ShiftException::WARNING,
                    $row['heldMinor'] > 0
                        ? $attendant['name'].' has '.Money::format($row['heldMinor'], $row['currency']).' of cash sales that was neither handed in nor counted at closing.'
                        : $attendant['name']."'s ".$row['currency'].' cash is now all handed in.',
                    $by, $key, [
                        'source_type' => 'attendant',
                        'source_id' => $attendant['attendantId'],
                        'attendant_id' => $attendant['attendantId'],
                        'expected' => 0,
                        'actual' => $row['heldMinor'],
                        'unit' => $row['currency'],
                        'evidence' => [
                            'cash_sold_minor' => $row['cashSoldMinor'],
                            'handed_in_minor' => $row['handedInMinor'],
                            'counted_at_close_minor' => $row['countedAtCloseMinor'],
                            'short_at_count_minor' => $row['shortMinor'],
                        ],
                    ]);
            }
        }

        foreach ($figures['cashByCurrency'] as $row) {
            if ($row['counted_minor'] === null) {
                continue;
            }
            $difference = $row['counted_minor'] - $row['expected_minor'];
            $key = 'cash_variance:'.$shift->id.':'.$row['currency'];
            $facts = [
                'source_type' => 'shift',
                'source_id' => $shift->id,
                'expected' => $row['expected_minor'],
                'actual' => $row['counted_minor'],
                'unit' => $row['currency'],
            ];
            if (abs($difference) <= $tolerances->cash($row['currency'])) {
                if (ShiftException::query()->where('dedupe_key', $key)->exists()) {
                    $this->exceptions->raise($shift->branch_id, $shift, 'cash_variance', ShiftException::WARNING,
                        $row['currency'].' cash count now matches within the station tolerance.', $by, $key, $facts);
                }

                continue;
            }
            $this->exceptions->raise($shift->branch_id, $shift, 'cash_variance', ShiftException::WARNING,
                $row['currency'].' cash counted '.Money::format($row['counted_minor'], $row['currency']).' against '
                    .Money::format($row['expected_minor'], $row['currency']).' expected ('.($difference < 0 ? 'short ' : 'over ')
                    .Money::format(abs($difference), $row['currency']).').',
                $by, $key, $facts);
        }
    }
}
