<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\Attendant;
use App\Models\AttendantStation;
use App\Models\ShiftAssignment;
use App\Models\StaffAdvance;
use App\Models\StaffAttendance;
use App\Models\StaffPayment;
use App\Models\User;
use App\Petrol\Currencies;
use App\Petrol\Permissions;
use App\Petrol\Staff;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Attendance, pay and advances for the people of one station.
 */
class StaffDeskController extends Controller
{
    use WorksInBranch;

    public function attendance(Request $request, Staff $staff): Response
    {
        $branchId = $this->branchId();
        $date = $request->validate(['date' => ['nullable', 'date']])['date'] ?? BusinessDate::today();
        $marks = StaffAttendance::query()->where('branch_id', $branchId)->whereDate('work_date', $date)->get()->keyBy('attendant_id');
        $onPump = ShiftAssignment::query()->join('shifts', 'shifts.id', '=', 'shift_assignments.shift_id')
            ->where('shifts.branch_id', $branchId)->whereDate('shifts.business_date', $date)
            ->distinct()->pluck('shift_assignments.attendant_id')->flip();
        $monthStart = CarbonImmutable::parse($date)->startOfMonth()->toDateString();

        return Inertia::render('staff/attendance', [
            'date' => $date,
            'today' => BusinessDate::today(),
            'people' => $staff->at($branchId)->map(fn (Attendant $person) => [
                'id' => $person->id,
                'name' => $person->name,
                'position' => $person->position,
                'status' => $marks->get($person->id)?->status,
                'note' => $marks->get($person->id)?->note,
                'onPump' => $onPump->has($person->id),
            ])->values(),
            'month' => ['from' => $monthStart, 'to' => $date, 'rows' => $staff->attendance($branchId, $monthStart, $date)],
            'canMark' => $this->canHere(Permissions::STAFF_ATTENDANCE),
        ]);
    }

