<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\BillDraft;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\BudgetTransfer;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\Supplier;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Budget versions and scopes (App\Finance\Budgets, BudgetControl): a
| revision replaces the budget it revises once approved, a forecast never
| controls, and budgets of a project (or any dimension value) control the
| spending tagged with it or a value under it.
*/

function bvAs(string $role): void
{
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
    $permissions = collect($catalog['roles'])->firstWhere('key', $role)['permissions'];
    test()->people[$role] ??= test()->platformUser(['name' => $role, 'email' => str_replace('_', '-', $role).'@acme.test']);
    test()->actingAsMember('acme', $permissions, user: test()->people[$role]);
}

function bvUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function bvAccount(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

/** An approved 2026 budget: period => amount (minor) on 6900. */
function bvBudget(string $name, array $amounts, array $attributes = []): Budget
{
    return test()->asTenant('acme', function () use ($name, $amounts, $attributes) {
        $budget = Budget::query()->create(['fiscal_year_id' => FiscalYear::query()->whereDate('starts_on', '2026-01-01')->sole()->id, 'name' => $name] + $attributes);
        foreach ($amounts as $period => $minor) {
            BudgetLine::query()->create(['budget_id' => $budget->id, 'account_id' => Account::query()->where('code', '6900')->sole()->id, 'period' => $period, 'amount_minor' => $minor]);
        }

        return $budget;
    });
}

function bvBill(string $date, string $amount, array $line = [])
{
    bvAs('accountant');
    $supplier = test()->asTenant('acme', fn () => Supplier::query()->firstOrCreate(['name' => 'Office supplies']));

    return test()->post(bvUrl('bills'), ['supplier_id' => $supplier->id, 'bill_date' => $date, 'lines' => [
        ['account_id' => bvAccount('6900'), 'description' => 'Supplies', 'amount' => $amount] + $line,
    ]]);
}

function bvControl(bool $on): void
{
    bvAs('system_administrator');
    test()->put(bvUrl('budgets/control'), ['budget_control' => $on ? '1' : '0'])->assertSessionHasNoErrors();
}

beforeEach(function () {
    $this->people = new ArrayObject;
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    $this->travelTo('2026-10-25 09:00');
    bvAs('chief_accountant');
    $this->post(bvUrl('periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
});

it('keeps the original controlling until its revision is approved, then shows both', function () {
    $plan = bvBudget('Plan', [3 => 100_00]);
    bvAs('system_administrator');
    $this->put(bvUrl('budgets/approval'), ['budget_approval' => '1'])->assertSessionHasNoErrors();
    bvControl(true);

    bvAs('finance_manager');
    $this->post(bvUrl("budgets/{$plan->id}/revision"), ['name' => 'Plan rev 1'])->assertSessionHasNoErrors();
    $revision = $this->asTenant('acme', fn () => Budget::query()->where('name', 'Plan rev 1')->sole());
    expect($revision->version)->toBe(Budget::REVISED)->and($revision->status)->toBe(Budget::DRAFT)->and($revision->revises_id)->toBe($plan->id);
    $this->put(bvUrl("budgets/{$revision->id}"), ['name' => 'Plan rev 1', 'amounts' => [bvAccount('6900') => [3 => '300']]])->assertSessionHasNoErrors();
    // One revision at a time.
    $this->post(bvUrl("budgets/{$plan->id}/revision"), ['name' => 'Plan rev 2'])->assertSessionHasErrors('budget');

    bvBill('2026-10-01', '150')->assertSessionHasErrors('budget_override'); // the original's 100 still controls

    $this->asTenant('acme', fn () => $revision->forceFill(['status' => Budget::APPROVED])->save());
    bvBill('2026-10-01', '150')->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => Bill::query()->count()))->toBe(1);

    bvAs('finance_manager');
    $this->post(bvUrl("budgets/{$plan->id}/revision"), ['name' => 'Plan rev 2'])->assertSessionHasErrors('budget'); // replaced: revise the revision
    $this->get(bvUrl("reports/budget-vs-actual?budget={$revision->id}&from=1&to=12"))->assertInertia(fn (Assert $page) => $page
        ->where('original', 'Plan')
        ->where('expenses.0.originalMinor', 100_00)
        ->where('expenses.0.budgetMinor', 300_00)
        ->where('expenses.0.actualMinor', 150_00));
    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'budget.revised_created')->count()))->toBe(1);
});

