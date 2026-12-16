<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\BudgetTransfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Budget transfers (virements), the usual way: budget moved from one
 * expense account and month of an approved budget in use to another
 * account or month of the same budget, with a reason. Its total never
 * changes. At most what the source month holds, and what the source account
 * has not spent in the year, less transfers out of it still waiting.
 *
 * While budget approval is on (BudgetApprovals), someone else holding
 * finance.budgets.approve applies or rejects it; otherwise it applies at
 * once. Requests and decisions are in the audit trail.
 */
class BudgetTransfers
{
    public function __construct(
        private readonly BudgetApprovals $approvals,
        private readonly Budgets $budgets,
        private readonly Audit $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function request(Budget $budget, Account $from, int $fromPeriod, Account $to, int $toPeriod, int $amountMinor, string $reason, User $by): BudgetTransfer
    {
        return DB::transaction(function () use ($budget, $from, $fromPeriod, $to, $toPeriod, $amountMinor, $reason, $by) {
            $locked = $this->inUse($budget);
            $periods = $locked->year->periods()->count();
            if ($from->type !== AccountType::Expense || $to->type !== AccountType::Expense) {
                throw ValidationException::withMessages(['from_account_id' => 'Budget moves between expense accounts.']);
            }
            if ($fromPeriod < 1 || $fromPeriod > $periods || $toPeriod < 1 || $toPeriod > $periods) {
                throw ValidationException::withMessages(['from_period' => 'Choose months of the budget\'s year.']);
            }
            if ($from->is($to) && $fromPeriod === $toPeriod) {
                throw ValidationException::withMessages(['to_account_id' => 'Move it to another account or month.']);
            }
            if ($amountMinor <= 0) {
                throw ValidationException::withMessages(['amount' => 'The amount is more than zero.']);
            }

            $transfer = BudgetTransfer::query()->create([
                'budget_id' => $locked->id,
                'from_account_id' => $from->id,
                'from_period' => $fromPeriod,
                'to_account_id' => $to->id,
                'to_period' => $toPeriod,
                'amount_minor' => $amountMinor,
                'reason' => $reason,
                'status' => BudgetTransfer::PENDING,
                'requested_by' => $by->id,
            ]);
            $this->assertAvailable($locked, $transfer);
            $this->audit->record('budget.transfer_requested', $locked, null, $this->terms($transfer), $by);

            return $this->approvals->enabled() ? $transfer : $this->apply($locked, $transfer, $by, null);
        });
    }

    /**
     * Applies a waiting transfer, checked again now.
     *
     * @throws ValidationException when it is not waiting, $by requested it, or the money is no longer there
     */
    public function approve(BudgetTransfer $transfer, User $by, ?string $note = null): BudgetTransfer
    {
        return DB::transaction(function () use ($transfer, $by, $note) {
            $locked = $this->waiting($transfer, $by);
            $budget = $this->inUse($locked->budget);
            $this->assertAvailable($budget, $locked);

            return $this->apply($budget, $locked, $by, $note);
        });
    }

    /**
     * @throws ValidationException when it is not waiting, or $by requested it
     */
    public function reject(BudgetTransfer $transfer, string $note, User $by): BudgetTransfer
    {
        return DB::transaction(function () use ($transfer, $note, $by) {
            $locked = $this->waiting($transfer, $by);
            $locked->forceFill(['status' => BudgetTransfer::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record('budget.transfer_rejected', $locked->budget, null, $this->terms($locked) + ['note' => $note], $by);

            return $locked;
        });
    }

    private function apply(Budget $budget, BudgetTransfer $transfer, User $by, ?string $note): BudgetTransfer
    {
        $this->move($budget, $transfer->from_account_id, $transfer->from_period, -$transfer->amount_minor);
        $this->move($budget, $transfer->to_account_id, $transfer->to_period, $transfer->amount_minor);
        $transfer->forceFill(['status' => BudgetTransfer::APPLIED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();
        $this->audit->record('budget.transfer_applied', $budget, null, $this->terms($transfer), $by);

        return $transfer;
    }

    private function move(Budget $budget, string $accountId, int $period, int $deltaMinor): void
    {
        $line = BudgetLine::query()->where('budget_id', $budget->id)->where('account_id', $accountId)->where('period', $period)->lockForUpdate()->first();
        $amount = ($line->amount_minor ?? 0) + $deltaMinor;
        match (true) {
            $line === null => BudgetLine::query()->create(['budget_id' => $budget->id, 'account_id' => $accountId, 'period' => $period, 'amount_minor' => $amount]),
            $amount === 0 => $line->delete(),
            default => $line->forceFill(['amount_minor' => $amount])->save(),
        };
    }

    /**
     * The budget locked, refused unless approved, not a forecast, and not
     * replaced by an approved revision.
     *
     * @throws ValidationException
     */
    private function inUse(Budget $budget): Budget
    {
        $locked = Budget::query()->with('year')->whereKey($budget->id)->lockForUpdate()->firstOrFail();
        if (! Budget::query()->controlling()->whereKey($locked->id)->exists()) {
            throw ValidationException::withMessages(['budget' => "Budget moves within an approved budget in use; {$locked->name} is not one."]);
        }

        return $locked;
    }

    /**
     * @throws ValidationException
     */
    private function waiting(BudgetTransfer $transfer, User $by): BudgetTransfer
    {
        $locked = BudgetTransfer::query()->with('budget')->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== BudgetTransfer::PENDING) {
            throw ValidationException::withMessages(['transfer' => 'This transfer was decided already.']);
        }
        if ($locked->requested_by === $by->id) {
            throw ValidationException::withMessages(['transfer' => 'You asked for this transfer: someone else decides it.']);
        }

        return $locked;
    }

    /**
     * The source month holds the amount, and the source account has it
     * unspent in the year, counting other transfers out still waiting.
     *
     * @throws ValidationException
     */
    private function assertAvailable(Budget $budget, BudgetTransfer $transfer): void
    {
        $out = fn ($query) => $query->where('budget_id', $budget->id)->where('status', BudgetTransfer::PENDING)
            ->where('from_account_id', $transfer->from_account_id)->whereKeyNot($transfer->id);
        $lines = BudgetLine::query()->where('budget_id', $budget->id)->where('account_id', $transfer->from_account_id);

        $month = (int) (clone $lines)->where('period', $transfer->from_period)->sum('amount_minor')
            - (int) BudgetTransfer::query()->where($out)->where('from_period', $transfer->from_period)->sum('amount_minor');
        if ($transfer->amount_minor > $month) {
            throw ValidationException::withMessages(['amount' => 'At most '.Money::toMajor(max($month, 0)).' is budgeted in that month.']);
        }

        $budget->loadMissing('year.periods');
        $first = $budget->year->periods->first();
        $last = $budget->year->periods->last();
        $spent = 0;
        if ($first !== null && $last !== null) {
            foreach ($this->budgets->report($budget, $first, $last)['expenses'] as $row) {
                if ($row['id'] === $transfer->from_account_id) {
                    $spent = $row['actualMinor'];
                }
            }
        }
        $unspent = (int) (clone $lines)->sum('amount_minor') - $spent - (int) BudgetTransfer::query()->where($out)->sum('amount_minor');
        if ($transfer->amount_minor > $unspent) {
            throw ValidationException::withMessages(['amount' => 'At most '.Money::toMajor(max($unspent, 0)).' of that account\'s budget is unspent this year.']);
        }
    }

    /**
     * @return array<string, int|string>
     */
    private function terms(BudgetTransfer $transfer): array
    {
        return [
            'from_account_id' => $transfer->from_account_id,
            'from_period' => $transfer->from_period,
            'to_account_id' => $transfer->to_account_id,
            'to_period' => $transfer->to_period,
            'amount_minor' => $transfer->amount_minor,
            'reason' => $transfer->reason,
        ];
    }
}
