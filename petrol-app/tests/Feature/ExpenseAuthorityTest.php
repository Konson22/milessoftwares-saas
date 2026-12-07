<?php

use App\Models\Expense;
use App\Models\ExpensePolicy;
use App\Models\FuelProduct;
use App\Petrol\Cashbook;
use App\Support\Money;
use Illuminate\Support\Str;

/*
| Spending authority (audit 2026-12-07, G2–G4, G10, G11, G13).
|
| forecourt() opens a shift with 100.00 in the drawer. The policy below lets
| a cashier spend 50.00 alone per expense and 60.00 alone per day; a branch
| manager approves up to 80.00; above that, the owner.
*/

beforeEach(fn () => petrolWorkspace());

function spendingLimits(?int $cashier = 5000, ?int $daily = 6000, ?int $manager = 8000): void
{
    test()->asTenant('acme', fn () => ExpensePolicy::query()->create([
        'branch_id' => null,
        'currency' => Money::currency(),
        'cashier_limit_minor' => $cashier,
        'cashier_daily_minor' => $daily,
        'manager_limit_minor' => $manager,
        'receipt_required' => false,
        'effective_from' => now(),
        'created_by' => (string) Str::uuid(),
    ]));
}

function spend(string $category, string $amount, string $description = 'Generator diesel', array $more = []): Expense
{
    test()->post(at('expenses'), [
        'category_id' => $category, 'description' => $description, 'amount' => $amount, 'paid_from' => 'cash', ...$more,
    ])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => Expense::query()->latest('created_at')->latest('id')->where('description', $description)->first());
}

it('lets a cashier pay a small expense alone, and escalates once the day passes the daily limit', function () {
    $yard = forecourt();
    spendingLimits();
    $category = expenseCategory();
    $cashier = asCashier();

    $first = spend($category, '40.00', 'Bulbs');
    expect($first->self_authorised)->toBeTrue()
        ->and($first->approval_status)->toBe(Expense::APPROVED)
        ->and($first->payment_status)->toBe(Expense::PAID)
        ->and($first->required_level)->toBe(Expense::LEVEL_CASHIER)
        ->and(drawerNow($yard['shift']))->toBe(6000);

    // 40 + 30 passes today's 60.00: it needs a manager, even though 30 alone is under 50.
    $second = spend($category, '30.00', 'Cleaning');
    expect($second->self_authorised)->toBeFalse()
        ->and($second->approval_status)->toBe(Expense::PENDING)
        ->and($second->required_level)->toBe(Expense::LEVEL_MANAGER)
        ->and(drawerNow($yard['shift']))->toBe(6000);

    // A second cashier has no approval permission at all.
    asCashier();
    $this->post(at("expenses/{$second->id}/approve"))->assertForbidden();
    // The person who asked cannot approve it either.
    $this->actingAs($cashier);
    $this->post(at("expenses/{$second->id}/approve"))->assertForbidden();

    manager();
    $this->post(at("expenses/{$second->id}/approve"))->assertSessionHasNoErrors();
    expect(drawerNow($yard['shift']))->toBe(6000);
    $this->post(at("expenses/{$second->id}/pay"))->assertSessionHasNoErrors();
    expect(drawerNow($yard['shift']))->toBe(3000);
});

it('never pays more than the drawer holds', function () {
    $yard = forecourt();
    $category = expenseCategory();
    asCashier();
    // No policy: the cashier limit is 0, so every drawer expense needs a manager.
    $expense = spend($category, '120.00', 'Pump repair');
    expect($expense->approval_status)->toBe(Expense::PENDING);

    manager();
    $this->post(at("expenses/{$expense->id}/approve"))->assertSessionHasNoErrors();
    $this->post(at("expenses/{$expense->id}/pay"))->assertSessionHasErrors('amount');
    expect(drawerNow($yard['shift']))->toBe(10000)
        ->and($this->asTenant('acme', fn () => $expense->fresh()->payment_status))->toBe(Expense::UNPAID);
});

it('refuses a self-authorised expense the drawer cannot pay, and keeps nothing of it', function () {
    $yard = forecourt();
    spendingLimits(20000, null, null);
    $category = expenseCategory();
    asCashier();
    $this->post(at('expenses'), [
        'category_id' => $category, 'description' => 'Too much', 'amount' => '150.00', 'paid_from' => 'cash',
    ])->assertSessionHasErrors('amount');

    expect($this->asTenant('acme', fn () => Expense::query()->count()))->toBe(0)
        ->and(drawerNow($yard['shift']))->toBe(10000);
});

it('closes the petty box', function () {
    $yard = forecourt();
    $category = expenseCategory();
    $this->post(at('expenses'), [
        'category_id' => $category, 'description' => 'Tea', 'amount' => '5.00', 'paid_from' => 'petty',
    ])->assertSessionHasErrors('paid_from');
    $this->post(at('cash/petty'), ['amount' => '20.00'])->assertSessionHasErrors();

    expect(drawerNow($yard['shift']))->toBe(10000);
});