it('makes a forecast from actuals for months gone and the budget for the rest, which controls nothing', function () {
    $plan = bvBudget('Plan', [3 => 100_00, 11 => 500_00]);
    bvBill('2026-02-10', '40')->assertSessionHasNoErrors();

    bvAs('finance_manager');
    $this->post(bvUrl("budgets/{$plan->id}/forecast"), ['name' => 'Forecast Oct'])->assertSessionHasNoErrors();
    $forecast = $this->asTenant('acme', fn () => Budget::query()->where('name', 'Forecast Oct')->sole());
    $lines = $this->asTenant('acme', fn () => BudgetLine::query()->where('budget_id', $forecast->id)->orderBy('period')->pluck('amount_minor', 'period')->all());
    expect($forecast->version)->toBe(Budget::FORECAST)->and($lines)->toBe([2 => 40_00, 11 => 500_00]);

    // Under the plan's 600, 40 + 550 fits; under the forecast's 540 it would not.
    bvControl(true);
    bvBill('2026-10-01', '550')->assertSessionHasNoErrors();
});

it('controls spending tagged with a project, or a project under it, against the project\'s budget', function () {
    [$project, $child] = $this->asTenant('acme', function () {
        $project = DimensionValue::query()->create(['kind' => DimensionValue::PROJECT, 'code' => 'P1', 'name' => 'Clinic', 'active' => true]);

        return [$project, DimensionValue::query()->create(['kind' => DimensionValue::PROJECT, 'code' => 'P1-A', 'name' => 'Clinic roof', 'active' => true, 'parent_id' => $project->id])];
    });
    bvAs('finance_manager');
    $year = $this->asTenant('acme', fn () => FiscalYear::query()->sole()->id);
    $this->post(bvUrl('budgets'), ['fiscal_year_id' => $year, 'name' => 'Clinic', 'scope_id' => $project->id])->assertSessionHasNoErrors();
    $budget = $this->asTenant('acme', fn () => Budget::query()->sole());
    expect($budget->dimension_value_id)->toBe($project->id)->and($budget->cost_centre_id)->toBeNull();
    $this->put(bvUrl("budgets/{$budget->id}"), ['name' => 'Clinic', 'amounts' => [bvAccount('6900') => [3 => '100']]])->assertSessionHasNoErrors();
    bvControl(true);

    bvBill('2026-10-01', '80', ['project_id' => $project->id])->assertSessionHasNoErrors();
    bvBill('2026-10-02', '30', ['project_id' => $child->id])->assertSessionHasErrors('budget_override');
    // Not tagged: no budget covers it (no organization-wide budget).
    bvBill('2026-10-02', '30')->assertSessionHasNoErrors();

    $this->get(bvUrl("reports/budget-vs-actual?budget={$budget->id}&from=1&to=12"))->assertInertia(fn (Assert $page) => $page
        ->where('budget.costCentre', 'P1 · Clinic')
        ->where('expenses.0.actualMinor', 80_00));
});

