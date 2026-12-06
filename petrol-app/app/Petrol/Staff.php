<?php

namespace App\Petrol;

use App\Models\Attendant;
use App\Models\AttendantStation;
use App\Models\CashMovement;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\StaffAdvance;
use App\Models\StaffAttendance;
use App\Models\StaffPayment;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Events\Outbox;

/**
 * Station staff: who came to work, what they were paid, what was advanced.
 *
 * Pay and advances are recorded as pending. A second person, who neither
 * recorded it nor is the one being paid, approves; only then does cash
 * leave the drawer (of the open shift, in that currency) and Finance is
 * told. Paid by bank, nothing leaves the drawer. An advance is recovered
 * from later pay in the same currency, oldest first.
 */
class Staff
{
    public const POSITIONS = ['attendant', 'cashier', 'supervisor', 'manager', 'driver', 'guard', 'cleaner', 'mechanic', 'other'];

    public const BASES = ['none', 'monthly', 'daily'];

    public function __construct(
        private readonly Cashbook $cashbook,
        private readonly Outbox $outbox,
        private readonly Audit $audit,
    ) {}

    /* ---------------------------------------------------------- people */

    /**
     * Staff placed at this station, active ones.
     *
     * @return Collection<int, Attendant>
     */
    public function at(string $branchId)
    {
        $ids = AttendantStation::query()->where('branch_id', $branchId)->where('active', true)->pluck('attendant_id');

        return Attendant::query()->whereIn('id', $ids)->where('active', true)->orderBy('name')->get();
    }

    public function setPay(Attendant $person, string $position, string $basis, ?int $rate, ?string $currency, User $by): Attendant
    {
        if (! in_array($position, self::POSITIONS, true) || ! in_array($basis, self::BASES, true)) {
            throw ValidationException::withMessages(['position' => 'Choose a position and how they are paid.']);
        }
        if ($basis !== 'none' && ($rate === null || $rate < 1 || $currency === null)) {
            throw ValidationException::withMessages(['pay_rate' => 'Enter the pay rate and its currency.']);
        }
        $before = $person->only(['position', 'pay_basis', 'pay_rate_minor', 'pay_currency']);
        $person->forceFill([
            'position' => $position,
            'pay_basis' => $basis,
            'pay_rate_minor' => $basis === 'none' ? null : $rate,
            'pay_currency' => $basis === 'none' ? null : strtoupper((string) $currency),
        ])->save();
        $this->audit->record($by, 'staff.pay_terms', $person, $before, $person->only(['position', 'pay_basis', 'pay_rate_minor', 'pay_currency']), null);

        return $person;
    }

    /* ---------------------------------------------------------- attendance */