it('sends an amount above the manager limit to the owner, who may approve less', function () {
    $yard = forecourt();
    spendingLimits();
    $category = expenseCategory();
    asCashier();
    $expense = spend($category, '90.00', 'Generator service');
    expect($expense->required_level)->toBe(Expense::LEVEL_ADMIN);

    manager();
    $this->post(at("expenses/{$expense->id}/approve"))->assertSessionHasErrors('expense');

    $this->actingAsMember('acme', petrolPermissions(), owner: true);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at("expenses/{$expense->id}/approve"), ['approved_amount' => '85.00'])->assertSessionHasNoErrors();
    $this->post(at("expenses/{$expense->id}/pay"))->assertSessionHasNoErrors();

    $expense = $this->asTenant('acme', fn () => $expense->fresh());
    expect($expense->requested_minor)->toBe(9000)
        ->and($expense->approved_minor)->toBe(8500)
        ->and($expense->paid_minor)->toBe(8500)
        ->and(drawerNow($yard['shift']))->toBe(1500);
});

it('reverses a paid expense back into the drawer, by someone other than the payer', function () {
    $yard = forecourt();
    spendingLimits();
    $category = expenseCategory();
    asCashier();
    $expense = spend($category, '40.00', 'Bulbs');
    expect(drawerNow($yard['shift']))->toBe(6000);

    $this->post(at("expenses/{$expense->id}/reverse"), ['reason' => 'Shop refunded'])->assertForbidden();
    manager();
    $this->post(at("expenses/{$expense->id}/reverse"), ['reason' => 'Shop refunded'])->assertSessionHasNoErrors();
    $this->post(at("expenses/{$expense->id}/reverse"), ['reason' => 'Shop refunded'])->assertSessionHasNoErrors();

    $expense = $this->asTenant('acme', fn () => $expense->fresh());
    expect($expense->payment_status)->toBe(Expense::REVERSED)
        ->and(drawerNow($yard['shift']))->toBe(10000)
        ->and(array_count_values(financeEvents())['finance.cash.moved'] ?? 0)->toBe(2);
});

it('flags self-authorised expenses that look like one split up', function () {
    forecourt();
    spendingLimits();
    $category = expenseCategory();
    asCashier();
    spend($category, '30.00', 'Paint, part one');
    expect(exceptionsOf('expense_split'))->toHaveCount(0);
    spend($category, '30.00', 'Paint, part two');

    expect(exceptionsOf('expense_split'))->toHaveCount(1);
});

it('lets the approver ask a question and the requester answer it', function () {
    forecourt();
    $category = expenseCategory();
    $cashier = asCashier();
    $expense = spend($category, '20.00', 'Rope');

    manager();
    $this->post(at("expenses/{$expense->id}/ask"), ['decision_note' => 'Which pump?'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $expense->fresh()->approval_status))->toBe(Expense::CLARIFICATION);

    $this->actingAs($cashier);
    $this->post(at("expenses/{$expense->id}/resubmit"), ['answer' => 'Pump 2'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $expense->fresh()->approval_status))->toBe(Expense::PENDING);
});

it('pays a dollar expense from the dollar drawer', function () {
    $yard = forecourt();
    $product = $this->asTenant('acme', fn () => FuelProduct::query()->where('code', 'PMS')->sole());
    $this->actingAsMember('acme', petrolPermissions(), owner: true);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('rates'), ['base_currency' => 'USD', 'quote_currency' => 'SSP', 'rate' => '7800'])->assertSessionHasNoErrors();
    $this->post(at('settings/prices'), ['fuel_product_id' => $product->id, 'selling_price' => '1.00', 'currency' => 'USD'])->assertSessionHasNoErrors();
    $this->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'],
        'litres' => '5',
        'attendant_id' => $yard['attendant'],
        'collected_by' => 'cashier',
        'payments' => [['method_id' => $yard['cash'], 'amount' => '5.00']],
    ])->assertRedirect();
    $category = expenseCategory();

    asCashier();
    $expense = spend($category, '2.00', 'Bolts', ['currency' => 'USD']);
    manager();
    $this->post(at("expenses/{$expense->id}/approve"))->assertSessionHasNoErrors();
    $this->post(at("expenses/{$expense->id}/pay"))->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => app(Cashbook::class)->drawer($yard['shift'], 'USD')))->toBe(300)
        ->and(drawerNow($yard['shift']))->toBe(10000)
        ->and($this->asTenant('acme', fn () => $expense->fresh()->reporting_amount_minor))->toBe(1560000);
});

it('lets only the owner or an organisation-wide manager set spending limits', function () {
    forecourt();
    $this->post(at('expenses/policies'), ['currency' => Money::currency(), 'scope' => 'branch', 'cashier_limit' => '50.00'])->assertForbidden();

    $this->actingAsMember('acme', petrolPermissions(), owner: true);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('expenses/policies'), ['currency' => Money::currency(), 'scope' => 'organization', 'cashier_limit' => '50.00', 'manager_limit' => '40.00'])
        ->assertSessionHasErrors('manager_limit');
    $this->post(at('expenses/policies'), ['currency' => Money::currency(), 'scope' => 'organization', 'cashier_limit' => '50.00', 'manager_limit' => '80.00'])
        ->assertSessionHasNoErrors();
    $this->post(at('expenses/policies'), ['currency' => Money::currency(), 'scope' => 'organization', 'cashier_limit' => '30.00'])
        ->assertSessionHasNoErrors();

    $policies = $this->asTenant('acme', fn () => ExpensePolicy::query()->orderBy('effective_from')->orderBy('id')->get());
    expect($policies)->toHaveCount(2)
        ->and($policies->whereNull('effective_to')->sole()->cashier_limit_minor)->toBe(3000);
});
