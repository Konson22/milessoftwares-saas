<?php

namespace App\Petrol;

use App\Models\CashierSession;
use App\Models\CashMovement;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\User;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Cashier sessions (audit 2026-12-07, G6, G15).
 *
 * Whoever holds the drawer holds a session. Taking the desk is a count: the
 * incoming cashier counts every currency in front of the outgoing one; what
 * the drawer should hold minus what was found is the outgoing cashier's
 * difference. It is posted to their session as an adjustment and raised as
 * an exception, so the incoming cashier starts from what they counted and
 * a shortage is never passed on to them.
 */
class CashierSessions
{
    public function __construct(private readonly Cashbook $cash, private readonly Audit $audit, private readonly ShiftExceptions $exceptions) {}

    public function current(string $shiftId): ?CashierSession
    {
        return CashierSession::query()->where('shift_id', $shiftId)->where('status', CashierSession::OPEN)->latest('opened_at')->first();
    }

    /**
     * @param  array<string, int>|null  $opening
     */
    public function open(Shift $shift, string $cashierId, ?array $opening): CashierSession
    {
        return CashierSession::query()->create([
            'branch_id' => $shift->branch_id,
            'shift_id' => $shift->id,
            'cashier_user_id' => $cashierId,
            'opening' => $opening,
            'status' => CashierSession::OPEN,
            'opened_at' => now(),
        ]);
    }

    /** The open session, opening one for the cashier on duty of a shift that began before sessions existed. */
    public function ensure(Shift $shift): CashierSession
    {
        return $this->current($shift->id) ?? CashierSession::query()->create([
            'branch_id' => $shift->branch_id,
            'shift_id' => $shift->id,
            'cashier_user_id' => $shift->cashier_user_id ?? $shift->opened_by,
            'opening' => null,
            'status' => CashierSession::OPEN,
            'opened_at' => $shift->cashier_since ?? $shift->opened_at ?? now(),
        ]);
    }

    /**
     * Hand the desk to $incoming. The shift row is locked by the caller.
     *
     * @param  array<string, int>  $counts  per currency, what the incoming cashier counted
     */
    public function handOver(Shift $shift, User $incoming, array $counts): CashierSession
    {
        $outgoing = $this->ensure($shift);
        if ($outgoing->cashier_user_id === $incoming->id) {
            throw ValidationException::withMessages(['counts' => 'You already hold the desk.']);
        }
        $codes = array_values(array_unique([...array_column(app(Currencies::class)->accepted($shift->branch_id), 'code'), ...array_keys($counts)]));
        $expected = [];
        foreach ($codes as $code) {
            $expected[$code] = $this->cash->drawer($shift->id, $code);
        }
        foreach ($expected as $code => $minor) {
            if (! array_key_exists($code, $counts) && $minor !== 0) {
                throw ValidationException::withMessages(['counts' => 'Count the '.$code.' in the drawer too.']);
            }
        }
        $outgoingName = User::query()->whereKey($outgoing->cashier_user_id)->value('name') ?? 'the last cashier';

        foreach ($expected as $code => $owed) {
            $found = $counts[$code] ?? 0;
            $difference = $found - $owed;
            if ($difference === 0) {
                continue;
            }
            // Booked on the outgoing session: the drawer now matches the count.
            $this->cash->move($shift->branch_id, $shift->id, CashMovement::ADJUSTMENT, $difference, $incoming,
                'session:'.$outgoing->id.':handover:'.$code, 'Desk handover count: '.$outgoingName.' to '.$incoming->name, [], $code);
            $short = $difference < 0;
            $this->exceptions->raise($shift->branch_id, $shift, 'cashier_handover_difference', $short ? ShiftException::CRITICAL : ShiftException::WARNING,
                $outgoingName.' handed the desk to '.$incoming->name.'. The drawer should hold '.Money::format($owed, $code).'; '
                    .Money::format($found, $code).' was counted ('.($short ? 'short ' : 'over ').Money::format(abs($difference), $code).').',
                $incoming, 'handover:'.$outgoing->id.':'.$code, [
                    'source_type' => 'cashier_session',
                    'source_id' => $outgoing->id,
                    'expected' => $owed,
                    'actual' => $found,
                    'unit' => $code,
                    'evidence' => ['cashier_user_id' => $outgoing->cashier_user_id, 'counted_by' => $incoming->id],
                ]);
        }

        $outgoing->forceFill([
            'expected' => $expected,
            'counted' => array_intersect_key($counts + array_fill_keys($codes, 0), $expected),
            'status' => CashierSession::CLOSED,
            'closed_how' => CashierSession::HANDED_OVER,
            'closed_by' => $incoming->id,
            'closed_at' => now(),
        ])->save();
        $this->audit->record($incoming, 'cash.session_handed_over', $outgoing, ['cashier_user_id' => $outgoing->cashier_user_id], [
            'cashier_user_id' => $incoming->id,
            'expected' => $expected,
            'counted' => $counts,
        ], $shift->branch_id);

        return $this->open($shift, $incoming->id, array_intersect_key($counts + array_fill_keys($codes, 0), $expected));
    }

