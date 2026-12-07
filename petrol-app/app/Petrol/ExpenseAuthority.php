<?php

namespace App\Petrol;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpensePolicy;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Money;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Access\CurrentAccess;

/**
 * Who may authorise an expense (audit 2026-12-07, G10, G11).
 *
 * Levels, per currency, from the policy in force for the branch (or the
 * organisation default):
 *
 * - cashier: up to `cashier_limit_minor` per expense, and while today's
 *   self-authorised total stays within `cashier_daily_minor`, the person
 *   recording it authorises it alone. Shown as self-authorised.
 * - manager: above that, someone else with `petrol.expenses.approve` at the
 *   branch, up to `manager_limit_minor`.
 * - admin: above the manager limit, the owner or an organisation-wide
 *   approver only.
 *
 * With no policy the cashier limit is 0: every drawer expense needs a second
 * person, as before. Categories marked "always approve" skip the cashier level.
 */
class ExpenseAuthority
{
    public const EXCEPTION_SPLIT = 'expense_split';

    /**
     * @return array{id: string|null, currency: string, cashier_limit_minor: int, cashier_daily_minor: int|null, manager_limit_minor: int|null, receipt_required: bool}
     */
    public function policy(string $branchId, string $currency): array
    {
        $currency = strtoupper($currency);
        $policy = ExpensePolicy::query()->where('branch_id', $branchId)->where('currency', $currency)->whereNull('effective_to')->latest('effective_from')->first()
            ?? ExpensePolicy::query()->whereNull('branch_id')->where('currency', $currency)->whereNull('effective_to')->latest('effective_from')->first();

        return [
            'id' => $policy?->id,
            'currency' => $currency,
            'cashier_limit_minor' => (int) ($policy?->cashier_limit_minor ?? 0),
            'cashier_daily_minor' => $policy?->cashier_daily_minor,
            'manager_limit_minor' => $policy?->manager_limit_minor,
            'receipt_required' => (bool) ($policy?->receipt_required ?? false),
        ];
    }

    /** Today's self-authorised drawer spending by this person, in this currency, not reversed. */
    public function selfAuthorisedToday(string $branchId, string $userId, string $currency, ?string $except = null): int
    {
        return (int) Expense::query()
            ->where('branch_id', $branchId)
            ->where('recorded_by', $userId)
            ->where('self_authorised', true)
            ->where('approval_status', Expense::APPROVED)
            ->where('payment_status', '!=', Expense::REVERSED)
            ->where(fn ($query) => $query->where('currency', strtoupper($currency))->when(strtoupper($currency) === Money::currency(), fn ($q) => $q->orWhereNull('currency')))
            ->whereDate('incurred_on', BusinessDate::today())
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->sum('approved_minor');
    }

    /**
     * The level an amount needs, and whether the recorder may authorise it alone.
     *
     * @param  array{cashier_limit_minor: int, cashier_daily_minor: int|null, manager_limit_minor: int|null}  $policy
     * @return array{level: string, self: bool, reason: string|null}
     */
    public function level(array $policy, ?ExpenseCategory $category, int $amount, int $spentToday): array
    {
        $manager = $policy['manager_limit_minor'];
        $above = $manager !== null && $amount > $manager ? Expense::LEVEL_ADMIN : Expense::LEVEL_MANAGER;

        if ($category?->always_approve) {
            return ['level' => $above, 'self' => false, 'reason' => 'This category always needs approval.'];
        }
        if ($amount > $policy['cashier_limit_minor']) {
            return ['level' => $above, 'self' => false, 'reason' => $policy['cashier_limit_minor'] > 0 ? 'Above the cashier limit.' : null];
        }
        if ($policy['cashier_daily_minor'] !== null && $spentToday + $amount > $policy['cashier_daily_minor']) {
            return ['level' => $above, 'self' => false, 'reason' => 'Today\'s self-authorised total would pass the daily limit.'];
        }

        return ['level' => Expense::LEVEL_CASHIER, 'self' => true, 'reason' => null];
    }

    /** The owner, or someone holding the approve permission at every branch. */
    public function isOrganisationApprover(): bool
    {
        $access = app(CurrentAccess::class)->get();

        return $access !== null && ($access->isOwner
            || ($access->allowsIn(Permissions::EXPENSES_APPROVE) && $access->branchesFor(Permissions::EXPENSES_APPROVE) === null));
    }

    /**
     * Refuse an approval outside the approver's own authority.
     *
     * @param  array{manager_limit_minor: int|null}  $policy
     */
    public function assertMayApprove(Expense $expense, User $by, int $amount, array $policy): void
    {
        if ($expense->recorded_by === $by->id) {
            throw ValidationException::withMessages(['expense' => 'Someone else has to approve an expense you asked for.']);
        }
        if ($this->isOrganisationApprover()) {
            return;
        }
        if ($expense->required_level === Expense::LEVEL_ADMIN) {
            throw ValidationException::withMessages(['expense' => 'This amount is above the branch manager limit. The business owner or an organisation-wide approver decides it.']);
        }
        if ($policy['manager_limit_minor'] !== null && $amount > $policy['manager_limit_minor']) {
            throw ValidationException::withMessages(['approved_amount' => 'That is above your approval limit of '.Money::format($policy['manager_limit_minor'], $policy['currency'] ?? Money::currency()).'.']);
        }
    }

    /**
     * Two or more self-authorised expenses by one person within a day, same
     * category or same payee, together above the per-expense limit: possibly
     * one expense split to stay under it. Flagged for a manager, not refused.
     *
     * @param  array{cashier_limit_minor: int, currency: string}  $policy
     */
    public function flagSplit(Expense $expense, ?Shift $shift, User $by, array $policy): void
    {
        if (! $expense->self_authorised || $policy['cashier_limit_minor'] < 1) {
            return;
        }
        $related = Expense::query()
            ->where('branch_id', $expense->branch_id)
            ->where('recorded_by', $expense->recorded_by)
            ->where('self_authorised', true)
            ->where('payment_status', '!=', Expense::REVERSED)
            ->whereKeyNot($expense->id)
            ->where('created_at', '>=', now()->subDay())
            ->where(function ($query) use ($expense) {
                $query->where('category_id', $expense->category_id);
                if ($expense->payee !== null && $expense->payee !== '') {
                    $query->orWhereRaw('lower(payee) = ?', [mb_strtolower((string) $expense->payee)]);
                }
            })
            ->get();
        $total = (int) $related->sum('approved_minor') + (int) $expense->approved_minor;
        if ($related->isEmpty() || $total <= $policy['cashier_limit_minor']) {
            return;
        }
        app(ShiftExceptions::class)->raise($expense->branch_id, $shift, self::EXCEPTION_SPLIT, ShiftException::WARNING,
            $by->name.' authorised '.($related->count() + 1).' related expenses within a day, '.Money::format($total, $policy['currency'])
                .' together, above the '.Money::format($policy['cashier_limit_minor'], $policy['currency']).' limit for one expense. Check they were not one expense split up.',
            $by, 'expense_split:'.$expense->id, [
                'source_type' => 'expense',
                'source_id' => $expense->id,
                'expected' => $policy['cashier_limit_minor'],
                'actual' => $total,
                'unit' => $policy['currency'],
                'evidence' => ['expense_ids' => $related->pluck('id')->push($expense->id)->all()],
            ]);
    }
}
