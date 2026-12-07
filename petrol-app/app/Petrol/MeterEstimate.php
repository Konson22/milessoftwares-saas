<?php

namespace App\Petrol;

use App\Models\FuelDraw;
use App\Models\FuelSale;
use App\Models\ShiftAssignment;
use App\Models\ShiftBreak;

/**
 * The meter on a nozzle when nobody read it: the last reading the shift
 * knows (the assignment's opening, or the reading at a break) plus the
 * litres recorded since (posted sales of that assignment and approved test
 * draws), counted the way MeteredCash counts them.
 *
 * At a bills-only station this means no unbilled litres in the interval,
 * so nobody is charged cash for fuel the station cannot see. The estimate is
 * flagged on the shift (`reading_estimated`) for a manager to correct.
 */
class MeterEstimate
{
    public const EXCEPTION = 'reading_estimated';

    /** The meter now, for an active assignment: its opening plus what it recorded. */
    public function forAssignment(ShiftAssignment $assignment): int
    {
        return (int) $assignment->opening_milli + $this->recorded($assignment) + $this->drawn($assignment);
    }

    /** The meter on a return from a break: the reading at the break, plus what any cover recorded. */
    public function afterBreak(ShiftBreak $break): int
    {
        $cover = $break->replacement_assignment_id === null ? null : ShiftAssignment::query()->whereKey($break->replacement_assignment_id)->first();
        if ($cover !== null && $cover->isActive()) {
            return max((int) $break->reading_milli, $this->forAssignment($cover));
        }

        return (int) $break->reading_milli;
    }

    private function recorded(ShiftAssignment $assignment): int
    {
        return (int) FuelSale::query()
            ->where('shift_id', $assignment->shift_id)
            ->where('status', FuelSale::POSTED)
            ->where('source', '!=', FuelSale::METERED)
            ->where('attendant_id', $assignment->attendant_id)
            ->where('nozzle_id', $assignment->nozzle_id)
            ->where(function ($query) use ($assignment) {
                $query->where('assignment_id', $assignment->id)
                    ->orWhere(fn ($fallback) => $fallback->whereNull('assignment_id')
                        ->when($assignment->started_at !== null, fn ($q) => $q->where('sold_at', '>=', $assignment->started_at)));
            })
            ->sum('quantity_milli');
    }

    private function drawn(ShiftAssignment $assignment): int
    {
        return (int) FuelDraw::query()
            ->where('shift_id', $assignment->shift_id)
            ->where('nozzle_id', $assignment->nozzle_id)
            ->whereIn('status', [FuelDraw::APPROVED, FuelDraw::RETURNED])
            ->when($assignment->started_at !== null, fn ($query) => $query->where('occurred_at', '>=', $assignment->started_at))
            ->sum('quantity_milli');
    }
}
