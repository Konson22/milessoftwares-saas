<?php

namespace App\Finance\Payroll;

use App\Enums\PaymentMethod;
use App\Finance\ChartOfAccounts;
use App\Finance\Ledger;
use App\Finance\Periods;
use App\Finance\PostEvent;
use App\Models\Account;
use App\Models\DimensionValue;
use App\Models\Journal;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\PayslipAllocation;
use App\Models\RunAdjustment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Payroll's entries in the books, made in the same transaction as the
 * approval, payment or reversal that causes them (App\Finance\Payroll\Runs).
 * A run is one summarised journal: totals only, never one person's pay.
 * Each is idempotent on the run or payment number, so nothing posts twice.
 * A locked month refuses the entry, and with it the approval.
 *
 *   approve   Dr salaries, employer contributions
 *                Cr income tax, social security, other deductions, salaries payable
 *   pay       Dr salaries payable  Cr bank / cash / mobile money
 *   reverse   the approval's journal mirrored
 */
class PayrollPosting
{
    public const SOURCE_APP = 'payroll';

    public function __construct(
        private readonly Ledger $ledger,
        private readonly ChartOfAccounts $chart,
        private readonly PostEvent $events,
    ) {}

    public function approved(PayrollRun $run, User $by): ?Journal
    {
        $this->chart->ensure();
        if ($this->posted($run) !== null) {
            return $this->posted($run);
        }

        // Deductions that recover staff advances go to Employee advances, not to payroll deductions.
        $recovered = (int) RunAdjustment::query()->where('payroll_run_id', $run->id)->whereNotNull('staff_advance_id')->sum('amount_minor');
        $debits = [
            [Account::SALARIES, $run->earnings_minor],
            [Account::EMPLOYER_CONTRIBUTIONS, $run->social_security_employer_minor],
        ];
        $credits = [
            [Account::PAYE, $run->income_tax_minor],
            [Account::SOCIAL_SECURITY_PAYABLE, $run->social_security_employee_minor + $run->social_security_employer_minor],
            [Account::PAYROLL_DEDUCTIONS, $run->other_deductions_minor - $recovered],
            [Account::SALARIES_PAYABLE, $run->net_minor],
        ];
        if (array_sum(array_column($debits, 1)) !== array_sum(array_column($credits, 1)) + $recovered) {
            throw ValidationException::withMessages(['run' => 'Earnings and employer contributions must equal what is withheld plus what is payable.']);
        }

        // Spending (gross pay and employer contributions) is charged to the cost centre, project and grant each
        // person's pay was allocated to, split by share (RFQ 5.9.10), as totals per combination; people with no
        // allocation stay untagged. Deductions are liabilities, not costs, and are not tagged. A payslip made
        // before allocation lines existed has its one allocation on the payslip itself.
        $slips = $run->payslips()->get();
        $shares = PayslipAllocation::query()->whereIn('payroll_payslip_id', $slips->modelKeys())->orderByDesc('percent_bp')->orderBy('id')->get()->groupBy('payroll_payslip_id');
        $groups = [];
        foreach ($slips as $slip) {
            $parts = $shares->get($slip->id) ?? collect([(object) ['cost_centre_id' => $slip->cost_centre_id, 'project_id' => $slip->project_id, 'grant_id' => $slip->grant_id, 'percent_bp' => Allocations::WHOLE]]);
            $bps = $parts->pluck('percent_bp')->map(fn ($bp) => (int) $bp)->values()->all();
            $earnings = Allocations::split($slip->earnings_minor, $bps);
            $employer = Allocations::split($slip->social_security_employer_minor, $bps);
            foreach ($parts->values() as $index => $part) {
                $key = implode('|', [$part->cost_centre_id, $part->project_id, $part->grant_id]);
                $groups[$key] ??= ['tags' => [$part->cost_centre_id, $part->project_id, $part->grant_id], 'earnings' => 0, 'employer' => 0];
                $groups[$key]['earnings'] += $earnings[$index];
                $groups[$key]['employer'] += $employer[$index];
            }
        }
        $dimensions = DimensionValue::query()->whereIn('id', collect($groups)->flatMap(fn ($group) => $group['tags'])->filter()->unique()->all())->get()->keyBy('id');

        $lines = [];
        foreach ($groups as $group) {
            $tags = [
                'cost_centre' => $dimensions->get($group['tags'][0]),
                'project' => $dimensions->get($group['tags'][1]),
                'grant' => $dimensions->get($group['tags'][2]),
            ];
            foreach ([[Account::SALARIES, $group['earnings']], [Account::EMPLOYER_CONTRIBUTIONS, $group['employer']]] as [$key, $amount]) {
                if ($amount > 0) {
                    $lines[] = ['account' => $this->chart->payrollAccount($key), 'debit' => $amount] + $tags;
                }
            }
        }
        foreach ($credits as [$key, $amount]) {
            if ($amount > 0) {
                $lines[] = ['account' => $this->chart->payrollAccount($key), 'credit' => $amount];
            }
        }
        if ($recovered > 0) {
            $lines[] = ['account' => $this->chart->advances(), 'credit' => $recovered, 'description' => 'Staff advances recovered from pay'];
        }
        if ($lines === []) {
            return null;
        }

        return $this->guarded(fn () => $this->ledger->post(
            $run->period_end,
            "Payroll {$run->number} ({$run->period_end->format('F Y')})",
            $lines,
            $this->source('finance.payroll.posted', $run->number),
            $by,
        ));
    }

