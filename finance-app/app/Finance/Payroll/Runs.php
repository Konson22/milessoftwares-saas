<?php

namespace App\Finance\Payroll;

use App\Finance\Advances;
use App\Finance\DocumentNumbers;
use App\Finance\Money;
use App\Models\Employee;
use App\Models\EmployeeComponent;
use App\Models\PayComponent;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipAllocation;
use App\Models\PayslipPayment;
use App\Models\RunAdjustment;
use App\Models\StaffAdvance;
use App\Models\StaffMember;
use App\Models\StatutoryRule;
use App\Models\TimesheetEntry;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payroll runs, one calendar month each:
 *
 *   prepare   a draft with a payslip for everyone employed in the month who
 *             has basic pay set; recalculated on demand until approved
 *   review    optional: someone other than the preparer records that they
 *             checked it; recalculating clears it
 *   approve   by someone other than whoever last prepared it; the run and
 *             its payslips never change again, and the books get one
 *             summarised journal in the same transaction
 *   pay       net pay that went out, for all the unpaid payslips or some of
 *             them; one journal per batch
 *   reverse   an approved run nobody has been paid from yet: Finance
 *             reverses the journal and the month can be prepared again
 *
 * The journals carry run totals only, never one person's pay. A month the
 * books have locked refuses the approval, payment or reversal.
 */
class Runs
{
    /** Overtime hours are paid at 3/2 (time and a half) of the hourly rate. */
    public const OVERTIME_NUMERATOR = 3;

    public const OVERTIME_DENOMINATOR = 2;

    public function __construct(
        private readonly Calculator $calculator,
        private readonly DocumentNumbers $numbers,
        private readonly PayrollPosting $posting,
        private readonly AuditTrail $audit,
        private readonly Advances $advances,
        private readonly Allocations $allocations,
    ) {}

    public function prepare(CarbonImmutable $month, CarbonImmutable $payDate, User $preparer, ?string $note = null): PayrollRun
    {
        $start = $month->startOfMonth();
        $end = $month->endOfMonth()->startOfDay();

        if (PayrollRun::query()->whereDate('period_start', $start->toDateString())->where('status', '!=', PayrollRun::REVERSED)->exists()) {
            throw ValidationException::withMessages(['month' => "There is already a payroll for {$start->format('F Y')}."]);
        }

        return DB::transaction(function () use ($start, $end, $payDate, $preparer, $note) {
            $run = new PayrollRun([
                'number' => $this->numbers->next('payroll_run', 'PR'),
                'period_start' => $start,
                'period_end' => $end,
                'pay_date' => $payDate,
                'status' => PayrollRun::DRAFT,
                // The run stays in the currency it was prepared in.
                'currency' => $this->currency(),
                'prepared_by' => $preparer->id,
                'prepared_at' => now(),
                'note' => $note,
            ]);
            $run->save();

            $this->calculate($run);
            $this->audit->record('run.prepared', $run, $preparer, ['period' => $run->label(), 'headcount' => $run->headcount, 'net_minor' => $run->net_minor]);

            return $run;
        });
    }

    public function recalculate(PayrollRun $run, User $preparer): void
    {
        DB::transaction(function () use ($run, $preparer) {
            $this->lock($run);
            $this->ensureDraft($run);
            $this->rebuild($run, $preparer);
            $this->audit->record('run.recalculated', $run, $preparer, ['headcount' => $run->headcount, 'net_minor' => $run->net_minor]);
        });
    }

    /**
     * The payslips worked out again. Whoever changed the figures becomes the
     * preparer (so cannot approve them), and any review no longer stands.
     */
    private function rebuild(PayrollRun $run, User $preparer): void
    {
        // Back to draft first: the database refuses payslip changes otherwise.
        $run->forceFill(['status' => PayrollRun::DRAFT, 'reviewed_by' => null, 'reviewed_at' => null, 'prepared_by' => $preparer->id, 'prepared_at' => now()])->save();
        $this->dropPayslips($run);
        $this->calculate($run);
    }

    public function discard(PayrollRun $run, User $user): void
    {
        DB::transaction(function () use ($run, $user) {
            $this->lock($run);
            $this->ensureDraft($run);
            $run->forceFill(['status' => PayrollRun::DRAFT])->save();
            $this->dropPayslips($run);
            $this->audit->record('run.discarded', $run, $user, ['period' => $run->label()]);
            $run->delete();
        });
    }