it('moves budget between expense accounts and months, within what is unspent, approved by someone else', function () {
    $plan = bvBudget('Plan', [3 => 100_00]);
    $this->asTenant('acme', fn () => Account::query()->create(['code' => '6910', 'name' => 'Training', 'type' => 'expense', 'active' => true]));
    bvBill('2026-03-10', '30')->assertSessionHasNoErrors();
    $move = fn (string $amount, array $extra = []) => $this->post(bvUrl("budgets/{$plan->id}/transfers"), $extra + [
        'from_account_id' => bvAccount('6900'), 'from_period' => 3, 'to_account_id' => bvAccount('6910'), 'to_period' => 5, 'amount' => $amount, 'reason' => 'Training moved to May',
    ]);

    // Approval off: applied at once. 30 of the 100 is spent, so 70 at most.
    bvAs('finance_manager');
    $move('80')->assertSessionHasErrors('amount');
    $move('50')->assertSessionHasNoErrors();
    $lines = fn () => $this->asTenant('acme', fn () => BudgetLine::query()->where('budget_id', $plan->id)->get()->mapWithKeys(fn ($line) => [$line->account->code.'/'.$line->period => $line->amount_minor])->sort()->all());
    expect($lines())->toBe(['6900/3' => 50_00, '6910/5' => 50_00]);
    $move('10', ['to_account_id' => bvAccount('4000')])->assertSessionHasErrors('from_account_id'); // not an expense account

    // Approval on: waits, then someone else applies it; the requester cannot.
    bvAs('system_administrator');
    $this->put(bvUrl('budgets/approval'), ['budget_approval' => '1'])->assertSessionHasNoErrors();
    bvAs('finance_manager');
    $move('20')->assertSessionHasNoErrors();
    $move('10')->assertSessionHasErrors('amount'); // 50 budgeted, 30 spent, 20 already asked for
    $transfer = $this->asTenant('acme', fn () => BudgetTransfer::query()->where('status', 'pending')->sole());
    $this->post(bvUrl("budget-transfers/{$transfer->id}/approve"))->assertSessionHasErrors('transfer');
    expect($lines())->toBe(['6900/3' => 50_00, '6910/5' => 50_00]);

    $this->people['finance_manager'] = $this->platformUser(['name' => 'Second manager', 'email' => 'second@acme.test']);
    bvAs('finance_manager');
    $this->post(bvUrl("budget-transfers/{$transfer->id}/approve"))->assertSessionHasNoErrors();
    expect($lines())->toBe(['6900/3' => 30_00, '6910/5' => 70_00]);
    $this->post(bvUrl("budget-transfers/{$transfer->id}/reject"), ['note' => 'Late'])->assertSessionHasErrors('transfer');

    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'budget.transfer_applied')->count()))->toBe(2);
    $this->get(bvUrl("budgets/{$plan->id}"))->assertInertia(fn (Assert $page) => $page->has('transfers', 2)->where('transfers.0.status', 'applied'));
});

it('counts bills held for approval as committed, without counting a bill twice when it is approved', function () {
    $plan = bvBudget('Plan', [10 => 100_00]);
    bvAs('system_administrator');
    $this->put(bvUrl('bill-approvals/settings'), ['bill_approval' => '1'])->assertSessionHasNoErrors();
    bvControl(true);

    bvBill('2026-10-01', '70')->assertSessionHasNoErrors(); // held: committed, not in the books
    $this->get(bvUrl("reports/budget-vs-actual?budget={$plan->id}&from=1&to=12"))->assertInertia(fn (Assert $page) => $page
        ->where('expenses.0.actualMinor', 0)
        ->where('expenses.0.committedMinor', 70_00)
        ->where('expenses.0.availableMinor', 30_00));

    // A second held bill of 40: with the 70 committed, approving it goes past 100.
    bvBill('2026-10-02', '40')->assertSessionHasNoErrors();
    [$draft, $second] = $this->asTenant('acme', fn () => BillDraft::query()->orderBy('number')->get()->all());
    bvAs('finance_manager');
    $this->post(bvUrl("bill-approvals/{$second->id}/approve"))->assertSessionHasErrors('budget_override');
    $this->post(bvUrl("bill-approvals/{$second->id}/reject"), ['reason' => 'Over budget'])->assertSessionHasNoErrors();

    // Approving the first checks it once: 70 of 100.
    $this->post(bvUrl("bill-approvals/{$draft->id}/approve"))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => Bill::query()->count()))->toBe(1);
    $this->get(bvUrl("reports/budget-vs-actual?budget={$plan->id}&from=1&to=12"))->assertInertia(fn (Assert $page) => $page
        ->where('expenses.0.actualMinor', 70_00)
        ->where('expenses.0.committedMinor', 0)
        ->where('expenses.0.availableMinor', 30_00));
});