    public function paid(PayrollRun $run, PayrollPayment $payment, User $by): ?Journal
    {
        $this->chart->ensure();
        if ($payment->amount_minor === 0) {
            return null;
        }
        $existing = Journal::query()->where('source_app', self::SOURCE_APP)->where('source_type', 'finance.payroll.paid')->where('source_reference', $payment->number)->first();
        if ($existing !== null) {
            return $existing;
        }

        $method = PaymentMethod::from($payment->method === 'bank' ? 'bank_transfer' : $payment->method);

        return $this->guarded(fn () => $this->ledger->post(
            CarbonImmutable::instance($payment->paid_on)->startOfDay(),
            "Net pay for payroll {$run->number} ({$payment->number})",
            [
                ['account' => $this->chart->payrollAccount(Account::SALARIES_PAYABLE), 'debit' => $payment->amount_minor],
                ['account' => $this->events->moneyAccount($method), 'credit' => $payment->amount_minor],
            ],
            $this->source('finance.payroll.paid', $payment->number),
            $by,
        ));
    }

    /**
     * An approved run nobody was paid from, taken back: its journal mirrored.
     */
    public function reversed(PayrollRun $run, string $reason, CarbonImmutable $on, User $by): void
    {
        $journal = $this->posted($run);
        // An all-zero run posted nothing: nothing to take back.
        if ($journal === null || $journal->reversed_by_id !== null) {
            return;
        }

        $this->guarded(fn () => $this->ledger->reverse($journal, $on, mb_substr("Reversal of payroll {$run->number}: {$reason}", 0, 255), $by, 'finance.payroll.reversed'));
    }

    private function posted(PayrollRun $run): ?Journal
    {
        return Journal::query()->where('source_app', self::SOURCE_APP)->where('source_type', 'finance.payroll.posted')->where('source_reference', $run->number)->first();
    }

    /**
     * @return array{source_app: string, source_type: string, source_reference: string, periods: string}
     */
    private function source(string $type, string $reference): array
    {
        return ['source_app' => self::SOURCE_APP, 'source_type' => $type, 'source_reference' => $reference, 'periods' => Periods::ENFORCE];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $post
     * @return T
     */
    private function guarded(callable $post): mixed
    {
        try {
            return $post();
        } catch (ValidationException $e) {
            // The books refused it (a locked month, a closed account): say so on the run.
            throw ValidationException::withMessages(['run' => 'The books refused this entry: '.implode(' ', array_merge(...array_values($e->errors())))]);
        }
    }
}