    public function mark(Request $request, Staff $staff): RedirectResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.attendant_id' => ['required', 'uuid'],
            'entries.*.status' => ['nullable', Rule::in(StaffAttendance::STATUSES)],
            'entries.*.note' => ['nullable', 'string', 'max:200'],
        ]);
        $by = $this->member($request);
        $saved = 0;
        foreach ($validated['entries'] as $entry) {
            if (($entry['status'] ?? null) === null) {
                continue;
            }
            $person = Attendant::query()->whereKey($entry['attendant_id'])->firstOrFail();
            $staff->mark($this->branchId(), $person, $validated['date'], $entry['status'], $this->text($entry['note'] ?? null), $by);
            $saved++;
        }

        return back()->with('success', "Attendance saved for {$saved} ".($saved === 1 ? 'person' : 'people').'.');
    }

    public function pay(Request $request, Staff $staff): Response
    {
        $branchId = $this->branchId();
        $people = $staff->at($branchId);
        $currencies = app(Currencies::class)->acceptedCodes($branchId);
        $names = $people->pluck('name', 'id');
        $userNames = fn (array $ids) => User::query()->whereIn('id', array_filter($ids))->pluck('name', 'id');
        $advances = StaffAdvance::query()->where('branch_id', $branchId)->latest()->limit(60)->get();
        $payments = StaffPayment::query()->where('branch_id', $branchId)->latest()->limit(60)->get();
        $who = $userNames([...$advances->pluck('requested_by'), ...$advances->pluck('decided_by'), ...$payments->pluck('recorded_by'), ...$payments->pluck('decided_by')]);
        $me = $this->member($request);
        $today = CarbonImmutable::parse(BusinessDate::today());

        return Inertia::render('staff/pay', [
            'people' => $people->map(fn (Attendant $person) => [
                'id' => $person->id,
                'name' => $person->name,
                'position' => $person->position,
                'basis' => $person->pay_basis,
                'rateMinor' => $person->pay_rate_minor === null ? null : (int) $person->pay_rate_minor,
                'currency' => $person->pay_currency,
                'owed' => collect($currencies)->map(fn (string $code) => ['currency' => $code, 'minor' => $staff->owed($person->id, $code)])
                    ->filter(fn (array $row) => $row['minor'] > 0)->values(),
            ])->values(),
            'advances' => $advances->map(fn (StaffAdvance $row) => [
                'id' => $row->id,
                'person' => $names[$row->attendant_id] ?? Attendant::query()->whereKey($row->attendant_id)->value('name'),
                'currency' => $row->currency,
                'amountMinor' => $row->amount_minor,
                'recoveredMinor' => $row->recovered_minor,
                'paidFrom' => $row->paid_from,
                'reason' => $row->reason,
                'status' => $row->status,
                'requestedBy' => $who[$row->requested_by] ?? null,
                'decidedBy' => $row->decided_by === null ? null : ($who[$row->decided_by] ?? null),
                'decisionNote' => $row->decision_note,
                'mine' => $row->requested_by === $me->id,
                'at' => $row->created_at?->toIso8601String(),
            ]),
            'payments' => $payments->map(fn (StaffPayment $row) => [
                'id' => $row->id,
                'person' => $names[$row->attendant_id] ?? Attendant::query()->whereKey($row->attendant_id)->value('name'),
                'from' => $row->period_from->toDateString(),
                'to' => $row->period_to->toDateString(),
                'days' => $row->days_present,
                'currency' => $row->currency,
                'grossMinor' => $row->gross_minor,
                'advanceMinor' => $row->advance_minor,
                'otherMinor' => $row->other_deductions_minor,
                'netMinor' => $row->net_minor,
                'paidFrom' => $row->paid_from,
                'status' => $row->status,
                'note' => $row->note,
                'recordedBy' => $who[$row->recorded_by] ?? null,
                'decidedBy' => $row->decided_by === null ? null : ($who[$row->decided_by] ?? null),
                'decisionNote' => $row->decision_note,
                'mine' => $row->recorded_by === $me->id,
            ]),
            'period' => ['from' => $today->startOfMonth()->toDateString(), 'to' => $today->endOfMonth()->toDateString()],
            'positions' => Staff::POSITIONS,
            'currencies' => $currencies,
            'books' => Money::currency(),
            'idempotencyKey' => (string) Str::uuid(),
            'canPay' => $this->canHere(Permissions::STAFF_PAY),
            'canApprove' => $this->canHere(Permissions::STAFF_APPROVE),
        ]);
    }

    public function terms(Request $request, Attendant $attendant, Staff $staff): RedirectResponse
    {
        $this->here($attendant);
        $validated = $request->validate([
            'position' => ['required', Rule::in(Staff::POSITIONS)],
            'pay_basis' => ['required', Rule::in(Staff::BASES)],
            'pay_rate' => ['nullable', Money::anyRule()],
            'pay_currency' => ['nullable', 'string', 'size:3'],
        ]);
        $currency = isset($validated['pay_currency']) ? strtoupper($validated['pay_currency']) : null;
        $rate = isset($validated['pay_rate']) && $validated['pay_rate'] !== '' ? Money::input($validated['pay_rate'], $currency, 'pay_rate') : null;
        $staff->setPay($attendant, $validated['position'], $validated['pay_basis'], $rate, $currency, $this->member($request));

        return back()->with('success', 'Pay terms saved.');
    }

    public function advance(Request $request, Staff $staff): RedirectResponse
    {
        $validated = $request->validate([
            'attendant_id' => ['required', 'uuid'],
            'amount' => ['required', Money::anyRule()],
            'currency' => ['required', 'string', 'size:3'],
            'paid_from' => ['required', Rule::in([StaffPayment::DRAWER, StaffPayment::BANK])],
            'reason' => ['required', 'string', 'max:200'],
            'idempotency_key' => ['nullable', 'uuid'],
        ]);
        $person = Attendant::query()->whereKey($validated['attendant_id'])->firstOrFail();
        $staff->requestAdvance($this->branchId(), $person, Money::input($validated['amount'], $validated['currency']), $validated['currency'],
            $validated['paid_from'], $validated['reason'], $this->member($request), $validated['idempotency_key'] ?? null);

        return back()->with('success', 'Advance recorded. It is paid once someone else approves it.');
    }

    public function approveAdvance(Request $request, StaffAdvance $advance, Staff $staff): RedirectResponse
    {
        $this->ensureHere($advance->branch_id);
        $staff->approveAdvance($advance, $this->member($request), $this->text($request->validate(['decision_note' => ['nullable', 'string', 'max:200']])['decision_note'] ?? null));

        return back()->with('success', 'Advance approved and paid.');
    }

    public function rejectAdvance(Request $request, StaffAdvance $advance, Staff $staff): RedirectResponse
    {
        $this->ensureHere($advance->branch_id);
        $staff->rejectAdvance($advance, $this->member($request), $request->validate(['decision_note' => ['required', 'string', 'max:200']])['decision_note']);

        return back()->with('success', 'Advance refused.');
    }

    public function payment(Request $request, Staff $staff): RedirectResponse
    {
        $validated = $request->validate([
            'attendant_id' => ['required', 'uuid'],
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date'],
            'currency' => ['nullable', 'string', 'size:3'],
            'gross' => ['nullable', Money::anyRule()],
            'advance' => ['nullable', Money::anyRule()],
            'other' => ['nullable', Money::anyRule()],
            'paid_from' => ['required', Rule::in([StaffPayment::DRAWER, StaffPayment::BANK])],
            'note' => ['nullable', 'string', 'max:200'],
            'idempotency_key' => ['nullable', 'uuid'],
        ]);
        $person = Attendant::query()->whereKey($validated['attendant_id'])->firstOrFail();
        $currency = strtoupper((string) ($validated['currency'] ?? $person->pay_currency ?? Money::currency()));
        $amount = fn (string $field) => isset($validated[$field]) && $validated[$field] !== '' ? Money::input($validated[$field], $currency, $field) : null;
        $staff->preparePay($this->branchId(), $person, $validated['period_from'], $validated['period_to'], $validated['paid_from'], [
            'currency' => $currency,
            'gross' => $amount('gross'),
            'advance' => $amount('advance'),
            'other' => $amount('other'),
            'note' => $this->text($validated['note'] ?? null),
        ], $this->member($request), $validated['idempotency_key'] ?? null);

        return back()->with('success', 'Pay prepared. It is paid once someone else approves it.');
    }

    public function approvePayment(Request $request, StaffPayment $payment, Staff $staff): RedirectResponse
    {
        $this->ensureHere($payment->branch_id);
        $staff->approvePay($payment, $this->member($request), $this->text($request->validate(['decision_note' => ['nullable', 'string', 'max:200']])['decision_note'] ?? null));

        return back()->with('success', 'Pay approved.');
    }

    public function rejectPayment(Request $request, StaffPayment $payment, Staff $staff): RedirectResponse
    {
        $this->ensureHere($payment->branch_id);
        $staff->rejectPay($payment, $this->member($request), $request->validate(['decision_note' => ['required', 'string', 'max:200']])['decision_note']);

        return back()->with('success', 'Pay refused.');
    }

    private function here(Attendant $person): void
    {
        abort_unless(
            AttendantStation::query()->where('branch_id', $this->branchId())->where('attendant_id', $person->id)->exists(),
            404,
        );
    }
}
