<?php

use App\Models\Account;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\FiscalYear;
use App\Models\Journal;
use App\Models\PurchaseOrderCommitment;
use App\Models\Supplier;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 8c purchase orders (App\Finance\PostEvent): orders issued in
| Procurement held as commitments against budgets until billed, released
| when cancelled, closed or reopened for amendment.
*/

const PO_ORDER = '01b2b2b2-0000-7000-8000-000000000001';

function poCommit(int $revision, int $total, string $issuedOn = '2026-10-05')
{
    return test()->sendEvent('finance.purchase_order.committed', 'purchase_order:'.PO_ORDER.":r{$revision}", [
        'order_id' => PO_ORDER, 'order_number' => 'PO-00007', 'revision' => $revision, 'supplier_name' => 'Juba Builders',
        'issued_on' => $issuedOn, 'currency' => 'SSP', 'total_minor' => $total, 'expense_account' => '6900',
    ], source: 'procurement');
}

function poRelease(int $revision, string $reason)
{
    return test()->sendEvent('finance.purchase_order.released', 'purchase_order:'.PO_ORDER.":r{$revision}:{$reason}", [
        'order_id' => PO_ORDER, 'order_number' => 'PO-00007', 'revision' => $revision, 'released_on' => '2026-10-08', 'reason' => $reason,
    ], source: 'procurement');
}

function poOrder(): PurchaseOrderCommitment
{
    return test()->asTenant('acme', fn () => PurchaseOrderCommitment::query()->sole());
}

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->publishEventKeys();
    $this->setUpFinance('acme');
});

it('holds an issued order as a commitment, follows amendments, and bills against it', function () {
    poCommit(1, 500_00)->assertCreated();
    expect(poOrder()->status)->toBe(PurchaseOrderCommitment::OPEN)->and(poOrder()->remainingMinor())->toBe(500_00)
        ->and($this->asTenant('acme', fn () => Journal::query()->count()))->toBe(0);

    // Amended: released, then re-issued at a new total.
    poRelease(1, 'amended')->assertCreated();
    expect(poOrder()->remainingMinor())->toBe(0);
    poCommit(2, 450_00)->assertCreated();
    expect(poOrder()->revision)->toBe(2)->and(poOrder()->total_minor)->toBe(450_00);

    $this->sendEvent('finance.bill.received', 'supplier_invoice:1', [
        'bill_number' => 'PO-00007/INV-1', 'supplier_reference' => 'INV-1', 'supplier_name' => 'Juba Builders', 'supplier_id' => '01b2b2b2-0000-7000-8000-0000000000aa',
        'currency' => 'SSP', 'total_minor' => 300_00, 'tax_minor' => 0, 'received_on' => '2026-10-12', 'purchase_order_id' => PO_ORDER,
        'lines' => [['description' => 'Works', 'quantity' => 1, 'amount_minor' => 300_00, 'expense_account' => '6900']],
    ], source: 'procurement')->assertCreated();
    expect(poOrder()->remainingMinor())->toBe(150_00)
        ->and($this->asTenant('acme', fn () => Bill::query()->sole()->purchase_order_commitment_id))->toBe(poOrder()->id);

    poRelease(2, 'closed')->assertCreated();
    expect(poOrder()->status)->toBe(PurchaseOrderCommitment::RELEASED)->and(poOrder()->remainingMinor())->toBe(0);

    $this->actingAsMember('acme', ['finance.payables.view'], user: $this->platformUser(['name' => 'Viewer', 'email' => 'viewer@acme.test']));
    $this->get($this->workspaceUrl('acme', 'purchase-orders?status=released'))->assertInertia(fn (Assert $page) => $page
        ->component('purchase-orders/index')
        ->where('orders.0.billedMinor', 300_00)
        ->where('orders.0.bills.0.number', 'PO-00007/INV-1')
        ->where('remainingMinor', 0));
});

it('keeps an order released before its commitment arrived released', function () {
    poRelease(1, 'cancelled')->assertCreated();
    poCommit(1, 500_00)->assertCreated();
    expect(poOrder()->status)->toBe(PurchaseOrderCommitment::RELEASED);
});

it('ignores an older revision that arrives after a newer one', function () {
    poCommit(2, 450_00)->assertCreated();
    poCommit(1, 500_00)->assertCreated();
    expect(poOrder()->revision)->toBe(2)->and(poOrder()->total_minor)->toBe(450_00);
});

it('counts what open orders still have to bill against the organization\'s budget', function () {
    $this->actingAsMember('acme', ['finance.periods.manage', 'finance.journals.view', 'finance.approvals.configure', 'finance.approvals.view', 'finance.reports.view', 'finance.payables.view', 'finance.bills.manage'],
        user: $this->platformUser(['name' => 'Manager', 'email' => 'manager@acme.test']));
    $this->post($this->workspaceUrl('acme', 'periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
    $budget = $this->asTenant('acme', function () {
        $budget = Budget::query()->create(['fiscal_year_id' => FiscalYear::query()->sole()->id, 'name' => 'Plan']);
        BudgetLine::query()->create(['budget_id' => $budget->id, 'account_id' => Account::query()->where('code', '6900')->sole()->id, 'period' => 10, 'amount_minor' => 600_00]);

        return $budget;
    });
    $this->put($this->workspaceUrl('acme', 'budgets/control'), ['budget_control' => '1'])->assertSessionHasNoErrors();
    poCommit(1, 500_00)->assertCreated();

    $this->get($this->workspaceUrl('acme', "reports/budget-vs-actual?budget={$budget->id}&from=10&to=10"))
        ->assertInertia(fn (Assert $page) => $page->where('expenses.0.committedMinor', 500_00)->where('expenses.0.availableMinor', 100_00));

    $supplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Office Mart']));
    $bill = fn (string $amount) => $this->post($this->workspaceUrl('acme', 'bills'), ['supplier_id' => $supplier->id, 'bill_date' => '2026-10-15', 'lines' => [
        ['account_id' => $this->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id), 'description' => 'Supplies', 'amount' => $amount],
    ]]);
    $bill('150')->assertSessionHasErrors('budget_override'); // 500 ordered + 150 > 600
    $bill('100')->assertSessionHasNoErrors();
});
