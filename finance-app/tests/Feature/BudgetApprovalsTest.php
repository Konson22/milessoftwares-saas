<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\FiscalYear;
use App\Models\Supplier;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Budget approval (App\Finance\BudgetApprovals), the usual way: off by
| default; when on, a new budget is a draft until submitted and approved by
| someone else, and only approved budgets count for budget control. Members
| act with the catalog roles.
*/

function bgRole(string $role): array
{
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ($catalog['roles'] as $entry) {
        if ($entry['key'] === $role) {
            return $entry['permissions'];
        }
    }

    throw new RuntimeException("No role {$role}.");
}

function bgAs(string $role, string $who = ''): void
{
    $key = $role.$who;
    if (! isset(test()->people[$key])) {
        test()->people[$key] = test()->platformUser(['name' => $key, 'email' => str_replace('_', '-', $key).'@acme.test']);
    }
    test()->actingAsMember('acme', bgRole($role), user: test()->people[$key]);
}

function bgUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

/** A 2026 budget made through the page, with 100.00 on 6900 in March. */
function bgBudget(string $name = 'Plan'): Budget
{
    bgAs('finance_manager');
    test()->post(bgUrl('budgets'), ['fiscal_year_id' => test()->year, 'name' => $name])->assertSessionHasNoErrors();
    $budget = test()->asTenant('acme', fn () => Budget::query()->where('name', $name)->sole());
    $account = test()->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id);
    test()->put(bgUrl("budgets/{$budget->id}"), ['name' => $name, 'amounts' => [$account => [3 => '100']]])->assertSessionHasNoErrors();

    return $budget->fresh();
}

function bgBill(string $amount)
{
    bgAs('accountant');
    $supplier = test()->asTenant('acme', fn () => Supplier::query()->firstOrCreate(['name' => 'Office supplies']));
    $account = test()->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id);

    return test()->post(bgUrl('bills'), ['supplier_id' => $supplier->id, 'bill_date' => '2026-10-01', 'lines' => [['account_id' => $account, 'description' => 'Paper', 'amount' => $amount]]]);
}

function bgSettings(array $settings): void
{
    bgAs('system_administrator');
    foreach ($settings as $path => $body) {
        test()->put(bgUrl($path), $body)->assertSessionHasNoErrors();
    }
}

beforeEach(function () {
    $this->people = new ArrayObject;
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    bgAs('chief_accountant');
    $this->post(bgUrl('periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
    $this->year = $this->asTenant('acme', fn () => FiscalYear::query()->sole()->id);
});

it('approves budgets as they are made while approval is off', function () {
    $budget = bgBudget();

    expect($budget->status)->toBe(Budget::APPROVED)->and($budget->approved_by)->toBeNull();
    bgSettings(['budgets/control' => ['budget_control' => '1']]);
    bgBill('150')->assertSessionHasErrors('budget_override');
});

it('is switched on only by those who set the approval rules, and audited', function () {
    bgAs('finance_manager');
    $this->put(bgUrl('budgets/approval'), ['budget_approval' => '1'])->assertForbidden();

    bgSettings(['budgets/approval' => ['budget_approval' => '1']]);
    expect($this->asTenant('acme', fn () => Workspace::query()->sole()->budget_approval))->toBeTrue()
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'approval_rules.budget_approval_changed')->sole()->after))->toBe(['budget_approval' => true]);
    $this->get(bgUrl('approval-rules'))->assertInertia(fn (Assert $page) => $page->where('budgets.approval', true));
});

