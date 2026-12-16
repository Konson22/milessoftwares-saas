<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\PaymentRequest;
use App\Models\Supplier;
use App\Models\Workspace;

/*
| Budget control (App\Finance\BudgetControl): with it on, a bill or expense
| request that takes an expense account over the year's budget is refused,
| or held for approval, until someone who sets budgets allows it with a
| reason, which goes in the audit trail. Members act with the catalog roles.
*/

function bcRole(string $role): array
{
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ($catalog['roles'] as $entry) {
        if ($entry['key'] === $role) {
            return $entry['permissions'];
        }
    }

    throw new RuntimeException("No role {$role}.");
}

function bcAs(string $role): void
{
    if (! isset(test()->people[$role])) {
        test()->people[$role] = test()->platformUser(['name' => $role, 'email' => str_replace('_', '-', $role).'@acme.test']);
    }
    test()->actingAsMember('acme', bcRole($role), user: test()->people[$role]);
}

function bcUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function bcAccount(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

/** A 2026 budget of $amount on account $code, organization-wide or for a cost centre. */
function bcBudget(string $name, string $code, int $amountMinor, ?string $costCentre = null): void
{
    test()->asTenant('acme', function () use ($name, $code, $amountMinor, $costCentre) {
        $budget = Budget::query()->create(['fiscal_year_id' => FiscalYear::query()->whereDate('starts_on', '2026-01-01')->sole()->id, 'name' => $name, 'cost_centre_id' => $costCentre]);
        BudgetLine::query()->create(['budget_id' => $budget->id, 'account_id' => Account::query()->where('code', $code)->sole()->id, 'period' => 3, 'amount_minor' => $amountMinor]);
    });
}

function bcBill(string $code, string $amount, array $extra = [])
{
    $supplier = test()->asTenant('acme', fn () => Supplier::query()->firstOrCreate(['name' => 'Office supplies']));
    $line = ['account_id' => bcAccount($code), 'description' => 'Supplies', 'amount' => $amount] + array_intersect_key($extra, ['cost_centre_id' => 1]);

    return test()->post(bcUrl('bills'), ['supplier_id' => $supplier->id, 'bill_date' => '2026-10-01', 'lines' => [$line]] + array_diff_key($extra, ['cost_centre_id' => 1]));
}

function bcControl(bool $on): void
{
    bcAs('system_administrator');
    test()->put(bcUrl('budgets/control'), ['budget_control' => $on ? '1' : '0'])->assertSessionHasNoErrors();
}

beforeEach(function () {
    $this->people = new ArrayObject;
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    bcAs('chief_accountant');
    $this->post(bcUrl('periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
    bcBudget('Plan', '6900', 100_00);
});

it('changes nothing while budget control is off', function () {
    bcAs('accountant');
    bcBill('6900', '250')->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => Bill::query()->count()))->toBe(1);
});

it('is switched on and off only by those who set the approval rules, and audited', function () {
    bcAs('finance_manager');
    $this->put(bcUrl('budgets/control'), ['budget_control' => '1'])->assertForbidden();

    bcControl(true);
    expect($this->asTenant('acme', fn () => Workspace::query()->sole()->budget_control))->toBeTrue()
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'approval_rules.budget_changed')->sole()->after))->toBe(['budget_control' => true]);
});

it('refuses a bill over budget unless someone who sets budgets allows it with a reason', function () {
    bcControl(true);

    bcAs('accountant');
    bcBill('6900', '60')->assertSessionHasNoErrors();
    bcBill('6900', '50')->assertSessionHasErrors(['budget_override' => 'Over budget: 6900 Other expenses by 10.00. Ask someone who sets budgets to allow it.']);
    bcBill('6900', '50', ['budget_override' => 'Urgent'])->assertSessionHasErrors('budget_override'); // no right to override
    bcBill('6900', '40')->assertSessionHasNoErrors(); // exactly the budget

    // An account the budget leaves out has a budget of zero.
    bcBill('6200', '5')->assertSessionHasErrors('budget_override');

    // A Finance Manager who may also record bills overrides, with a reason.
    $this->actingAsMember('acme', [...bcRole('finance_manager'), 'finance.bills.manage'], user: $this->platformUser(['email' => 'fm-bills@acme.test']));
    bcBill('6900', '30')->assertSessionHasErrors('budget_override');
    bcBill('6900', '30', ['budget_override' => 'Board approved extra workshop'])->assertSessionHasNoErrors();

    $override = $this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'budget.overridden')->sole());
    expect($override->after['reason'])->toBe('Board approved extra workshop')
        ->and($override->after['overruns'][0]['overMinor'])->toBe(30_00)
        ->and($this->asTenant('acme', fn () => Bill::query()->count()))->toBe(3);
});

