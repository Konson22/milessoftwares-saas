<?php

namespace App\Finance;

use App\Models\Budget;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Budget approval, the usual way: when the organization turns it on, a new
 * budget is a draft; whoever sets budgets submits it, and someone else
 * holding finance.budgets.approve approves it or returns it to draft with a
 * note. Only approved budgets count for budget control and the dashboard
 * (budget against actual can show a draft, labelled). An approved budget is
 * not changed in place: it is revised back to draft first, audited, and
 * approved again. Nobody approves a budget they submitted.
 *
 * Off by default: budgets are approved as they are made, as before.
 */
class BudgetApprovals
{
    public const PERMISSION = 'finance.budgets.approve';

    public function __construct(private readonly Audit $audit) {}

    public function enabled(): bool
    {
        return Workspace::current()->budget_approval ?? false;
    }

    /**
     * The status a new budget starts with.
     */
    public function initialStatus(): string
    {
        return $this->enabled() ? Budget::DRAFT : Budget::APPROVED;
    }

    /**
     * Turns approval on or off (finance.approvals.configure), audited.
     * Budgets keep their status either way.
     *
     * @throws ValidationException before the workspace is provisioned
     */
    public function configure(bool $on): Workspace
    {
        return DB::transaction(function () use ($on) {
            $workspace = Workspace::query()->lockForUpdate()->first() ?? throw ValidationException::withMessages(['budget_approval' => 'This organization is not set up yet.']);
            $before = ['budget_approval' => $workspace->budget_approval];
            $workspace->forceFill(['budget_approval' => $on])->save();
            $this->audit->record('approval_rules.budget_approval_changed', $workspace, $before, ['budget_approval' => $on]);

            return $workspace;
        });
    }

    /**
     * Whether the budget's name and amounts may be changed now: always while
     * approval is off; else only as a draft.
     *
     * @throws ValidationException
     */
    public function assertEditable(Budget $budget): void
    {
        if ($budget->status === Budget::DRAFT || ($budget->status === Budget::APPROVED && ! $this->enabled())) {
            return;
        }

        throw ValidationException::withMessages(['budget' => $budget->status === Budget::SUBMITTED
            ? "{$budget->name} is waiting for approval: it changes once it is returned to draft."
            : "{$budget->name} is approved: revise it to change it, and it is approved again."]);
    }

    /**
     * @throws ValidationException when it is not a draft
     */
    public function submit(Budget $budget, User $by): Budget
    {
        return $this->move($budget, Budget::DRAFT, Budget::SUBMITTED, $by, ['submitted_by' => $by->id, 'submitted_at' => now(), 'status_note' => null], 'budget.submitted');
    }

    /**
     * @throws ValidationException when it is not submitted, or $by submitted it
     */
    public function approve(Budget $budget, User $by): Budget
    {
        return $this->move($budget, Budget::SUBMITTED, Budget::APPROVED, $by, ['approved_by' => $by->id, 'approved_at' => now()], 'budget.approved', notOwn: true);
    }

    /**
     * Sends a submitted budget back to draft with what to change.
     *
     * @throws ValidationException when it is not submitted, or $by submitted it
     */
    public function returnToDraft(Budget $budget, string $note, User $by): Budget
    {
        return $this->move($budget, Budget::SUBMITTED, Budget::DRAFT, $by, ['status_note' => $note], 'budget.returned', $note, notOwn: true);
    }

    /**
     * Takes an approved budget back to draft to change it; until approved
     * again it no longer counts for budget control.
     *
     * @throws ValidationException when it is not approved, or approval is off (it is changed directly then)
     */
    public function revise(Budget $budget, string $note, User $by): Budget
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages(['budget' => 'Budgets are changed directly while budget approval is off.']);
        }

        return $this->move($budget, Budget::APPROVED, Budget::DRAFT, $by, ['status_note' => $note, 'approved_by' => null, 'approved_at' => null], 'budget.revised', $note);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function move(Budget $budget, string $from, string $to, User $by, array $changes, string $action, ?string $note = null, bool $notOwn = false): Budget
    {
        return DB::transaction(function () use ($budget, $from, $to, $by, $changes, $action, $note, $notOwn) {
            $locked = Budget::query()->whereKey($budget->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== $from) {
                throw ValidationException::withMessages(['budget' => "{$locked->name} is {$locked->status}, not {$from}."]);
            }
            if ($notOwn && $locked->submitted_by === $by->id) {
                throw ValidationException::withMessages(['budget' => "You submitted {$locked->name}: someone else approves it."]);
            }

            $locked->forceFill(['status' => $to] + $changes)->save();
            $this->audit->record($action, $locked, ['status' => $from], ['status' => $to] + ($note === null ? [] : ['note' => $note]), $by);

            return $locked;
        });
    }
}