it('counts a budget for control only once someone else approves it', function () {
    bgSettings(['budgets/control' => ['budget_control' => '1'], 'budgets/approval' => ['budget_approval' => '1']]);
    $budget = bgBudget();
    expect($budget->status)->toBe(Budget::DRAFT);

    // A draft controls nothing: the year has no approved budget.
    bgBill('150')->assertSessionHasNoErrors();

    bgAs('finance_manager');
    $this->post(bgUrl("budgets/{$budget->id}/submit"))->assertSessionHasNoErrors();
    // Waiting: not changed in place, and not approved by whoever submitted it.
    $this->put(bgUrl("budgets/{$budget->id}"), ['name' => 'Plan B'])->assertSessionHasErrors('budget');
    $this->post(bgUrl("budgets/{$budget->id}/approve"))->assertSessionHasErrors('budget');
    bgBill('1')->assertSessionHasNoErrors();

    bgAs('finance_manager', 'B');
    $this->get(bgUrl("budgets/{$budget->id}"))->assertInertia(fn (Assert $page) => $page->where('approval.canDecide', true));
    $this->post(bgUrl("budgets/{$budget->id}/approve"))->assertSessionHasNoErrors();
    $budget = $budget->fresh();
    expect($budget->status)->toBe(Budget::APPROVED)
        ->and($budget->approved_by)->toBe($this->people['finance_managerB']->id)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'budget.approved')->count()))->toBe(1);

    // Approved: now it controls spending (151 already posted against 100).
    bgBill('1')->assertSessionHasErrors('budget_override');
    expect($this->asTenant('acme', fn () => Bill::query()->count()))->toBe(2);
});

it('returns a submitted budget to draft with a note', function () {
    bgSettings(['budgets/approval' => ['budget_approval' => '1']]);
    $budget = bgBudget();
    $this->post(bgUrl("budgets/{$budget->id}/submit"))->assertSessionHasNoErrors();

    // Without the right to approve, no decision.
    bgAs('accountant');
    $this->post(bgUrl("budgets/{$budget->id}/return"), ['reason' => 'x'])->assertForbidden();

    bgAs('finance_manager', 'B');
    $this->post(bgUrl("budgets/{$budget->id}/return"), ['reason' => 'Rent is too low'])->assertSessionHasNoErrors();
    $budget = $budget->fresh();
    expect($budget->status)->toBe(Budget::DRAFT)->and($budget->status_note)->toBe('Rent is too low');

    // A draft is changed again.
    bgAs('finance_manager');
    $this->put(bgUrl("budgets/{$budget->id}"), ['name' => 'Plan'])->assertSessionHasNoErrors();
});

it('revises an approved budget back to draft, out of control until approved again', function () {
    bgSettings(['budgets/control' => ['budget_control' => '1'], 'budgets/approval' => ['budget_approval' => '1']]);
    $budget = bgBudget();
    $this->post(bgUrl("budgets/{$budget->id}/submit"))->assertSessionHasNoErrors();
    bgAs('finance_manager', 'B');
    $this->post(bgUrl("budgets/{$budget->id}/approve"))->assertSessionHasNoErrors();

    bgAs('finance_manager');
    $this->put(bgUrl("budgets/{$budget->id}"), ['name' => 'Plan'])->assertSessionHasErrors('budget');
    $this->delete(bgUrl("budgets/{$budget->id}"))->assertSessionHasErrors('budget');
    $this->post(bgUrl("budgets/{$budget->id}/revise"), ['reason' => 'Mid-year review'])->assertSessionHasNoErrors();

    $budget = $budget->fresh();
    expect($budget->status)->toBe(Budget::DRAFT)
        ->and($budget->approved_by)->toBeNull()
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'budget.revised')->sole()->after))->toBe(['status' => Budget::DRAFT, 'note' => 'Mid-year review']);
    bgBill('500')->assertSessionHasNoErrors();
});

it('leaves budgets that existed before approval was turned on approved', function () {
    $budget = bgBudget();
    bgSettings(['budgets/approval' => ['budget_approval' => '1']]);

    expect($budget->fresh()->status)->toBe(Budget::APPROVED);
    bgAs('finance_manager');
    $this->get(bgUrl('budgets'))->assertInertia(fn (Assert $page) => $page->where('budgets.0.status', Budget::APPROVED));
});
