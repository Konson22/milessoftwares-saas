<?php

namespace App\Petrol;

use App\Models\CashCarry;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\User;
use App\Support\Money;

/**
 * Drawer cash between shifts (audit 2026-12-07, G5).
 *
 * The cash counted in the drawer at closing does not leave the books: it is
 * carried, per currency, to the next opening. Whoever opens counts the float
 * in; that count is checked against what was carried, and a difference is
 * an exception against the hand-over. Reopening a refused shift cancels its
 * pending carry (the drawer is live again); submitting it again carries the
 * new count.
 */
class CashCarries
{
    public function __construct(private readonly Audit $audit, private readonly ShiftExceptions $exceptions) {}

    /**
     * @param  array<string, int>  $foreign  counted cash per other currency
     */
    public function carry(Shift $shift, int $books, array $foreign, User $by): void
    {
        $counts = [Money::currency() => $books] + $foreign;
        CashCarry::query()->where('from_shift_id', $shift->id)->where('status', CashCarry::PENDING)
            ->whereNotIn('currency', array_keys($counts))->update(['status' => CashCarry::CANCELLED]);
        foreach ($counts as $currency => $minor) {
            $existing = CashCarry::query()->where('from_shift_id', $shift->id)->where('currency', $currency)->first();
            if ($existing !== null && $existing->status === CashCarry::RECEIVED) {
                continue;
            }
            CashCarry::query()->updateOrCreate(
                ['from_shift_id' => $shift->id, 'currency' => $currency],
                ['branch_id' => $shift->branch_id, 'carried_minor' => max(0, $minor), 'status' => CashCarry::PENDING, 'to_shift_id' => null],
            );
        }
        $this->audit->record($by, 'cash.carried', $shift, null, ['carried' => $counts], $shift->branch_id);
    }

    public function cancel(Shift $shift): void
    {
        CashCarry::query()->where('from_shift_id', $shift->id)->where('status', CashCarry::PENDING)->update(['status' => CashCarry::CANCELLED]);
    }

    /** @return array<string, int> what is waiting for the next opening at this branch, per currency */
    public function waiting(string $branchId): array
    {
        return CashCarry::query()->where('branch_id', $branchId)->where('status', CashCarry::PENDING)->get()
            ->groupBy('currency')->map(fn ($rows) => (int) $rows->sum('carried_minor'))->all();
    }

    /**
     * The opener's counted float, per currency, received against what was carried.
     *
     * @param  array<string, int>  $floats
     */
    public function receive(Shift $shift, array $floats, User $by): void
    {
        $pending = CashCarry::query()->where('branch_id', $shift->branch_id)->where('status', CashCarry::PENDING)
            ->where('from_shift_id', '!=', $shift->id)->lockForUpdate()->get();
        if ($pending->isEmpty()) {
            return;
        }
        $carried = $pending->groupBy('currency')->map(fn ($rows) => (int) $rows->sum('carried_minor'))->all();
        foreach ($pending as $row) {
            $row->forceFill(['status' => CashCarry::RECEIVED, 'to_shift_id' => $shift->id, 'received_by' => $by->id, 'received_at' => now()])->save();
        }
        foreach (array_unique([...array_keys($carried), ...array_keys($floats)]) as $currency) {
            $owed = $carried[$currency] ?? 0;
            $counted = $floats[$currency] ?? 0;
            $pending->where('currency', $currency)->first()?->forceFill(['received_minor' => $counted])->save();
            if ($owed === $counted) {
                continue;
            }
            $short = $counted < $owed;
            $this->exceptions->raise($shift->branch_id, $shift, 'carry_difference', $short ? ShiftException::CRITICAL : ShiftException::WARNING,
                'The last closing left '.Money::format($owed, $currency).' in the drawer; '.$by->name.' counted '.Money::format($counted, $currency)
                    .' in as the float of '.$shift->number.'.'.($short ? ' Cash went missing between the shifts.' : ' The float has more than was carried; say where it came from.'),
                $by, 'carry:'.$shift->id.':'.$currency, [
                    'source_type' => 'shift',
                    'source_id' => $shift->id,
                    'expected' => $owed,
                    'actual' => $counted,
                    'unit' => $currency,
                    'evidence' => ['from_shift_ids' => $pending->where('currency', $currency)->pluck('from_shift_id')->values()->all()],
                ]);
        }
    }
}
