<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\CustomerPayment;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\JournalLine;
use Carbon\CarbonImmutable;

/**
 * Revenue and expense totals on a cash basis (RFQ 5.1.07): income and spending count when the
 * money moves, not when the invoice or bill is raised. Built from the same posted lines as the
 * accrual figures; nothing is posted or stored.
 *
 *  - A journal that touches a bank or cash account counts on its date, in full.
 *  - An invoice or bill counts in proportion to what was received or paid in the period.
 *  - Payroll counts when it is approved (it is paid in the same cycle).
 *  - Everything else (depreciation, accruals, revaluations, grant recognition, manual journals
 *    between non-cash accounts) is left out, as it moves no money.
 * Credit notes against invoices are not apportioned. Amounts split in proportion can differ by a
 * minor unit from the accrual figure once an invoice or bill is settled in full.
 */
class CashBasis
{
    /** Posted by the Payroll module when a run is approved. */
    private const PAYROLL = 'finance.payroll.posted';

    /**
     * @return array<string, array{debits: int, credits: int}> keyed by account id, revenue and expense accounts only
     */
    public function totals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $profitIds = Account::query()->whereIn('type', [AccountType::Revenue->value, AccountType::Expense->value])->pluck('id')->all();
        $bankIds = Account::query()->whereNotNull('bank_kind')->pluck('id')->all();
        $totals = [];
        $add = function (string $account, int $debits, int $credits) use (&$totals): void {
            $totals[$account] ??= ['debits' => 0, 'credits' => 0];
            $totals[$account]['debits'] += $debits;
            $totals[$account]['credits'] += $credits;
        };

        $documentJournals = Invoice::query()->whereNotNull('journal_id')->pluck('journal_id')
            ->merge(Bill::query()->whereNotNull('journal_id')->pluck('journal_id'))->all();

        $direct = JournalLine::query()
            ->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->whereDate('journals.entry_date', '>=', $from)->whereDate('journals.entry_date', '<=', $to)
            ->whereIn('journal_lines.account_id', $profitIds)
            ->whereNotIn('journals.source_type', [Journal::YEAR_CLOSE, Journal::YEAR_REOPEN])
            ->whereNotIn('journals.id', $documentJournals)
            ->where(fn ($query) => $query
                ->where('journals.source_type', self::PAYROLL)
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('journal_lines as bank_lines')
                    ->whereColumn('bank_lines.journal_id', 'journals.id')->whereIn('bank_lines.account_id', $bankIds)))
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, SUM(journal_lines.debit_minor) AS debits, SUM(journal_lines.credit_minor) AS credits')
            ->toBase()->get();
        foreach ($direct as $row) {
            $add((string) $row->account_id, (int) $row->debits, (int) $row->credits);
        }

        $invoices = Invoice::query()->whereNotNull('journal_id')->whereNull('voided_at')->where('total_minor', '>', 0)->get(['id', 'journal_id', 'total_minor']);
        $received = CustomerPayment::query()->whereIn('invoice_id', $invoices->pluck('id'))
            ->whereDate('received_on', '>=', $from)->whereDate('received_on', '<=', $to)
            ->selectRaw('invoice_id, SUM(CASE WHEN kind = ? THEN -amount_minor ELSE amount_minor END) AS settled', [CustomerPayment::REFUND])
            ->groupBy('invoice_id')->pluck('settled', 'invoice_id');
        foreach ($invoices as $invoice) {
            $this->apportion((string) $invoice->journal_id, (int) ($received[$invoice->id] ?? 0), (int) $invoice->total_minor, $profitIds, $add);
        }

        $bills = Bill::query()->whereNotNull('journal_id')->where('total_minor', '>', 0)->get(['id', 'journal_id', 'total_minor']);
        $paid = BillPayment::query()->whereIn('bill_id', $bills->pluck('id'))
            ->join('supplier_payments', 'supplier_payments.id', '=', 'bill_payments.supplier_payment_id')
            ->whereDate('supplier_payments.paid_on', '>=', $from)->whereDate('supplier_payments.paid_on', '<=', $to)
            ->selectRaw('bill_payments.bill_id, SUM(bill_payments.amount_minor) AS settled')
            ->groupBy('bill_payments.bill_id')->pluck('settled', 'bill_id');
        foreach ($bills as $bill) {
            $this->apportion((string) $bill->journal_id, (int) ($paid[$bill->id] ?? 0), (int) $bill->total_minor, $profitIds, $add);
        }

        return $totals;
    }

    /**
     * @param  list<string>  $profitIds
     */
    private function apportion(string $journalId, int $settled, int $total, array $profitIds, callable $add): void
    {
        if ($settled === 0) {
            return;
        }
        foreach (JournalLine::query()->where('journal_id', $journalId)->whereIn('account_id', $profitIds)->get(['account_id', 'debit_minor', 'credit_minor']) as $line) {
            $add((string) $line->account_id, (int) round($line->debit_minor * $settled / $total), (int) round($line->credit_minor * $settled / $total));
        }
    }
}
