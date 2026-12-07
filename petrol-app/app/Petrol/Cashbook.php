<?php

namespace App\Petrol;

use App\Models\CashierSession;
use App\Models\CashMovement;
use App\Models\Expense;
use App\Models\ExpenseApproval;
use App\Models\ExpenseCategory;
use App\Models\Shift;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\DocumentNumbers;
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
            // G15: whose session this cash moved in.
            'cashier_session_id' => $shiftId === null ? null : CashierSession::query()->where('shift_id', $shiftId)->where('status', CashierSession::OPEN)->latest('opened_at')->value('id'),
        ]);
    }

    /**
     * Record an expense (audit 2026-12-07, G2–G4, G10, G11).
     *
     * Drawer (cash): the spending policy decides. Within the recorder's own
     * limit (per expense and today's total) it is self-authorised and paid
     * out of the open drawer at once. Above it, it waits for an approver of
     * the right level and is paid later, once, by the cashier. Approval never
     * moves cash; payment does.
     *
     * Bank: recorded as before (the bank, not the drawer, pays it).
     * Petty: closed. The petty box let cash leave the drawer with nobody's
     * approval; small expenses are now the cashier's own, within the limit.
     *
     * @param  array{category_id?: string, currency?: string, fx_base?: string, fx_quote?: string, fx_rate_minor?: int, reporting_amount_minor?: int, payee?: string, schedule_id?: string, receipt_path?: string, no_receipt_reason?: string, pay_now?: bool}  $extra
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
            if ($paidFrom === Expense::PETTY) {
                throw ValidationException::withMessages(['paid_from' => 'The petty box is closed. Pay small expenses from the cash desk, within your spending limit.']);
            }

            $currency = strtoupper((string) ($extra['currency'] ?? Money::currency()));
            app(Currencies::class)->assertAccepted($branchId, $currency);

            $authority = app(ExpenseAuthority::class);
            $policy = $authority->policy($branchId, $currency);
            $categoryRow = isset($extra['category_id']) ? ExpenseCategory::query()->find($extra['category_id']) : null;
            $receipt = $extra['receipt_path'] ?? null;
            $noReceipt = trim((string) ($extra['no_receipt_reason'] ?? ''));
            if ($paidFrom === Expense::CASH && $policy['receipt_required'] && $receipt === null && $noReceipt === '') {
                throw ValidationException::withMessages(['receipt' => 'Attach the receipt, or say why there is none.']);
            }

            $locked = null;
            $decision = ['level' => null, 'self' => false, 'reason' => null];
            if ($paidFrom === Expense::CASH) {
                // One drawer at a time: today's self-authorised total is read
                // and used under the shift lock, so two requests cannot both
                // squeeze under the daily limit.
                $open = $shift ?? Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->first();
                $locked = $open === null ? null : Shift::query()->whereKey($open->id)->lockForUpdate()->first();
                $decision = $authority->level($policy, $categoryRow, $amount, $authority->selfAuthorisedToday($branchId, $by->id, $currency));
                if ($decision['self'] && ($locked === null || ! $locked->isOpen())) {
                    throw ValidationException::withMessages(['paid_from' => 'Open a shift before paying an expense from the drawer.']);
                }
            }

            $expense = Expense::query()->create([
                'branch_id' => $branchId,
                'shift_id' => $paidFrom === Expense::CASH ? $locked?->id : $shift?->id,
                'reference' => app(DocumentNumbers::class)->next('expense', 'EXP'),
                'category' => $category,
                'description' => $description,
                'amount_minor' => $amount,
                'requested_minor' => $amount,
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
                'receipt_path' => $receipt,
                'no_receipt_reason' => $noReceipt === '' ? null : mb_substr($noReceipt, 0, 250),
                'approval_status' => $paidFrom === Expense::CASH ? ($decision['self'] ? Expense::APPROVED : Expense::PENDING) : Expense::RECORDED,
                'payment_status' => $paidFrom === Expense::CASH ? Expense::UNPAID : ($paidFrom === Expense::BANK ? 'unpaid' : Expense::PAID),
                'required_level' => $decision['level'],
                'self_authorised' => $decision['self'],
                'approved_minor' => $paidFrom !== Expense::CASH || $decision['self'] ? $amount : null,
                'approved_by' => $decision['self'] ? $by->id : null,
                'approved_at' => $decision['self'] ? now() : null,
                'policy_snapshot' => $paidFrom === Expense::CASH ? $policy : null,
            ]);

            $this->history($expense, $decision['self'] ? 'self_authorised' : 'requested', $decision['level'], $amount, $decision['reason'], $by);
            $this->audit->record($by, 'expense.recorded', $expense, null, [
                'reference' => $expense->reference,
                'amount_minor' => $amount,
                'currency' => $currency,
                'paid_from' => $paidFrom,
                'approval_status' => $expense->approval_status,
                'required_level' => $decision['level'],
            ], $branchId);

            if ($decision['self']) {
                $authority->flagSplit($expense, $locked, $by, $policy);
                if ($extra['pay_now'] ?? true) {
                    return $this->payExpense($expense, $by);
                }
            }

            return $expense;
        });
    }

    /**
     * Approve an expense, for the requested amount or less. Moves no cash:
     * the cashier pays it afterwards. The approver must be someone else and
     * within their own limit (ExpenseAuthority).
     */
    public function approveExpense(Expense $expense, User $by, ?string $note = null, ?int $approvedAmount = null): Expense
    {
        return DB::transaction(function () use ($expense, $by, $note, $approvedAmount) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->approval_status === Expense::APPROVED) {
                return $locked;
            }
            if (! in_array($locked->approval_status, [Expense::PENDING, Expense::RECORDED], true)) {
                throw ValidationException::withMessages(['expense' => 'This expense is '.$locked->approval_status.'.']);
            }
            if ($locked->recorded_by === $by->id) {
                throw ValidationException::withMessages(['expense' => 'Someone else has to approve an expense you recorded.']);
            }
            $requested = (int) ($locked->requested_minor ?? $locked->amount_minor);
            $amount = $approvedAmount ?? $requested;
            if ($amount < 1 || $amount > $requested) {
                throw ValidationException::withMessages(['approved_amount' => 'Approve the requested amount or less.']);
            }
            $currency = strtoupper($locked->currency ?: Money::currency());
            $policy = app(ExpenseAuthority::class)->policy($locked->branch_id, $currency);
            if ($locked->paid_from === Expense::CASH) {
                app(ExpenseAuthority::class)->assertMayApprove($locked, $by, $amount, $policy);
            }

            $before = $locked->approval_status;
            $locked->forceFill([
                'approval_status' => Expense::APPROVED,
                'approved_minor' => $amount,
                'amount_minor' => $amount,
                'reporting_amount_minor' => $this->reported($locked, $amount),
                'approved_by' => $by->id,
                'approved_at' => now(),
                'decision_note' => $this->note($note),
            ])->save();
            $this->history($locked, 'approved', $locked->required_level, $amount, $note, $by);
            $this->audit->record($by, 'expense.approved', $locked, ['approval_status' => $before, 'requested_minor' => $requested], [
                'approval_status' => Expense::APPROVED,
                'approved_minor' => $amount,
                'paid_from' => $locked->paid_from,
            ], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * Pay an approved drawer expense out of the open shift's drawer: once,
     * for the approved amount, only if the drawer holds it in that currency.
     * A self-authorised one is checked again against the daily limit.
     */
    public function payExpense(Expense $expense, User $by): Expense
    {
        return DB::transaction(function () use ($expense, $by) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->paid_from !== Expense::CASH) {
                throw ValidationException::withMessages(['expense' => 'Only a drawer expense is paid at the cash desk.']);
            }
            if ($locked->payment_status === Expense::PAID) {
                return $locked;
            }
            if ($locked->approval_status !== Expense::APPROVED || $locked->payment_status === Expense::REVERSED) {
                throw ValidationException::withMessages(['expense' => 'Only an approved, unpaid expense can be paid.']);
            }
            $shift = Shift::query()->where('branch_id', $locked->branch_id)->where('status', Shift::OPEN)->lockForUpdate()->first();
            if ($shift === null) {
                throw ValidationException::withMessages(['expense' => 'Open a shift before paying from the drawer.']);
            }
            $amount = (int) ($locked->approved_minor ?? $locked->amount_minor);
            $currency = strtoupper($locked->currency ?: Money::currency());

            if ($locked->self_authorised) {
                $policy = app(ExpenseAuthority::class)->policy($locked->branch_id, $currency);
                $today = app(ExpenseAuthority::class)->selfAuthorisedToday($locked->branch_id, $locked->recorded_by, $currency, $locked->id);
                if ($amount > $policy['cashier_limit_minor'] || ($policy['cashier_daily_minor'] !== null && $today + $amount > $policy['cashier_daily_minor'])) {
                    throw ValidationException::withMessages(['amount' => 'This is now above the limit you may authorise alone. Ask a manager to approve it.']);
                }
            }
            $held = $this->drawer($shift->id, $currency);
            if ($held < $amount) {
                throw ValidationException::withMessages(['amount' => 'The drawer holds '.Money::format(max(0, $held), $currency).'. It cannot pay '.Money::format($amount, $currency).'.']);
            }

            $this->move($locked->branch_id, $shift->id, CashMovement::EXPENSE, -$amount, $by, 'expense:'.$locked->id.':drawer', $locked->description, ['expense_id' => $locked->id], $currency);
            $reported = $this->reported($locked, $amount);
            $this->outbox->record('finance', 'finance.cash.moved', 1, 'expense:'.$locked->id, [
                'reference' => $locked->reference ?? $locked->id,
                'branch_id' => $locked->branch_id,
                'currency' => Money::currency(),
                'moved_on' => BusinessDate::today(),
                'direction' => 'out',
                'counterpart' => 'expense',
                'amount_minor' => $reported,
                'description' => $locked->category.': '.$locked->description,
                'expense_account' => null,
                'moved_by' => $by->name,
            ]);
            $locked->forceFill([
                'payment_status' => Expense::PAID,
                'paid_minor' => $amount,
                'paid_by' => $by->id,
                'paid_at' => now(),
                'paid_shift_id' => $shift->id,
                'shift_id' => $shift->id,
            ])->save();
            $this->history($locked, 'paid', null, $amount, null, $by);
            $this->audit->record($by, 'expense.paid', $locked, ['payment_status' => Expense::UNPAID], [
                'payment_status' => Expense::PAID,
                'paid_minor' => $amount,
                'currency' => $currency,
                'shift_id' => $shift->id,
            ], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * Refuse an expense still waiting. Nothing left the drawer. A paid
     * expense is never refused afterwards: it is reversed.
     */
    public function rejectExpense(Expense $expense, User $by, string $note): Expense
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['decision_note' => 'Say why the expense is refused.']);
        }

        return DB::transaction(function () use ($expense, $by, $note) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->approval_status, Expense::OPEN, true)) {
                throw ValidationException::withMessages(['expense' => 'Only an expense waiting for a decision can be refused.']);
            }
            if ($locked->recorded_by === $by->id) {
                throw ValidationException::withMessages(['expense' => 'Someone else has to decide an expense you recorded.']);
            }
            $before = $locked->approval_status;
            $locked->forceFill([
                'approval_status' => Expense::REJECTED,
                'rejected_by' => $by->id,
                'rejected_at' => now(),
                'decision_note' => mb_substr($note, 0, 250),
            ])->save();
            $this->history($locked, 'rejected', $locked->required_level, null, $note, $by);
            $this->audit->record($by, 'expense.rejected', $locked, ['approval_status' => $before], [
                'approval_status' => Expense::REJECTED,
                'note' => $note,
            ], $locked->branch_id);

            return $locked;
        });
    }

    /** The approver asks the requester for more before deciding. */
    public function askExpense(Expense $expense, User $by, string $note): Expense
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['decision_note' => 'Say what you need to know.']);
        }

        return DB::transaction(function () use ($expense, $by, $note) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->approval_status !== Expense::PENDING || $locked->recorded_by === $by->id) {
                throw ValidationException::withMessages(['expense' => 'Only someone else can ask about a waiting expense.']);
            }
            $locked->forceFill(['approval_status' => Expense::CLARIFICATION, 'decision_note' => mb_substr($note, 0, 250)])->save();
            $this->history($locked, 'clarification', $locked->required_level, null, $note, $by);
            $this->audit->record($by, 'expense.clarification', $locked, ['approval_status' => Expense::PENDING], ['approval_status' => Expense::CLARIFICATION, 'note' => $note], $locked->branch_id);

            return $locked;
        });
    }

    /** The requester answers and sends it back. The amount does not change. */
    public function resubmitExpense(Expense $expense, User $by, string $answer, ?string $payee): Expense
    {
        return DB::transaction(function () use ($expense, $by, $answer, $payee) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->approval_status !== Expense::CLARIFICATION || $locked->recorded_by !== $by->id) {
                throw ValidationException::withMessages(['expense' => 'Only the person who asked can answer and resubmit.']);
            }
            $answer = trim($answer);
            if ($answer === '') {
                throw ValidationException::withMessages(['answer' => 'Answer the question.']);
            }
            $locked->forceFill([
                'approval_status' => Expense::PENDING,
                'payee' => $payee !== null && trim($payee) !== '' ? trim($payee) : $locked->payee,
            ])->save();
            $this->history($locked, 'resubmitted', $locked->required_level, null, $answer, $by);
            $this->audit->record($by, 'expense.resubmitted', $locked, ['approval_status' => Expense::CLARIFICATION], ['approval_status' => Expense::PENDING, 'answer' => $answer], $locked->branch_id);

            return $locked;
        });
    }

    /** Withdraw an expense that has not been paid. */
    public function cancelExpense(Expense $expense, User $by, string $reason): Expense
    {
        return DB::transaction(function () use ($expense, $by, $reason) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            $unpaid = in_array($locked->approval_status, [...Expense::OPEN, Expense::APPROVED], true)
                && $locked->paid_from === Expense::CASH && $locked->payment_status === Expense::UNPAID;
            if (! $unpaid) {
                throw ValidationException::withMessages(['expense' => 'Only an unpaid drawer expense can be cancelled.']);
            }
            $before = $locked->approval_status;
            $locked->forceFill(['approval_status' => Expense::CANCELLED, 'decision_note' => $this->note($reason)])->save();
            $this->history($locked, 'cancelled', null, null, $reason, $by);
            $this->audit->record($by, 'expense.cancelled', $locked, ['approval_status' => $before], ['approval_status' => Expense::CANCELLED], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * Reverse a paid drawer expense (the cash came back, or it was recorded
     * wrongly): the paid amount goes back into the open drawer, the original
     * stays on record, and someone other than the payer decides it (G13).
     */
    public function reverseExpense(Expense $expense, User $by, string $reason): Expense
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the payment is reversed.']);
        }

        return DB::transaction(function () use ($expense, $by, $reason) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->payment_status === Expense::REVERSED) {
                return $locked;
            }
            if ($locked->paid_from !== Expense::CASH || $locked->payment_status !== Expense::PAID) {
                throw ValidationException::withMessages(['expense' => 'Only a paid drawer expense can be reversed.']);
            }
            if ($locked->paid_by === $by->id || $locked->recorded_by === $by->id) {
                throw ValidationException::withMessages(['expense' => 'Someone other than the person who asked for or paid it reverses it.']);
            }
            $shift = Shift::query()->where('branch_id', $locked->branch_id)->where('status', Shift::OPEN)->lockForUpdate()->first();
            if ($shift === null) {
                throw ValidationException::withMessages(['expense' => 'Open a shift: the cash comes back into its drawer.']);
            }
            $amount = (int) $locked->paid_minor;
            $currency = strtoupper($locked->currency ?: Money::currency());
            $this->move($locked->branch_id, $shift->id, CashMovement::EXPENSE, $amount, $by, 'expense:'.$locked->id.':reversed', 'Reversed: '.$reason, ['expense_id' => $locked->id], $currency);
            $this->outbox->record('finance', 'finance.cash.moved', 1, 'expense:'.$locked->id.':reversed', [
                'reference' => ($locked->reference ?? $locked->id).'-R',
                'branch_id' => $locked->branch_id,
                'currency' => Money::currency(),
                'moved_on' => BusinessDate::today(),
                'direction' => 'in',
                'counterpart' => 'expense',
                'amount_minor' => $this->reported($locked, $amount),
                'description' => 'Reversed: '.$locked->category.': '.$locked->description,
                'expense_account' => null,
                'moved_by' => $by->name,
            ]);
            $locked->forceFill([
                'payment_status' => Expense::REVERSED,
                'reversed_by' => $by->id,
                'reversed_at' => now(),
                'reversal_reason' => mb_substr($reason, 0, 250),
            ])->save();
            $this->history($locked, 'reversed', null, $amount, $reason, $by);
            $this->audit->record($by, 'expense.reversed', $locked, ['payment_status' => Expense::PAID], ['payment_status' => Expense::REVERSED, 'reason' => $reason], $locked->branch_id);

            return $locked;
        });
    }

    private function history(Expense $expense, string $action, ?string $level, ?int $amount, ?string $note, User $by): void
    {
        ExpenseApproval::query()->create([
            'branch_id' => $expense->branch_id,
            'expense_id' => $expense->id,
            'action' => $action,
            'level' => $level,
            'amount_minor' => $amount,
            'note' => $this->note($note),
            'acted_by' => $by->id,
            'acted_at' => now(),
        ]);
    }

    /** An amount of this expense in the workspace currency, at the expense's rate. */
    private function reported(Expense $expense, int $amount): int
    {
        $requested = (int) ($expense->requested_minor ?? $expense->amount_minor);
        $reported = (int) ($expense->reporting_amount_minor ?? $requested);
        if ($requested <= 0 || $reported === $requested) {
            return $amount;
        }

        return intdiv($amount * $reported + intdiv($requested, 2), $requested);
    }

    private function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 250);
    }

    /**
     * The petty box is closed (audit 2026-12-07, G2): moving drawer cash
     * into it took the cash out of the drawer count with nobody's approval,
     * and petty expenses had no approval at all. Old petty rows stay on record.
     */
    public function fundPetty(Shift $shift, int $amount, User $by, ?string $note): void
    {
        throw ValidationException::withMessages(['amount' => 'The petty box is closed. Pay small expenses from the cash desk, within your spending limit.']);
    }
}