    public function mark(string $branchId, Attendant $person, string $date, string $status, ?string $note, User $by): StaffAttendance
    {
        if (! in_array($status, StaffAttendance::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Choose present, late, absent, leave or off.']);
        }
        if (CarbonImmutable::parse($date)->greaterThan(CarbonImmutable::parse(BusinessDate::today()))) {
            throw ValidationException::withMessages(['date' => 'Attendance cannot be recorded for a day that has not come.']);
        }
        $this->placed($branchId, $person);

        return DB::transaction(function () use ($branchId, $person, $date, $status, $note, $by) {
            $row = StaffAttendance::query()->where('attendant_id', $person->id)->whereDate('work_date', $date)->lockForUpdate()->first();
            $before = $row?->only(['status', 'note', 'branch_id']);
            $row ??= new StaffAttendance(['attendant_id' => $person->id, 'work_date' => $date]);
            $row->fill(['branch_id' => $branchId, 'status' => $status, 'note' => $note, 'recorded_by' => $by->id])->save();
            if ($before !== $row->only(['status', 'note', 'branch_id'])) {
                $this->audit->record($by, 'staff.attendance', $row, $before, $row->only(['status', 'note', 'branch_id', 'work_date']), $branchId);
            }

            return $row;
        });
    }

    /**
     * Each person's days over a period: counted by status, and the days they
     * worked a pump on a shift (from the shift records, whether or not the
     * register was filled in).
     *
     * @return list<array<string, mixed>>
     */
    public function attendance(string $branchId, string $from, string $to): array
    {
        $people = $this->at($branchId);
        $rows = StaffAttendance::query()->where('branch_id', $branchId)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->get()->groupBy('attendant_id');
        $pumpDays = ShiftAssignment::query()
            ->join('shifts', 'shifts.id', '=', 'shift_assignments.shift_id')
            ->where('shifts.branch_id', $branchId)
            ->whereDate('shifts.business_date', '>=', $from)->whereDate('shifts.business_date', '<=', $to)
            ->get(['shift_assignments.attendant_id', 'shifts.business_date'])
            ->groupBy('attendant_id')
            ->map(fn ($days) => $days->map(fn ($day) => substr((string) $day->business_date, 0, 10))->unique()->count());

        return $people->map(function (Attendant $person) use ($rows, $pumpDays) {
            $mine = $rows->get($person->id, collect());

            return [
                'id' => $person->id,
                'name' => $person->name,
                'position' => $person->position,
                'present' => $mine->where('status', StaffAttendance::PRESENT)->count(),
                'late' => $mine->where('status', StaffAttendance::LATE)->count(),
                'absent' => $mine->where('status', StaffAttendance::ABSENT)->count(),
                'leave' => $mine->where('status', StaffAttendance::LEAVE)->count(),
                'off' => $mine->where('status', StaffAttendance::OFF)->count(),
                'pumpDays' => (int) $pumpDays->get($person->id, 0),
            ];
        })->values()->all();
    }

    /* ---------------------------------------------------------- advances */

    public function requestAdvance(string $branchId, Attendant $person, int $amount, string $currency, string $paidFrom, string $reason, User $by, ?string $key): StaffAdvance
    {
        $this->placed($branchId, $person);
        $this->paidFrom($paidFrom);
        if ($amount < 1) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount.']);
        }
        app(Currencies::class)->assertAccepted($branchId, $currency);
        if ($key !== null && ($existing = StaffAdvance::query()->where('idempotency_key', $key)->first()) !== null) {
            return $existing;
        }
        $advance = StaffAdvance::query()->create([
            'branch_id' => $branchId,
            'attendant_id' => $person->id,
            'currency' => strtoupper($currency),
            'amount_minor' => $amount,
            'paid_from' => $paidFrom,
            'reason' => $reason,
            'status' => StaffAdvance::PENDING,
            'requested_by' => $by->id,
            'idempotency_key' => $key,
        ]);
        $this->audit->record($by, 'staff.advance_requested', $advance, null, $advance->only(['attendant_id', 'currency', 'amount_minor', 'paid_from']), $branchId);

        return $advance;
    }

    public function approveAdvance(StaffAdvance $advance, User $by, ?string $note): StaffAdvance
    {
        return DB::transaction(function () use ($advance, $by, $note) {
            $locked = StaffAdvance::query()->whereKey($advance->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === StaffAdvance::APPROVED) {
                return $locked;
            }
            $this->undecided($locked->status);
            $this->independent($locked->requested_by, $locked->attendant_id, $by);
            $shiftId = null;
            if ($locked->paid_from === StaffPayment::DRAWER) {
                $shiftId = $this->payOut($locked->branch_id, $locked->currency, $locked->amount_minor, CashMovement::STAFF_ADVANCE,
                    'staff_advance:'.$locked->id, 'Advance: '.$locked->reason, $locked->attendant_id, $by);
                $this->tellFinance('staff_advance:'.$locked->id, $locked->branch_id, $locked->currency, $locked->amount_minor, 'staff_advance',
                    'Staff advance: '.$locked->reason, $by);
            }
            $locked->forceFill([
                'status' => StaffAdvance::APPROVED,
                'shift_id' => $shiftId,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ])->save();
            $this->audit->record($by, 'staff.advance_approved', $locked, ['status' => StaffAdvance::PENDING], ['status' => StaffAdvance::APPROVED, 'amount_minor' => $locked->amount_minor], $locked->branch_id);

            return $locked;
        });
    }

