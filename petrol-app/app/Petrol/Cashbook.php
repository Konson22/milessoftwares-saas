<?php

namespace App\Petrol;

use App\Models\CashMovement;
use App\Models\Expense;
use App\Models\Shift;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Events\Outbox;

/**
 * Drawer and petty-cash movements. Money between the drawer and the petty
 * box stays inside cash, so it is not sent to Finance. An expense paid
 * from the drawer is.
 */
class Cashbook
{
    public function __construct(
        private readonly Outbox $outbox,
        private readonly Audit $audit,
    ) {}

    public function drawer(string $shiftId, ?string $currency = null): int
    {
        $books = Money::currency();
        $currency = $currency === null ? $books : strtoupper($currency);
        $query = CashMovement::query()
            ->where('shift_id', $shiftId)
            ->whereIn('kind', CashMovement::DRAWER);

        if ($currency === $books) {
            $query->where(fn ($row) => $row->whereNull('currency')->orWhere('currency', $books));
        } else {
            $query->where('currency', $currency);
        }

        return (int) $query->sum('amount_minor');
    }

    /**
     * Physical cash in the drawer, one total per currency. Null on old rows is the workspace currency.
     *
     * @return array<string, int>
     */
    public function totals(string $shiftId): array
    {
        $books = Money::currency();
        $totals = [];
        $rows = CashMovement::query()
            ->where('shift_id', $shiftId)
            ->whereIn('kind', CashMovement::DRAWER)
            ->get(['currency', 'amount_minor']);

        foreach ($rows as $row) {
            $currency = $row->currency ?: $books;
            $totals[$currency] = ($totals[$currency] ?? 0) + (int) $row->amount_minor;
        }

        return $totals;
    }

    public function petty(string $branchId): int
    {
        return (int) CashMovement::query()
            ->where('branch_id', $branchId)
            ->whereIn('kind', [CashMovement::PETTY_IN, CashMovement::PETTY_EXPENSE])
            ->sum('amount_minor');
    }

    /**
     * @param  array{fuel_sale_id?: string|null, expense_id?: string|null, supplier_payment_id?: string|null, credit_entry_id?: string|null}  $links
     */
    public function move(string $branchId, ?string $shiftId, string $kind, int $amount, User $by, ?string $key, ?string $note, array $links = [], ?string $currency = null): CashMovement
    {
        if ($key !== null) {
            $existing = CashMovement::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return $existing;
            }
        }
        app(Currencies::class)->assertAccepted($branchId, $currency);

