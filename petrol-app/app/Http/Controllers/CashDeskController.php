<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\Shift;
use App\Models\User;
use App\Petrol\AttendantCash;
use App\Petrol\Audit;
use App\Petrol\Cashbook;
use App\Petrol\CashierSessions;
use App\Petrol\Currencies;
use App\Petrol\Permissions;
use App\Support\BusinessDate;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The attendant's bag and the cashier's desk.
 *
 * An attendant sells and keeps the cash in their bag. When it is full (the
 * station's bag limit) they hand it to the cashier on duty, who counts it;
 * then they go back to the pump. At the end of the shift they hand in what
 * is left. "My cash" is the attendant's side, "Cash desk" the cashier's.
 */
class CashDeskController extends Controller
{
    use WorksInBranch;

    public function mine(Request $request, AttendantCash $cash): Response
    {
        $shift = $this->open();
        $me = $this->member($request);
        $row = $shift === null ? null : $cash->mine($shift, $me);

        return Inertia::render('cash/mine', [
            'shift' => $shift === null ? null : ['id' => $shift->id, 'number' => $shift->number],
            'cashier' => $this->cashier($shift),
            'me' => $row,
            'handIns' => $shift === null || $row === null ? [] : $cash->handIns($shift, [$row['attendantId']]),
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    /**
     * The cashier's record of a business day: every hand-in by every pump
     * attendant across the day's shifts, and each attendant's totals. Kept
     * after the shift closes, for any day.
     */
    public function records(Request $request, AttendantCash $cash): Response
    {
        $today = BusinessDate::today();
        $date = $request->string('date')->toString();
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || strtotime($date) === false || $date > $today) {
            $date = $today;
        }
        $branchId = $this->branchId();

        $shifts = Shift::query()->where('branch_id', $branchId)->whereDate('business_date', $date)->orderBy('opened_at')->get();
        $cashiers = User::query()->whereIn('id', $shifts->pluck('cashier_user_id')->filter()->unique())->pluck('name', 'id');

        $handIns = [];
        foreach ($shifts as $shift) {
            foreach ($cash->handIns($shift) as $row) {
                $handIns[] = [...$row, 'shift' => $shift->number];
            }
        }
        usort($handIns, fn (array $a, array $b) => strcmp((string) $b['at'], (string) $a['at']));

        return Inertia::render('cash/records', [
            'date' => $date,
            'today' => $today,
            'shifts' => $shifts->map(fn (Shift $shift) => [
                'id' => $shift->id,
                'number' => $shift->number,
                'status' => $shift->status,
                'cashier' => $shift->cashier_user_id === null ? null : ($cashiers[$shift->cashier_user_id] ?? null),
            ])->values(),
            'attendants' => $cash->period($branchId, $date, $date),
            'handIns' => $handIns,
        ]);
    }

    public function desk(Request $request, AttendantCash $cash, Cashbook $cashbook): Response
    {
        $shift = $this->open();
        $me = $this->member($request);
        $handIns = $shift === null ? [] : $cash->handIns($shift);

        return Inertia::render('cash/desk', [
            'shift' => $shift === null ? null : ['id' => $shift->id, 'number' => $shift->number],
            'cashier' => $this->cashier($shift),
            'isCashier' => $shift !== null && $shift->cashier_user_id === $me->id,
            'drawers' => $shift === null ? [] : array_map(fn (array $row) => [
                'currency' => $row['code'],
                'minor' => $cashbook->drawer($shift->id, $row['code']),
            ], app(Currencies::class)->accepted($this->branchId())),
            'attendants' => $shift === null ? [] : $cash->shift($shift),
            'waiting' => array_values(array_filter($handIns, fn (array $row) => $row['status'] === 'pending')),
            'counted' => array_values(array_filter($handIns, fn (array $row) => $row['status'] !== 'pending')),
            'canCount' => $this->canHere(Permissions::CASH_CONFIRM),
            'canReject' => $this->canHere(Permissions::CASH_REJECT),
            'sessions' => $shift === null ? [] : app(CashierSessions::class)->summary($shift),
        ]);
    }

    /**
     * "I am the cashier": the incoming cashier counts the drawer, per
     * currency, in front of the one leaving (audit 2026-12-07, G6). A
     * difference is the outgoing cashier's, raised as an exception. From
     * then on attendants' hand-ins come to the new cashier; hand-ins already
     * waiting stay with the person they were made to.
     */
    public function take(Request $request, Audit $audit, CashierSessions $sessions): RedirectResponse
    {
        $shift = $this->open();
        abort_if($shift === null, 422, 'Open a shift first.');
        $me = $this->member($request);
        $validated = $request->validate([
            'counts' => ['required', 'array', 'min:1'],
            'counts.*.currency' => ['required', 'string', 'size:3'],
            'counts.*.amount' => ['required', Money::anyRule()],
        ]);
        $counts = [];
        foreach ($validated['counts'] as $i => $row) {
            $code = strtoupper($row['currency']);
            app(Currencies::class)->assertAccepted($this->branchId(), $code);
            $counts[$code] = Money::input($row['amount'], $code, "counts.{$i}.amount");
        }
        DB::transaction(function () use ($shift, $me, $audit, $sessions, $counts) {
            $locked = Shift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            $before = $locked->cashier_user_id;
            if ($before === $me->id) {
                return;
            }
            $sessions->handOver($locked, $me, $counts);
            $locked->forceFill(['cashier_user_id' => $me->id, 'cashier_since' => now()])->save();
            $audit->record($me, 'shift.cashier', $locked, ['cashier_user_id' => $before], ['cashier_user_id' => $me->id, 'counted' => $counts], $locked->branch_id);
        });

        return back()->with('success', 'You are the cashier on duty. The drawer starts from what you counted.');
    }

    private function open(): ?Shift
    {
        return Shift::query()->where('branch_id', $this->branchId())->where('status', Shift::OPEN)->first();
    }

    /**
     * @return array{id: string, name: string, since: string|null}|null
     */
    private function cashier(?Shift $shift): ?array
    {
        if ($shift === null || $shift->cashier_user_id === null) {
            return null;
        }
        $name = User::query()->whereKey($shift->cashier_user_id)->value('name');

        return ['id' => $shift->cashier_user_id, 'name' => $name ?? 'Cashier', 'since' => $shift->cashier_since?->toIso8601String()];
    }
}
