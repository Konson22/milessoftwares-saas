<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\DimensionValue;
use App\Models\Supplier;
use App\Models\SupplierCredit;
use App\Models\SupplierCreditApplication;
use App\Models\SupplierPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A supplier's account beyond single bills and payments:
 *
 * - Debit notes: what the organization claims back from a supplier
 *   (returns, overcharges), entered here. Dr accounts payable, Cr the
 *   accounts it was booked to; set against a bill, or left on account.
 * - Amounts on account (a payment beyond its bills, which is how an advance
 *   to a supplier is paid, or a credit not used up) set against a bill
 *   later. Nothing is posted: they are already in accounts payable.
 * - The statement: bills, payments and credits over a period with the
 *   running balance, in the books' currency (bills in another currency at
 *   their rate, payments at what they cleared).
 */
class SupplierAccounts
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly DocumentNumbers $numbers,
        private readonly Audit $audit,
    ) {}

    /**
     * @param  list<array{account: Account, description: string, amount_minor: int, cost_centre?: DimensionValue|null, project?: DimensionValue|null, activity?: DimensionValue|null, fund?: DimensionValue|null, grant?: DimensionValue|null}>  $lines
     *
     * @throws ValidationException
     */
    public function debitNote(Supplier $supplier, CarbonImmutable $on, array $lines, string $reason, ?Bill $bill, User $by): SupplierCredit
    {
        $total = array_sum(array_column($lines, 'amount_minor'));
        if ($total <= 0) {
            throw ValidationException::withMessages(['lines' => 'The debit note must be for more than zero.']);
        }
        if ($bill !== null && $bill->supplier_id !== $supplier->id) {
            throw ValidationException::withMessages(['bill_id' => 'That bill is not this supplier\'s.']);
        }

        return DB::transaction(function () use ($supplier, $on, $lines, $reason, $bill, $by, $total) {
            $number = $this->numbers->next('debit_note', 'DN');
            $journal = $this->ledger->post($on, mb_substr("Debit note {$number} to {$supplier->name}: {$reason}", 0, 255), [
                ['account' => Account::system(Account::PAYABLE), 'debit' => $total, 'description' => $supplier->name],
                ...array_map(fn (array $line) => ['credit' => $line['amount_minor']] + $line, $lines),
            ], ['source_type' => 'debit_note', 'source_reference' => $number, 'require_dimensions' => true], $by);

            $credit = SupplierCredit::query()->create([
                'supplier_id' => $supplier->id,
                'number' => $number,
                'source_app' => 'finance',
                'credited_on' => $on,
                'total_minor' => $total,
                'tax_minor' => 0,
                'applied_minor' => 0,
                'reason' => $reason,
                'lines' => array_map(fn (array $line) => ['description' => $line['description'], 'quantity' => null, 'amount_minor' => $line['amount_minor'], 'account' => $line['account']->code, 'cost_minor' => null], $lines),
                'journal_id' => $journal->id,
            ]);
            $this->audit->record('debit_note.recorded', $credit, null, ['number' => $number, 'supplier' => $supplier->name, 'total_minor' => $total, 'reason' => $reason], $by);

            if ($bill !== null && ($amount = min($total, $this->lockedBill($bill)->outstanding())) > 0) {
                $this->applyCredit($credit, $bill, $amount, $by);
            }

            return $credit;
        });
    }

    /**
     * Sets part of a credit left on account against one of the supplier's bills.
     *
     * @throws ValidationException
     */
    public function applyCredit(SupplierCredit $credit, Bill $bill, int $amountMinor, User $by): SupplierCreditApplication
    {
        return DB::transaction(function () use ($credit, $bill, $amountMinor, $by) {
            $locked = SupplierCredit::query()->whereKey($credit->id)->lockForUpdate()->firstOrFail();
            $target = $this->checkTarget($this->lockedBill($bill), $locked->supplier_id, $amountMinor, $locked->unapplied(), $locked->number);

            $locked->forceFill(['applied_minor' => $locked->applied_minor + $amountMinor, 'bill_id' => $locked->bill_id ?? $target->id])->save();
            $target->forceFill(['paid_minor' => $target->paid_minor + $amountMinor])->save();
            $application = SupplierCreditApplication::query()->create([
                'supplier_credit_id' => $locked->id,
                'bill_id' => $target->id,
                'amount_minor' => $amountMinor,
                'applied_by' => $by->id,
                'applied_at' => now(),
            ]);
            $this->audit->record('supplier_credit.applied', $locked, null, ['bill' => $target->number, 'amount_minor' => $amountMinor], $by);

            return $application;
        });
    }

    /**
     * Sets part of a payment left on account (an advance to the supplier)
     * against one of their bills.
     *
     * @throws ValidationException
     */
    public function applyPayment(SupplierPayment $payment, Bill $bill, int $amountMinor, User $by): BillPayment
    {
        return DB::transaction(function () use ($payment, $bill, $amountMinor, $by) {
            $locked = SupplierPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $target = $this->checkTarget($this->lockedBill($bill), $locked->supplier_id, $amountMinor, self::onAccount($locked), $locked->number);

            $allocation = $locked->allocations()->create(['bill_id' => $target->id, 'amount_minor' => $amountMinor, 'currency_amount_minor' => null]);
            $target->forceFill(['paid_minor' => $target->paid_minor + $amountMinor])->save();
            $this->audit->record('supplier_payment.applied', $locked, null, ['bill' => $target->number, 'amount_minor' => $amountMinor], $by);

            return $allocation;
        });
    }

    /**
     * What is left of a payment after the bills it was set against. A
     * payment in another currency is always set in full against bills.
     */
    public static function onAccount(SupplierPayment $payment): int
    {
        return $payment->currency !== null ? 0 : $payment->amount_minor - (int) $payment->allocations()->sum('amount_minor');
    }

    /**
     * @return array{openingMinor: int, rows: list<array{date: string, type: string, number: string, description: string|null, chargeMinor: int, paymentMinor: int, balanceMinor: int}>, closingMinor: int}
     */
    public function statement(Supplier $supplier, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $entries = [];
        foreach (Bill::query()->where('supplier_id', $supplier->id)->whereDate('bill_date', '<=', $to)->get() as $bill) {
            $entries[] = [$bill->bill_date, 'Bill', $bill->number, $bill->supplier_reference ?? $bill->memo, $bill->total_minor, 0];
        }
        foreach (SupplierPayment::query()->with('allocations')->where('supplier_id', $supplier->id)->whereDate('paid_on', '<=', $to)->get() as $payment) {
            // What it took off the payable: in another currency, what it cleared.
            $cleared = $payment->currency === null ? $payment->amount_minor : (int) $payment->allocations->sum('amount_minor');
            $entries[] = [$payment->paid_on, 'Payment', $payment->number, $payment->reference, 0, $cleared];
        }
        foreach (SupplierCredit::query()->where('supplier_id', $supplier->id)->whereDate('credited_on', '<=', $to)->get() as $credit) {
            $entries[] = [$credit->credited_on, $credit->source_app === 'finance' ? 'Debit note' : 'Credit', $credit->number, $credit->reason, 0, $credit->total_minor];
        }
        usort($entries, fn (array $a, array $b) => [$a[0]->toDateString(), $a[2]] <=> [$b[0]->toDateString(), $b[2]]);

        $opening = 0;
        $rows = [];
        $balance = 0;
        foreach ($entries as [$date, $type, $number, $description, $charge, $paid]) {
            if ($date->lessThan($from)) {
                $opening += $charge - $paid;
                $balance = $opening;

                continue;
            }
            $balance += $charge - $paid;
            $rows[] = ['date' => $date->toDateString(), 'type' => $type, 'number' => $number, 'description' => $description, 'chargeMinor' => $charge, 'paymentMinor' => $paid, 'balanceMinor' => $balance];
        }

        return ['openingMinor' => $opening, 'rows' => $rows, 'closingMinor' => $balance];
    }

    private function lockedBill(Bill $bill): Bill
    {
        return Bill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @throws ValidationException
     */
    private function checkTarget(Bill $bill, string $supplierId, int $amountMinor, int $availableMinor, string $source): Bill
    {
        if ($bill->supplier_id !== $supplierId) {
            throw ValidationException::withMessages(['bill_id' => 'That bill is not this supplier\'s.']);
        }
        // shortcut: amounts on account are in the books' currency; bills in another currency are paid by a payment in it.
        if ($bill->currency !== null) {
            throw ValidationException::withMessages(['bill_id' => "Bill {$bill->number} is in {$bill->currency}: pay it in {$bill->currency}."]);
        }
        if ($amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }
        if ($amountMinor > $availableMinor) {
            throw ValidationException::withMessages(['amount' => 'Only '.Money::toMajor($availableMinor)." of {$source} is on account."]);
        }
        if ($amountMinor > $bill->outstanding()) {
            throw ValidationException::withMessages(['amount' => "Bill {$bill->number} has only ".Money::toMajor($bill->outstanding()).' outstanding.']);
        }

        return $bill;
    }
}