    public function rejectAdvance(StaffAdvance $advance, User $by, string $note): StaffAdvance
    {
        return DB::transaction(function () use ($advance, $by, $note) {
            $locked = StaffAdvance::query()->whereKey($advance->id)->lockForUpdate()->firstOrFail();
            $this->undecided($locked->status);
            $this->independent($locked->requested_by, $locked->attendant_id, $by);
            $locked->forceFill(['status' => StaffAdvance::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record($by, 'staff.advance_rejected', $locked, ['status' => StaffAdvance::PENDING], ['status' => StaffAdvance::REJECTED], $locked->branch_id);

            return $locked;
        });
    }

    /** What a person still owes on approved advances in this currency. */
    public function owed(string $attendantId, string $currency): int
    {
        return (int) StaffAdvance::query()->where('attendant_id', $attendantId)->where('currency', strtoupper($currency))
            ->where('status', StaffAdvance::APPROVED)->get()->sum(fn (StaffAdvance $row) => $row->outstanding());
    }

    /* ---------------------------------------------------------- pay */

    /**
     * Prepare pay for a period. Gross defaults to the person's terms:
     * monthly pays the rate, daily pays the rate for each day present or
     * late. Advances still owed are taken off by default.
     *
     * @param  array{gross?: int|null, advance?: int|null, other?: int|null, currency?: string|null, note?: string|null}  $input
     */
    public function preparePay(string $branchId, Attendant $person, string $from, string $to, string $paidFrom, array $input, User $by, ?string $key): StaffPayment
    {
        $this->placed($branchId, $person);
        $this->paidFrom($paidFrom);
        if ($key !== null && ($existing = StaffPayment::query()->where('idempotency_key', $key)->first()) !== null) {
            return $existing;
        }
        if (CarbonImmutable::parse($to)->lessThan(CarbonImmutable::parse($from))) {
            throw ValidationException::withMessages(['period_to' => 'The period ends before it starts.']);
        }
        $currency = strtoupper((string) ($input['currency'] ?? $person->pay_currency ?? Money::currency()));
        app(Currencies::class)->assertAccepted($branchId, $currency);
        $overlap = StaffPayment::query()->where('attendant_id', $person->id)->whereIn('status', [StaffPayment::PENDING, StaffPayment::APPROVED])
            ->whereDate('period_from', '<=', $to)->whereDate('period_to', '>=', $from)->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['period_from' => $person->name.' already has pay for part of this period.']);
        }
        $days = StaffAttendance::query()->where('attendant_id', $person->id)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)
            ->whereIn('status', StaffAttendance::WORKED)->count();
        $gross = $input['gross'] ?? match (true) {
            $person->pay_basis === 'monthly' && $person->pay_currency === $currency => (int) $person->pay_rate_minor,
            $person->pay_basis === 'daily' && $person->pay_currency === $currency => (int) $person->pay_rate_minor * $days,
            default => null,
        };
        if ($gross === null || $gross < 1) {
            throw ValidationException::withMessages(['gross' => 'Enter the gross pay: '.$person->name.' has no pay rate in '.$currency.'.']);
        }
        $other = max(0, (int) ($input['other'] ?? 0));
        $owed = $this->owed($person->id, $currency);
        $advance = $input['advance'] ?? min($owed, max(0, $gross - $other));
        if ($advance < 0 || $advance > $owed) {
            throw ValidationException::withMessages(['advance' => 'Only '.Money::format($owed, $currency).' of advances is still owed.']);
        }
        $net = $gross - $advance - $other;
        if ($net < 0) {
            throw ValidationException::withMessages(['other' => 'Deductions are more than the gross pay.']);
        }
        $payment = StaffPayment::query()->create([
            'branch_id' => $branchId,
            'attendant_id' => $person->id,
            'period_from' => $from,
            'period_to' => $to,
            'days_present' => $days,
            'currency' => $currency,
            'gross_minor' => $gross,
            'advance_minor' => $advance,
            'other_deductions_minor' => $other,
            'net_minor' => $net,
            'paid_from' => $paidFrom,
            'note' => $input['note'] ?? null,
            'status' => StaffPayment::PENDING,
            'recorded_by' => $by->id,
            'idempotency_key' => $key,
        ]);
        $this->audit->record($by, 'staff.pay_prepared', $payment, null, $payment->only(['attendant_id', 'currency', 'gross_minor', 'advance_minor', 'other_deductions_minor', 'net_minor', 'paid_from']), $branchId);