it('moves budget from one cost centre\'s budget to another\'s, approved by someone else, the total unchanged', function () {
    [$juba, $wau] = $this->asTenant('acme', fn () => [
        DimensionValue::query()->create(['kind' => DimensionValue::COST_CENTRE, 'code' => 'JUBA', 'name' => 'Juba', 'active' => true]),
        DimensionValue::query()->create(['kind' => DimensionValue::COST_CENTRE, 'code' => 'WAU', 'name' => 'Wau', 'active' => true]),
    ]);
    $from = bvBudget('Juba', [3 => 100_00], ['cost_centre_id' => $juba->id]);
    $to = bvBudget('Wau', [3 => 40_00], ['cost_centre_id' => $wau->id]);
    $move = fn (string $amount, array $extra = []) => $this->post(bvUrl("budgets/{$from->id}/transfers"), $extra + [
        'from_account_id' => bvAccount('6900'), 'from_period' => 3, 'to_account_id' => bvAccount('6900'), 'to_period' => 3,
        'to_budget_id' => $to->id, 'amount' => $amount, 'reason' => 'Wau clinic needs more',
    ]);
    $amount = fn (Budget $budget) => $this->asTenant('acme', fn () => (int) BudgetLine::query()->where('budget_id', $budget->id)->sum('amount_minor'));

    bvAs('system_administrator');
    $this->put(bvUrl('budgets/approval'), ['budget_approval' => '1'])->assertSessionHasNoErrors();
    bvAs('finance_manager');
    $move('150')->assertSessionHasErrors('amount'); // only 100 is budgeted in Juba
    $move('25')->assertSessionHasNoErrors();
    $transfer = $this->asTenant('acme', fn () => BudgetTransfer::query()->where('status', 'pending')->sole());
    expect($transfer->to_budget_id)->toBe($to->id)
        ->and([$amount($from), $amount($to)])->toBe([100_00, 40_00]); // nothing moves until it is approved

    $this->post(bvUrl("budget-transfers/{$transfer->id}/approve"))->assertSessionHasErrors('transfer'); // not by the requester
    $this->people['finance_manager'] = $this->platformUser(['name' => 'Second manager', 'email' => 'second@acme.test']);
    bvAs('finance_manager');
    $this->post(bvUrl("budget-transfers/{$transfer->id}/approve"))->assertSessionHasNoErrors();

    expect([$amount($from), $amount($to)])->toBe([75_00, 65_00])
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->whereIn('action', ['budget.transfer_applied', 'budget.transfer_received'])->count()))->toBe(2);
    // Both budgets list it.
    $this->get(bvUrl("budgets/{$to->id}"))->assertInertia(fn (Assert $page) => $page->has('transfers', 1)->where('transfers.0.otherBudget.direction', 'from')->where('transfers.0.otherBudget.name', 'Juba'));
    $this->get(bvUrl("budgets/{$from->id}"))->assertInertia(fn (Assert $page) => $page->where('transfers.0.otherBudget.direction', 'to')->has('otherBudgets', 1));
});

it('refuses a transfer to a budget of another year or one that is not in use', function () {
    $from = bvBudget('Juba', [3 => 100_00]);
    $other = $this->asTenant('acme', fn () => Budget::query()->create(['fiscal_year_id' => FiscalYear::query()->sole()->id, 'name' => 'Draft', 'status' => Budget::DRAFT]));
    bvAs('finance_manager');

    $this->post(bvUrl("budgets/{$from->id}/transfers"), [
        'from_account_id' => bvAccount('6900'), 'from_period' => 3, 'to_account_id' => bvAccount('6900'), 'to_period' => 4,
        'to_budget_id' => $other->id, 'amount' => '10', 'reason' => 'Test',
    ])->assertSessionHasErrors('budget');
    expect($this->asTenant('acme', fn () => BudgetTransfer::query()->count()))->toBe(0);
});
