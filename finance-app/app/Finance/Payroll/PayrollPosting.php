<?php

namespace App\Finance\Payroll;

use App\Enums\PaymentMethod;
use App\Finance\ChartOfAccounts;
use App\Finance\Ledger;
use App\Finance\Periods;
use App\Finance\PostEvent;
use App\Models\Account;
use App\Models\Journal;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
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

        $debits = [
            [Account::SALARIES, $run->earnings_minor],
            [Account::EMPLOYER_CONTRIBUTIONS, $run->social_security_employer_minor],
        ];
        $credits = [
            [Account::PAYE, $run->income_tax_minor],
            [Account::SOCIAL_SECURITY_PAYABLE, $run->social_security_employee_minor + $run->social_security_employer_minor],
            [Account::PAYROLL_DEDUCTIONS, $run->other_deductions_minor],
            [Account::SALARIES_PAYABLE, $run->net_minor],
        ];
        if (array_sum(array_column($debits, 1)) !== array_sum(array_column($credits, 1))) {
            throw ValidationException::withMessages(['run' => 'Earnings and employer contributions must equal what is withheld plus what is payable.']);
        }

        $lines = [];
        foreach ($debits as [$key, $amount]) {
            if ($amount > 0) {
                $lines[] = ['account' => $this->chart->payrollAccount($key), 'debit' => $amount];
            }
        }
        foreach ($credits as [$key, $amount]) {
            if ($amount > 0) {
                $lines[] = ['account' => $this->chart->payrollAccount($key), 'credit' => $amount];
            }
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