        return $payment;
    }

    public function approvePay(StaffPayment $payment, User $by, ?string $note): StaffPayment
    {
        return DB::transaction(function () use ($payment, $by, $note) {
            $locked = StaffPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === StaffPayment::APPROVED) {
                return $locked;
            }
            $this->undecided($locked->status);
            $this->independent($locked->recorded_by, $locked->attendant_id, $by);

            // Recover advances oldest first; they must still be owed.
            $left = $locked->advance_minor;
            $advances = StaffAdvance::query()->where('attendant_id', $locked->attendant_id)->where('currency', $locked->currency)
                ->where('status', StaffAdvance::APPROVED)->orderBy('decided_at')->lockForUpdate()->get();
            foreach ($advances as $advance) {
                if ($left === 0) {
                    break;
                }
                $take = min($left, $advance->outstanding());
                if ($take > 0) {
                    $advance->forceFill(['recovered_minor' => $advance->recovered_minor + $take])->save();
                    $left -= $take;
                }
            }
            if ($left > 0) {
                throw ValidationException::withMessages(['payment' => 'Advances owed changed since this pay was prepared. Refuse it and prepare it again.']);
            }

            $shiftId = null;
            if ($locked->paid_from === StaffPayment::DRAWER && $locked->net_minor > 0) {
                $shiftId = $this->payOut($locked->branch_id, $locked->currency, $locked->net_minor, CashMovement::STAFF_PAY,
                    'staff_pay:'.$locked->id, 'Pay '.$locked->period_from->toDateString().' to '.$locked->period_to->toDateString(), $locked->attendant_id, $by);
                $this->tellFinance('staff_pay:'.$locked->id, $locked->branch_id, $locked->currency, $locked->net_minor, 'staff_pay',
                    'Staff pay '.$locked->period_from->toDateString().' to '.$locked->period_to->toDateString(), $by);
            }
            $locked->forceFill([
                'status' => StaffPayment::APPROVED,
                'shift_id' => $shiftId,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ])->save();
            $this->audit->record($by, 'staff.pay_approved', $locked, ['status' => StaffPayment::PENDING], ['status' => StaffPayment::APPROVED, 'net_minor' => $locked->net_minor, 'advance_minor' => $locked->advance_minor], $locked->branch_id);

            return $locked;
        });
    }

    public function rejectPay(StaffPayment $payment, User $by, string $note): StaffPayment
    {
        return DB::transaction(function () use ($payment, $by, $note) {
            $locked = StaffPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $this->undecided($locked->status);
            $this->independent($locked->recorded_by, $locked->attendant_id, $by);
            $locked->forceFill(['status' => StaffPayment::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record($by, 'staff.pay_rejected', $locked, ['status' => StaffPayment::PENDING], ['status' => StaffPayment::REJECTED], $locked->branch_id);

            return $locked;
        });
    }

    /* ---------------------------------------------------------- helpers */

    /** Takes cash out of the open shift's drawer; refuses more than it holds in that currency. */
    private function payOut(string $branchId, string $currency, int $amount, string $kind, string $key, string $note, string $staffId, User $by): string
    {
        $shift = Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->lockForUpdate()->first();
        if ($shift === null) {
            throw ValidationException::withMessages(['paid_from' => 'Paying from the drawer needs an open shift. Open one, or pay by bank.']);
        }
        $held = $this->cashbook->drawer($shift->id, $currency);
        if ($held < $amount) {
            throw ValidationException::withMessages(['paid_from' => 'The drawer holds only '.Money::format($held, $currency).'.']);
        }
        $this->cashbook->move($branchId, $shift->id, $kind, -$amount, $by, $key, $note, ['staff_id' => $staffId], $currency);

        return $shift->id;
    }

    private function tellFinance(string $key, string $branchId, string $currency, int $amount, string $counterpart, string $description, User $by): void
    {
        $this->outbox->record('finance', 'finance.cash.moved', 1, $key, [
            'reference' => $key,
            'branch_id' => $branchId,
            'currency' => $currency,
            'moved_on' => BusinessDate::today(),
            'direction' => 'out',
            'counterpart' => $counterpart,
            'amount_minor' => $amount,
            'description' => $description,
            'expense_account' => null,
            'moved_by' => $by->name,
        ]);
    }

    /** Neither the person who recorded it nor the person paid may approve it. */
    private function independent(string $recordedBy, string $attendantId, User $by): void
    {
        if ($recordedBy === $by->id) {
            throw ValidationException::withMessages(['decision' => 'Someone other than the person who recorded it has to decide.']);
        }
        if (Attendant::query()->whereKey($attendantId)->value('user_id') === $by->id) {
            throw ValidationException::withMessages(['decision' => 'You cannot decide on your own pay or advance.']);
        }
    }

    private function undecided(string $status): void
    {
        if ($status !== StaffPayment::PENDING) {
            throw ValidationException::withMessages(['decision' => 'This was already '.$status.'.']);
        }
    }

    private function paidFrom(string $paidFrom): void
    {
        if (! in_array($paidFrom, [StaffPayment::DRAWER, StaffPayment::BANK], true)) {
            throw ValidationException::withMessages(['paid_from' => 'Pay from the drawer or by bank.']);
        }
    }

    private function placed(string $branchId, Attendant $person): void
    {
        $here = AttendantStation::query()->where('branch_id', $branchId)->where('attendant_id', $person->id)->where('active', true)->exists();
        if (! $here) {
            throw ValidationException::withMessages(['attendant_id' => $person->name.' does not work at this station.']);
        }
    }
}