    /**
     * A one-off earning or deduction on one person's payslip in this draft;
     * the run is recalculated with it (and any review cleared).
     *
     * @param  'earning'|'deduction'  $kind
     */
    public function addAdjustment(PayrollRun $run, Employee $employee, string $kind, string $name, int $amountMinor, bool $taxable, User $user, ?string $advanceId = null): void
    {
        DB::transaction(function () use ($run, $employee, $kind, $name, $amountMinor, $taxable, $user, $advanceId) {
            $this->lock($run);
            $this->ensureDraft($run);
            if ($amountMinor <= 0) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
            }
            if (! $run->payslips()->where('employee_id', $employee->id)->exists()) {
                throw ValidationException::withMessages(['employee_id' => 'Only people on this payroll can have an adjustment: set their pay, then recalculate.']);
            }

            RunAdjustment::query()->create([
                'payroll_run_id' => $run->id,
                'employee_id' => $employee->id,
                'kind' => $kind,
                'name' => $name,
                'amount_minor' => $amountMinor,
                // A deduction never changes taxable pay.
                'taxable' => $kind === RunAdjustment::EARNING && $taxable,
                'staff_advance_id' => $advanceId,
                'created_by' => $user->id,
            ]);
            $this->audit->record('run.adjustment_added', $run, $user, ['employee' => "{$employee->name()} ({$employee->employee_number})", 'component' => $name, 'kind' => $kind, 'amount_minor' => $amountMinor]);
            $this->rebuild($run, $user);
        });
    }

    /**
     * A staff advance recovered from this person's pay: a deduction (never taxed) that, once the run is
     * approved, is credited to Employee advances and settles the advance in the register. The staff member's
     * payroll reference must be the employee number.
     */
    public function recoverAdvance(PayrollRun $run, Employee $employee, StaffAdvance $advance, int $amountMinor, User $user): void
    {
        DB::transaction(function () use ($run, $employee, $advance, $amountMinor, $user) {
            $this->lock($run);
            $this->ensureDraft($run);
            $locked = StaffAdvance::query()->whereKey($advance->id)->lockForUpdate()->firstOrFail();
            $staff = StaffMember::query()->find($locked->staff_member_id);
            if ($staff === null || $staff->payroll_reference === null || $staff->payroll_reference !== $employee->employee_number) {
                throw ValidationException::withMessages(['staff_advance_id' => "{$locked->number} is not {$employee->name()}'s: set the staff member's payroll reference to {$employee->employee_number}."]);
            }
            if ($locked->status !== StaffAdvance::OPEN) {
                throw ValidationException::withMessages(['staff_advance_id' => "{$locked->number} is settled."]);
            }
            $free = $this->advances->recoverableMinor($locked, $run->id) - (int) RunAdjustment::query()->where('payroll_run_id', $run->id)->where('staff_advance_id', $locked->id)->sum('amount_minor');
            if ($amountMinor > $free) {
                throw ValidationException::withMessages(['amount' => 'At most '.Money::toMajor(max(0, $free))." of {$locked->number} is left to recover."]);
            }

            $this->addAdjustment($run, $employee, RunAdjustment::DEDUCTION, "Advance recovery {$locked->number}", $amountMinor, false, $user, $locked->id);
        });
    }

    public function removeAdjustment(PayrollRun $run, RunAdjustment $adjustment, User $user): void
    {
        DB::transaction(function () use ($run, $adjustment, $user) {
            $this->lock($run);
            $this->ensureDraft($run);
            abort_unless($adjustment->payroll_run_id === $run->id, 404);

            $adjustment->delete();
            $this->audit->record('run.adjustment_removed', $run, $user, ['employee' => "{$adjustment->employee->name()} ({$adjustment->employee->employee_number})", 'component' => $adjustment->name, 'kind' => $adjustment->kind, 'amount_minor' => $adjustment->amount_minor]);
            $this->rebuild($run, $user);
        });
    }

    public function review(PayrollRun $run, User $reviewer): void
    {
        DB::transaction(function () use ($run, $reviewer) {
            $this->lock($run);
            if ($run->status !== PayrollRun::DRAFT) {
                throw ValidationException::withMessages(['run' => 'Only a draft payroll can be marked as reviewed.']);
            }
            if ($run->prepared_by === $reviewer->id) {
                throw ValidationException::withMessages(['run' => 'Someone other than whoever prepared this payroll must review it.']);
            }
            $this->ensureSomeonePaid($run);

            $run->forceFill(['status' => PayrollRun::REVIEWED, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()])->save();
            $this->audit->record('run.reviewed', $run, $reviewer);
        });
    }

    public function approve(PayrollRun $run, User $approver): void
    {
        DB::transaction(function () use ($run, $approver) {
            // Locked first: two approvals at once must not send the journal twice.
            $this->lock($run);
            $this->ensureDraft($run);

            if ($run->prepared_by === $approver->id) {
                throw ValidationException::withMessages(['run' => 'Someone other than whoever prepared this payroll must approve it.']);
            }
            $this->ensureSomeonePaid($run);

            $run->forceFill(['status' => PayrollRun::APPROVED, 'approved_by' => $approver->id, 'approved_at' => now()])->save();
            $this->audit->record('run.approved', $run, $approver, ['net_minor' => $run->net_minor]);

            $journal = $this->posting->approved($run, $approver);
            $this->advances->recoverFromPay($run, $journal, $approver);
        });
    }

    /**
     * Records net pay that went out: for every payslip not yet paid, or only
     * those listed. One batch, one finance.payroll.paid.
     *
     * @param  'bank'|'cash'|'mobile_money'  $method
     * @param  list<string>|null  $payslipIds  null: every unpaid payslip
     */
    public function pay(PayrollRun $run, User $payer, string $method, CarbonImmutable $paidOn, ?string $reference = null, ?array $payslipIds = null): PayrollPayment
    {
        return DB::transaction(function () use ($run, $payer, $method, $paidOn, $reference, $payslipIds) {
            // Locked first: each payslip's net pay must be recorded once.
            $this->lock($run);
            if (! $run->isPayable()) {
                throw ValidationException::withMessages(['run' => 'Only an approved payroll can be paid.']);
            }
            // Strictly, whoever prepared or approved a payroll does not pay it out.
            if (Workspace::strictSegregation() && in_array($payer->id, [$run->prepared_by, $run->reviewed_by, $run->approved_by], true)) {
                throw ValidationException::withMessages(['run' => "You prepared, reviewed or approved {$run->number}: someone else pays it out."]);
            }

            $unpaid = $run->payslips()
                ->whereDoesntHave('payment')
                ->when($payslipIds !== null, fn ($query) => $query->whereIn('id', $payslipIds))
                ->orderBy('employee_number')
                ->get(['id', 'net_minor']);
            if ($unpaid->isEmpty()) {
                throw ValidationException::withMessages(['payslips' => 'Choose at least one payslip that has not been paid.']);
            }
            if ($payslipIds !== null && $unpaid->count() !== count(array_unique($payslipIds))) {
                throw ValidationException::withMessages(['payslips' => 'Some of the chosen payslips are already paid or are not on this payroll.']);
            }

            $amount = (int) $unpaid->sum('net_minor');
            $payment = PayrollPayment::query()->create([
                'payroll_run_id' => $run->id,
                'number' => "{$run->number}-P".($run->payments()->count() + 1),
                'method' => $method,
                'paid_on' => $paidOn,
                'reference' => $reference,
                'amount_minor' => $amount,
                'headcount' => $unpaid->count(),
                'recorded_by' => $payer->id,
            ]);
            foreach ($unpaid as $payslip) {
                PayslipPayment::query()->create(['payroll_payment_id' => $payment->id, 'payslip_id' => $payslip->id, 'amount_minor' => $payslip->net_minor]);
            }

            $everyone = ! $run->payslips()->whereDoesntHave('payment')->exists();
            $run->forceFill([
                'paid_minor' => $run->paid_minor + $amount,
                'status' => $everyone ? PayrollRun::PAID : PayrollRun::PART_PAID,
                // Fully paid: when, how (the last batch) and who finished it.
                ...($everyone ? ['paid_by' => $payer->id, 'paid_at' => $paidOn, 'payment_method' => $method] : []),
            ])->save();
            $this->audit->record('run.paid', $run, $payer, ['payment' => $payment->number, 'headcount' => $payment->headcount, 'amount_minor' => $amount, 'method' => $method, 'reference' => $reference]);

            $this->posting->paid($run, $payment, $payer);

            return $payment;
        });
    }

    /**
     * Takes back an approved run before any of its pay went out. Finance
     * reverses the journal; the payslips stay, marked reversed, and the
     * month can be prepared again.
     */
    public function reverse(PayrollRun $run, User $user, string $reason): void
    {
        DB::transaction(function () use ($run, $user, $reason) {
            $this->lock($run);
            if ($run->status !== PayrollRun::APPROVED || $run->paid_minor > 0) {
                throw ValidationException::withMessages(['run' => 'Only an approved payroll that nobody has been paid from can be reversed.']);
            }

            $on = CarbonImmutable::today();
            $run->forceFill(['status' => PayrollRun::REVERSED, 'reversed_by' => $user->id, 'reversed_at' => now(), 'reversal_reason' => $reason])->save();
            $this->audit->record('run.reversed', $run, $user, ['reason' => $reason]);

            $this->posting->reversed($run, $reason, $on, $user);
            $this->advances->undoRecoveryFromPay($run, $user);
        });
    }

    private function calculate(PayrollRun $run): void
    {
        $start = $run->period_start;
        $end = $run->period_end;
        $rule = StatutoryRule::inForceOn($end);
        $daysInPeriod = (int) $start->diffInDays($end) + 1;
        $totals = ['headcount' => 0, 'earnings_minor' => 0, 'income_tax_minor' => 0, 'social_security_employee_minor' => 0, 'social_security_employer_minor' => 0, 'other_deductions_minor' => 0, 'net_minor' => 0];
        $refused = [];
        $unbalanced = [];
        $unallocated = [];
        $requireAllocation = Workspace::current()?->payroll_require_allocation === true;

        $employees = Employee::query()
            ->whereDate('hired_on', '<=', $end->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('left_on')->orWhereDate('left_on', '>=', $start->toDateString()))
            ->with(['components' => fn ($query) => $query->with('component')])
            ->orderBy('employee_number')
            ->get();
        $adjustments = RunAdjustment::query()->where('payroll_run_id', $run->id)->orderBy('created_at')->orderBy('id')->get()->groupBy('employee_id');

        foreach ($employees as $employee) {
            $from = $employee->hired_on->max($start);
            $to = $employee->left_on === null ? $end : $employee->left_on->min($end);
            $pay = $employee->payOn($to);
            if ($pay === null) {
                continue;
            }

            $days = null;
            $hours = null;
            $overtime = 0;
            if ($employee->pay_basis === Employee::HOURLY) {
                $entries = TimesheetEntry::query()
                    ->where('employee_id', $employee->id)
                    ->whereDate('work_date', '>=', $from->toDateString())
                    ->whereDate('work_date', '<=', $to->toDateString())
                    ->get();
                // Hours in hundredths (7.25 h is 725): whole numbers throughout.
                $ordinary = (int) $entries->where('kind', '!=', 'overtime')->sum(fn (TimesheetEntry $entry) => FixedPoint::hundredths($entry->hours));
                $extra = (int) $entries->where('kind', 'overtime')->sum(fn (TimesheetEntry $entry) => FixedPoint::hundredths($entry->hours));
                // Paid by the hour with no hours this month: not on this payroll.
                if ($ordinary + $extra <= 0) {
                    continue;
                }
                $hours = FixedPoint::fromHundredths($ordinary + $extra);
                $basic = FixedPoint::share($pay->amount_minor, $ordinary, 100);
                $overtime = FixedPoint::share($pay->amount_minor, $extra * self::OVERTIME_NUMERATOR, 100 * self::OVERTIME_DENOMINATOR);
                // Fixed allowances are paid in full.
                [$worked, $ofDays] = [1, 1];
            } else {
                $days = (int) $from->diffInDays($to) + 1;
                [$worked, $ofDays] = [$days, $daysInPeriod];
                $basic = FixedPoint::share($pay->amount_minor, $worked, $ofDays);
            }

            $components = $overtime > 0 ? [['kind' => 'earning', 'name' => 'Overtime', 'amount_minor' => $overtime, 'taxable' => true]] : [];
            foreach ($employee->components as $assigned) {
                /** @var EmployeeComponent $assigned */
                if (! $assigned->component->active || ! $assigned->appliesBetween($from, $to)) {
                    continue;
                }
                $kind = $assigned->component->kind === PayComponent::EARNING ? 'earning' : 'deduction';
                $amount = $assigned->component->calculation === PayComponent::PERCENT
                    ? Calculator::percent($basic, (int) $assigned->rate_bp)
                    // A fixed allowance follows the days worked; a fixed deduction does not.
                    : ($kind === 'earning' ? FixedPoint::share((int) $assigned->amount_minor, $worked, $ofDays) : (int) $assigned->amount_minor);
                $components[] = ['kind' => $kind, 'name' => $assigned->component->name, 'amount_minor' => $amount, 'taxable' => $assigned->component->taxable];
            }
            // This run's one-off amounts, as entered.
            foreach ($adjustments->get($employee->id, []) as $adjustment) {
                /** @var RunAdjustment $adjustment */
                $components[] = ['kind' => $adjustment->kind === RunAdjustment::DEDUCTION ? 'deduction' : 'earning', 'name' => $adjustment->name, 'amount_minor' => $adjustment->amount_minor, 'taxable' => $adjustment->taxable];
            }

            $label = $employee->pay_basis === Employee::HOURLY ? 'Hours worked' : 'Basic salary';
            $figures = $this->calculator->calculate($basic, $components, $rule, $label);
            if ($figures['net_minor'] < 0) {
                $refused[] = "{$employee->name()} ({$employee->employee_number})";

                continue;
            }

            // Where this person's pay is charged on the last day paid: shares that do not total 100% stop the run.
            $shares = $this->allocations->linesOn($employee, $to);
            if ($shares->isNotEmpty() && $shares->sum('percent_bp') !== Allocations::WHOLE) {
                $unbalanced[] = "{$employee->name()} ({$employee->employee_number})";

                continue;
            }
            if ($shares->isEmpty() && $requireAllocation) {
                $unallocated[] = "{$employee->name()} ({$employee->employee_number})";

                continue;
            }
            $single = $shares->count() === 1 ? $shares->first() : null;

            $slip = new Payslip([
                ...$figures,
                'payroll_run_id' => $run->id,
                'employee_id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'employee_name' => $employee->name(),
                'job_title' => $employee->job_title,
                'branch_id' => $employee->branch_id,
                'department_id' => $employee->department_id,
                // Kept for one line; with a split the lines below say it.
                'cost_centre_id' => $single?->cost_centre_id,
                'project_id' => $single?->project_id,
                'grant_id' => $single?->grant_id,
                'days_paid' => $days,
                'hours_paid' => $hours,
            ]);
            $slip->save();
            foreach ($shares as $share) {
                PayslipAllocation::query()->create(['payroll_payslip_id' => $slip->id, 'cost_centre_id' => $share->cost_centre_id, 'project_id' => $share->project_id, 'grant_id' => $share->grant_id, 'percent_bp' => $share->percent_bp]);
            }

            $totals['headcount']++;
            foreach (array_keys($totals) as $key) {
                if ($key !== 'headcount') {
                    $totals[$key] += $figures[$key];
                }
            }
        }

        if ($unallocated !== []) {
            throw ValidationException::withMessages(['run' => 'Pay must be charged somewhere: no allocation for '.implode(', ', $unallocated).'. Allocate them, then prepare again.']);
        }
        if ($unbalanced !== []) {
            throw ValidationException::withMessages(['run' => 'Where pay is charged does not total 100% for: '.implode(', ', $unbalanced).'. Correct their allocation, then prepare again.']);
        }
        if ($refused !== []) {
            throw ValidationException::withMessages(['run' => 'Deductions are more than the pay of: '.implode(', ', $refused).'. Change their deductions, then prepare again.']);
        }

        $run->forceFill($totals)->save();
    }

    /**
     * Re-reads the run under a row lock, so a status check and the change it
     * guards cannot interleave with another request's.
     */
    private function lock(PayrollRun $run): void
    {
        $fresh = PayrollRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();
        $run->setRawAttributes($fresh->getAttributes(), true);
    }

    /** A draft's payslips and the allocation each was worked out with. */
    private function dropPayslips(PayrollRun $run): void
    {
        PayslipAllocation::query()->whereIn('payroll_payslip_id', $run->payslips()->select('id'))->delete();
        $run->payslips()->delete();
    }

    private function ensureDraft(PayrollRun $run): void
    {
        if (! $run->isDraft()) {
            throw ValidationException::withMessages(['run' => $run->status === PayrollRun::REVERSED
                ? 'This payroll was reversed and can no longer change.'
                : 'This payroll is approved and can no longer change.']);
        }
    }

    private function ensureSomeonePaid(PayrollRun $run): void
    {
        if ($run->headcount === 0) {
            throw ValidationException::withMessages(['run' => 'Nobody is paid on this payroll: set basic pay first, then recalculate.']);
        }
    }

    private function currency(): string
    {
        return Money::currency();
    }
}