it('uses a cost centre\'s own budget, the organization-wide one otherwise, and leaves a year without budgets alone', function () {
    bcControl(true);
    bcAs('chief_accountant');
    $this->post(bcUrl('dimensions'), ['kind' => DimensionValue::COST_CENTRE, 'code' => 'FLD', 'name' => 'Field office'])->assertSessionHasNoErrors();
    $this->post(bcUrl('dimensions'), ['kind' => DimensionValue::COST_CENTRE, 'code' => 'HQ', 'name' => 'Head office'])->assertSessionHasNoErrors();
    [$field, $hq] = $this->asTenant('acme', fn () => [DimensionValue::query()->where('code', 'FLD')->sole()->id, DimensionValue::query()->where('code', 'HQ')->sole()->id]);
    bcBudget('Field', '6900', 500_00, $field);

    bcAs('accountant');
    bcBill('6900', '400', ['cost_centre_id' => $field])->assertSessionHasNoErrors();  // field budget 500
    bcBill('6900', '101', ['cost_centre_id' => $hq])->assertSessionHasErrors('budget_override'); // falls to Plan: 100
    bcBill('6900', '100', ['cost_centre_id' => $hq])->assertSessionHasNoErrors();
    bcBill('6900', '101', ['cost_centre_id' => $field])->assertSessionHasErrors('budget_override'); // 400 + 101 > 500

    bcAs('chief_accountant');
    $this->post(bcUrl('periods/years'), ['starts_on' => '2027-01-01', 'months' => 12])->assertSessionHasNoErrors();
    bcAs('accountant');
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->firstOrCreate(['name' => 'Office supplies']));
    $this->post(bcUrl('bills'), [
        'supplier_id' => $supplier->id, 'bill_date' => '2027-02-01',
        'lines' => [['account_id' => bcAccount('6900'), 'description' => 'No budget yet', 'amount' => '9000']],
    ])->assertSessionHasNoErrors();
});

it('holds an expense request over budget for approval, counts waiting requests, and needs the approver\'s reason', function () {
    bcControl(true);
    $request = fn (string $amount) => test()->post(bcUrl('payment-requests'), [
        'kind' => 'expense', 'account_id' => bcAccount('1010'), 'other_account_id' => bcAccount('6900'),
        'amount' => $amount, 'pay_on' => '2026-10-05', 'description' => 'Workshop',
    ]);

    bcAs('finance_officer');
    $request('70')->assertSessionHasNoErrors();
    $request('40')->assertSessionHasNoErrors(); // 70 still waiting + 40 > 100
    [$within, $over] = $this->asTenant('acme', fn () => PaymentRequest::query()->orderBy('number')->get()->all());
    // Below the approval limit: the first is ready to pay, the second waits for approval.
    expect($within->status)->toBe(PaymentRequest::APPROVED)
        ->and($over->status)->toBe(PaymentRequest::PENDING_APPROVAL)
        ->and($over->details['over_budget'][0]['overMinor'])->toBe(10_00);

    bcAs('finance_manager');
    $this->post(bcUrl("payment-requests/{$over->id}/approve"))->assertSessionHasErrors('budget_override');
    $this->post(bcUrl("payment-requests/{$over->id}/approve"), ['budget_override' => 'Donor agreed reallocation'])->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => $over->refresh()->status))->toBe(PaymentRequest::APPROVED)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'budget.overridden')->sole()->subject_id))->toBe($over->id);
});
