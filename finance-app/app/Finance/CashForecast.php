<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Grant;
use App\Models\Invoice;
use App\Models\PaymentRequest;
use Carbon\CarbonImmutable;

/**
 * What cash is expected to do over the next weeks, from what is already
 * recorded: bank and cash balances today, unpaid invoices and bills by their
 * due dates, unreceived grant instalments, and expense and advance requests
 * waiting to be paid. A forecast, never posted and never mixed with balances.
 *
 * Overdue amounts fall in the first week. Amounts are in the books' currency
 * (documents in another currency at the rate they were booked at); bank accounts
 * held in another currency are left out of the opening balance.
 * Supplier payment requests are not counted: the bills they pay are.
 */
class CashForecast
{
    public const DEFAULT_WEEKS = 13;

    public function __construct(private readonly Balances $balances, private readonly Grants $grants) {}

    /**
     * @return array{openingMinor: int, excludedAccounts: list<string>, weeks: list<array{from: string, to: string, invoicesMinor: int, grantsMinor: int, billsMinor: int, requestsMinor: int, netMinor: int, closingMinor: int}>, totals: array{invoicesMinor: int, grantsMinor: int, billsMinor: int, requestsMinor: int, netMinor: int}, closingMinor: int}
     */
    public function forecast(CarbonImmutable $today, int $weeks = self::DEFAULT_WEEKS): array
    {
        $totals = $this->balances->totals(to: $today);
        $opening = 0;
        $excluded = [];
        foreach (Account::query()->whereNotNull('bank_kind')->get() as $account) {
            if ($account->currency !== null) {
                $excluded[] = $account->label();

                continue;
            }
            $opening += $account->type->balance($totals[$account->id]['debits'] ?? 0, $totals[$account->id]['credits'] ?? 0);
        }

        $buckets = array_fill(0, $weeks, ['invoicesMinor' => 0, 'grantsMinor' => 0, 'billsMinor' => 0, 'requestsMinor' => 0]);
        $put = function (string $key, ?CarbonImmutable $day, int $minor) use (&$buckets, $today, $weeks) {
            if ($minor <= 0) {
                return;
            }
            $week = $day === null || $day->lte($today) ? 0 : intdiv((int) $today->diffInDays($day), 7);
            if ($week < $weeks) {
                $buckets[$week][$key] += $minor;
            }
        };

        foreach (Invoice::query()->whereNull('voided_at')->get() as $invoice) {
            $put('invoicesMinor', $invoice->due_on ?? $invoice->issued_on, $invoice->outstanding());
        }
        foreach (Bill::query()->get() as $bill) {
            $put('billsMinor', $bill->due_on ?? $bill->bill_date, $bill->outstanding());
        }
        foreach (Grant::query()->whereNull('closed_at')->whereNull('currency')->get() as $grant) {
            foreach ($this->grants->instalments($grant, $today) as $instalment) {
                $put('grantsMinor', CarbonImmutable::parse($instalment['dueOn']), $instalment['amountMinor'] - $instalment['receivedMinor']);
            }
        }
        foreach (PaymentRequest::query()->whereIn('status', PaymentRequest::OPEN)->whereIn('kind', [PaymentRequest::EXPENSE, PaymentRequest::ADVANCE])->get() as $request) {
            $put('requestsMinor', $request->pay_on, $request->books_minor);
        }

        $rows = [];
        $sum = ['invoicesMinor' => 0, 'grantsMinor' => 0, 'billsMinor' => 0, 'requestsMinor' => 0, 'netMinor' => 0];
        $balance = $opening;
        foreach ($buckets as $week => $bucket) {
            $net = $bucket['invoicesMinor'] + $bucket['grantsMinor'] - $bucket['billsMinor'] - $bucket['requestsMinor'];
            $balance += $net;
            $from = $today->addDays($week * 7);
            $rows[] = [
                'from' => $from->toDateString(),
                'to' => $from->addDays(6)->toDateString(),
                'invoicesMinor' => $bucket['invoicesMinor'],
                'grantsMinor' => $bucket['grantsMinor'],
                'billsMinor' => $bucket['billsMinor'],
                'requestsMinor' => $bucket['requestsMinor'],
                'netMinor' => $net,
                'closingMinor' => $balance,
            ];
            foreach (['invoicesMinor', 'grantsMinor', 'billsMinor', 'requestsMinor'] as $key) {
                $sum[$key] += $bucket[$key];
            }
            $sum['netMinor'] += $net;
        }

        return ['openingMinor' => $opening, 'excludedAccounts' => $excluded, 'weeks' => $rows, 'totals' => $sum, 'closingMinor' => $balance];
    }
}