    /**
     * Close the open session with the shift's closing count. The difference
     * is the shift's cash variance (reconciled there), recorded here per person.
     *
     * @param  array<string, int>  $counts
     */
    public function closeWithShift(Shift $shift, array $counts, User $by): void
    {
        $session = $this->ensure($shift);
        $expected = [];
        foreach (array_keys($counts) as $code) {
            $expected[$code] = $this->cash->drawer($shift->id, $code);
        }
        $session->forceFill([
            'expected' => $expected,
            'counted' => $counts,
            'status' => CashierSession::CLOSED,
            'closed_how' => CashierSession::SHIFT_CLOSED,
            'closed_by' => $by->id,
            'closed_at' => now(),
        ])->save();
    }

    /** A refused shift reopens: the cashier on duty holds the drawer again, from the last count. */
    public function reopen(Shift $shift): void
    {
        if ($this->current($shift->id) !== null) {
            return;
        }
        $last = CashierSession::query()->where('shift_id', $shift->id)->latest('closed_at')->first();
        $this->open($shift, $shift->cashier_user_id ?? $shift->opened_by, $last?->counted);
    }

    /**
     * Each session of a shift: per currency, opening, movements in its time,
     * expected and counted (G15 reconciliation per person).
     *
     * @return list<array<string, mixed>>
     */
    public function summary(Shift $shift): array
    {
        $sessions = CashierSession::query()->where('shift_id', $shift->id)->orderBy('opened_at')->get();
        $names = User::query()->whereIn('id', $sessions->pluck('cashier_user_id'))->pluck('name', 'id');
        $books = Money::currency();
        $movements = CashMovement::query()->where('shift_id', $shift->id)->whereIn('cashier_session_id', $sessions->pluck('id'))->get();

        return $sessions->map(function (CashierSession $session) use ($names, $movements, $books) {
            $mine = $movements->where('cashier_session_id', $session->id);
            $codes = array_values(array_unique([...array_keys($session->opening ?? []), ...array_keys($session->expected ?? []),
                ...$mine->map(fn (CashMovement $row) => $row->currency ?: $books)->all()]));

            return [
                'id' => $session->id,
                'cashier' => $names[$session->cashier_user_id] ?? null,
                'openedAt' => $session->opened_at->toIso8601String(),
                'closedAt' => $session->closed_at?->toIso8601String(),
                'closedHow' => $session->closed_how,
                'currencies' => array_map(function (string $code) use ($session, $mine, $books) {
                    $rows = $mine->filter(fn (CashMovement $row) => ($row->currency ?: $books) === $code);

                    return [
                        'currency' => $code,
                        'openingMinor' => $session->opening[$code] ?? null,
                        'inMinor' => (int) $rows->where('amount_minor', '>', 0)->sum('amount_minor'),
                        'outMinor' => (int) -$rows->where('amount_minor', '<', 0)->sum('amount_minor'),
                        'expectedMinor' => $session->expected[$code] ?? null,
                        'countedMinor' => $session->counted[$code] ?? null,
                        'differenceMinor' => isset($session->expected[$code], $session->counted[$code]) ? $session->counted[$code] - $session->expected[$code] : null,
                    ];
                }, $codes),
            ];
        })->values()->all();
    }
}