        return CashMovement::query()->create([
            'branch_id' => $branchId,
            'shift_id' => $shiftId,
            'kind' => $kind,
            'amount_minor' => $amount,
            'fuel_sale_id' => $links['fuel_sale_id'] ?? null,
            'expense_id' => $links['expense_id'] ?? null,
            'supplier_payment_id' => $links['supplier_payment_id'] ?? null,
            'credit_entry_id' => $links['credit_entry_id'] ?? null,
            'staff_id' => $links['staff_id'] ?? null,
            'idempotency_key' => $key,
            'note' => $note,
            'currency' => $currency === null || strtoupper($currency) === Money::currency() ? null : strtoupper($currency),
            'recorded_by' => $by->id,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @param  array{category_id?: string, currency?: string, fx_base?: string, fx_quote?: string, fx_rate_minor?: int, reporting_amount_minor?: int, payee?: string, schedule_id?: string}  $extra
     */
    public function expense(string $branchId, ?Shift $shift, string $category, string $description, int $amount, string $paidFrom, User $by, ?string $key, array $extra = []): Expense
    {
        return DB::transaction(function () use ($branchId, $shift, $category, $description, $amount, $paidFrom, $by, $key, $extra) {
            if ($key !== null) {
                $existing = Expense::query()->where('idempotency_key', $key)->first();
                if ($existing !== null) {
                    return $existing;
                }
            }

            if ($amount < 1) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount.']);
            }

            $currency = strtoupper((string) ($extra['currency'] ?? Money::currency()));
            app(Currencies::class)->assertAccepted($branchId, $currency);
            if ($currency !== Money::currency() && in_array($paidFrom, [Expense::CASH, Expense::PETTY], true)) {
                throw ValidationException::withMessages(['paid_from' => 'A foreign-currency expense is paid from the bank, not the drawer.']);
            }

            if ($paidFrom === Expense::CASH && ($shift === null || ! $shift->isOpen())) {
                throw ValidationException::withMessages(['paid_from' => 'Open a shift before paying an expense from the drawer.']);
            }

            if ($paidFrom === Expense::PETTY && $this->petty($branchId) < $amount) {
                throw ValidationException::withMessages(['amount' => 'Petty cash does not hold that much.']);
            }

            $expense = Expense::query()->create([
                'branch_id' => $branchId,
                'shift_id' => $shift?->id,
                'category' => $category,
                'description' => $description,
                'amount_minor' => $amount,
                'paid_from' => $paidFrom,
                'incurred_on' => BusinessDate::today(),
                'idempotency_key' => $key,
                'recorded_by' => $by->id,
                'category_id' => $extra['category_id'] ?? null,
                'schedule_id' => $extra['schedule_id'] ?? null,
                'currency' => $extra['currency'] ?? null,
                'fx_base' => $extra['fx_base'] ?? null,
                'fx_quote' => $extra['fx_quote'] ?? null,
                'fx_rate_minor' => $extra['fx_rate_minor'] ?? null,
                'reporting_amount_minor' => $extra['reporting_amount_minor'] ?? $amount,
                'payee' => $extra['payee'] ?? null,
                // Drawer cash waits for a second person: until then the
                // drawer still owes it, so a shortage cannot hide behind it.
                'approval_status' => $paidFrom === Expense::CASH ? Expense::PENDING : Expense::RECORDED,
                'payment_status' => $paidFrom === Expense::BANK ? 'unpaid' : 'paid',
            ]);

            if ($paidFrom === Expense::PETTY) {
                $this->move($branchId, $shift?->id, CashMovement::PETTY_EXPENSE, -$amount, $by, $key === null ? null : $key.':petty', $description, ['expense_id' => $expense->id]);
            }

            $this->audit->record($by, 'expense.recorded', $expense, null, [
                'amount_minor' => $amount,
                'paid_from' => $paidFrom,
                'approval_status' => $expense->approval_status,
            ], $branchId);

            return $expense;
        });
    }

    /**
     * Accept an expense. For drawer cash this is when the cash leaves the
     * drawer's custody and Finance hears about it, exactly once.
     */
    public function approveExpense(Expense $expense, User $by, ?string $note = null): Expense
    {
        return DB::transaction(function () use ($expense, $by, $note) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->approval_status === Expense::APPROVED) {
                return $locked;
            }
            if (! in_array($locked->approval_status, [Expense::PENDING, Expense::RECORDED], true)) {
                throw ValidationException::withMessages(['expense' => 'This expense was already '.$locked->approval_status.'.']);
            }
            if ($locked->recorded_by === $by->id) {
                throw ValidationException::withMessages(['expense' => 'Someone else has to approve an expense you recorded.']);
            }
            $before = $locked->approval_status;
            if ($before === Expense::PENDING && $locked->paid_from === Expense::CASH) {
                $shift = Shift::query()->whereKey($locked->shift_id)->lockForUpdate()->firstOrFail();
                if ($shift->isApproved()) {
                    throw ValidationException::withMessages(['expense' => 'The shift is already approved. Reject this expense and record it against the open shift.']);
                }
                $this->move($locked->branch_id, $shift->id, CashMovement::EXPENSE, -$locked->amount_minor, $by,
                    'expense:'.$locked->id.':drawer', $locked->description, ['expense_id' => $locked->id]);
                $this->outbox->record('finance', 'finance.cash.moved', 1, 'expense:'.$locked->id, [
                    'reference' => $locked->id,
                    'branch_id' => $locked->branch_id,
                    'currency' => Money::currency(),
                    'moved_on' => $locked->incurred_on->toDateString(),
                    'direction' => 'out',
                    'counterpart' => 'expense',
                    'amount_minor' => $locked->amount_minor,
                    'description' => $locked->category.': '.$locked->description,
                    'expense_account' => null,
                    'moved_by' => $by->name,
                ]);
            }
            $locked->forceFill([
                'approval_status' => Expense::APPROVED,
                'approved_by' => $by->id,
                'approved_at' => now(),
                'decision_note' => $this->note($note),
            ])->save();
            $this->audit->record($by, 'expense.approved', $locked, ['approval_status' => $before], [
                'approval_status' => Expense::APPROVED,
                'amount_minor' => $locked->amount_minor,
                'paid_from' => $locked->paid_from,
            ], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * Refuse a drawer expense. Nothing left the drawer's books, so the cash
     * is still expected at the count. The expense stays on record.
     */
    public function rejectExpense(Expense $expense, User $by, string $note): Expense
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['decision_note' => 'Say why the expense is refused.']);
        }

        return DB::transaction(function () use ($expense, $by, $note) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->approval_status !== Expense::PENDING) {
                throw ValidationException::withMessages(['expense' => 'Only a pending drawer expense can be refused.']);
            }
            if ($locked->recorded_by === $by->id) {
                throw ValidationException::withMessages(['expense' => 'Someone else has to decide an expense you recorded.']);
            }
            $locked->forceFill([
                'approval_status' => Expense::REJECTED,
                'rejected_by' => $by->id,
                'rejected_at' => now(),
                'decision_note' => mb_substr($note, 0, 250),
            ])->save();
            $this->audit->record($by, 'expense.rejected', $locked, ['approval_status' => Expense::PENDING], [
                'approval_status' => Expense::REJECTED,
                'note' => $note,
            ], $locked->branch_id);

            return $locked;
        });
    }

    private function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 250);
    }

    /**
     * Move cash from the open drawer into the petty box. Finance is not told:
     * the cash has not left the business.
     */
    public function fundPetty(Shift $shift, int $amount, User $by, ?string $note): void
    {
        DB::transaction(function () use ($shift, $amount, $by, $note) {
            if (! $shift->isOpen()) {
                throw ValidationException::withMessages(['amount' => 'The shift is not open.']);
            }

            if ($amount < 1) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount.']);
            }

            if ($this->drawer($shift->id) < $amount) {
                throw ValidationException::withMessages(['amount' => 'The drawer does not hold that much.']);
            }

            $this->move($shift->branch_id, $shift->id, CashMovement::PETTY_TRANSFER, -$amount, $by, null, $note);
            $this->move($shift->branch_id, $shift->id, CashMovement::PETTY_IN, $amount, $by, null, $note);
            $this->audit->record($by, 'petty.funded', $shift, null, ['amount_minor' => $amount], $shift->branch_id);
        });
    }
}
