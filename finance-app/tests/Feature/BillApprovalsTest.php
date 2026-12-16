<?php

use App\Models\Account;
use App\Models\ApprovalStep;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\BillDraft;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\FiscalYear;
use App\Models\Journal;
use App\Models\Supplier;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Bill approval (App\Finance\BillApprovals), the usual way: off by default;
| when on, a bill entered by hand waits as a draft outside the books,
| payables and budgets until someone else holding finance.bills.approve
| approves it, which records it. Members act with the catalog roles.
*/

function baRole(string $role): array
{
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ($catalog['roles'] as $entry) {
        if ($entry['key'] === $role) {
            return $entry['permissions'];
        }
    }

    throw new RuntimeException("No role {$role}.");
}

function baAs(string $role, string $who = ''): void
{
    $key = $role.$who;
    if (! isset(test()->people[$key])) {
        test()->people[$key] = test()->platformUser(['name' => $key, 'email' => str_replace('_', '-', $key).'@acme.test']);
    }
    test()->actingAsMember('acme', baRole($role), user: test()->people[$key]);
}

function baUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function baBill(string $amount, array $extra = [])
{
    $supplier = test()->asTenant('acme', fn () => Supplier::query()->firstOrCreate(['name' => 'Office supplies']));
    $account = test()->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id);

    return test()->post(baUrl('bills'), $extra + [
        'supplier_id' => $supplier->id,
        'bill_date' => '2026-10-01',
        'memo' => 'Stationery',
        'lines' => [['account_id' => $account, 'description' => 'Paper', 'amount' => $amount]],
    ]);
}

function baDraft(): BillDraft
{
    return test()->asTenant('acme', fn () => BillDraft::query()->orderByDesc('number')->firstOrFail());
}

function baCount(string $model): int
{
    return test()->asTenant('acme', fn () => $model::query()->count());
}

function baTurnOn(?string $threshold = null): void
{
    baAs('system_administrator');
    test()->put(baUrl('bill-approvals/settings'), ['bill_approval' => '1', 'threshold' => $threshold])->assertSessionHasNoErrors();
}

beforeEach(function () {
    $this->people = new ArrayObject;
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    $this->travelTo('2026-10-20 09:00');
});

it('records bills at once while approval is off', function () {
    baAs('accountant');
    baBill('250')->assertSessionHasNoErrors();

    expect(baCount(Bill::class))->toBe(1)->and(baCount(BillDraft::class))->toBe(0);
});

it('is switched on only by those who set the approval rules, and audited', function () {
    baAs('finance_manager');
    $this->put(baUrl('bill-approvals/settings'), ['bill_approval' => '1'])->assertForbidden();

    baTurnOn('100');
    $workspace = $this->asTenant('acme', fn () => Workspace::query()->sole());
    expect($workspace->bill_approval)->toBeTrue()
        ->and($workspace->bill_approval_threshold_minor)->toBe(100_00)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'approval_rules.bills_changed')->sole()->after))
        ->toBe(['enabled' => true, 'threshold_minor' => 100_00]);
    $this->get(baUrl('approval-rules'))->assertInertia(fn (Assert $page) => $page
        ->where('bills.enabled', true)
        ->where('bills.threshold', '100.00'));
});

it('holds a bill outside the books until someone else approves it, then records it', function () {
    baTurnOn();
    baAs('accountant');
    baBill('250')->assertRedirect(baUrl('bill-approvals'));
    $draft = baDraft();

    // Waiting: no bill, no journal, nothing owed.
    expect($draft->status)->toBe(BillDraft::PENDING)
        ->and($draft->total_minor)->toBe(250_00)
        ->and(baCount(Bill::class))->toBe(0)
        ->and(baCount(Journal::class))->toBe(0);
    $this->get(baUrl('bills'))->assertInertia(fn (Assert $page) => $page->has('bills', 0)->where('outstandingMinor', 0));

    // Whoever entered it neither approves nor rejects it.
    $this->post(baUrl("bill-approvals/{$draft->id}/approve"))->assertForbidden();
    $this->get(baUrl('bill-approvals'))->assertInertia(fn (Assert $page) => $page
        ->component('bill-approvals/index')
        ->where('pending.0.own', true)
        ->where('pending.0.supplier', 'Office supplies'));

    baAs('finance_manager');
    $this->post(baUrl("bill-approvals/{$draft->id}/approve"), ['comment' => 'Checked against the order'])->assertSessionHasNoErrors();

    $draft = $draft->fresh();
    $bill = $this->asTenant('acme', fn () => Bill::query()->sole());
    $journal = $this->asTenant('acme', fn () => Journal::query()->sole());
    expect($draft->status)->toBe(BillDraft::APPROVED)
        ->and($draft->bill_id)->toBe($bill->id)
        ->and($bill->total_minor)->toBe(250_00)
        ->and($bill->bill_date->toDateString())->toBe('2026-10-01')
        ->and($journal->created_by)->toBe($this->people['accountant']->id)
        ->and($journal->approved_by)->toBe($this->people['finance_manager']->id)
        ->and($this->asTenant('acme', fn () => ApprovalStep::query()->where('subject_id', $draft->id)->sole()->comment))->toBe('Checked against the order')
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'bill_draft.approved')->count()))->toBe(1);

    // Approved once only.
    $this->post(baUrl("bill-approvals/{$draft->id}/approve"))->assertSessionHasErrors('draft');
});

it('holds only bills from the threshold up', function () {
    baTurnOn('100');
    baAs('accountant');
    baBill('99.99')->assertSessionHasNoErrors();
    baBill('100')->assertSessionHasNoErrors();

    expect(baCount(Bill::class))->toBe(1)->and(baCount(BillDraft::class))->toBe(1);
});

it('refuses a supplier reference already waiting for approval', function () {
    baTurnOn();
    baAs('accountant');
    baBill('250', ['supplier_reference' => 'INV-7'])->assertSessionHasNoErrors();
    baBill('250', ['supplier_reference' => 'inv-7'])->assertSessionHasErrors('supplier_reference');

    expect(baCount(BillDraft::class))->toBe(1);
});

it('needs as many different approvers as the levels say', function () {
    baAs('system_administrator');
    $this->put(baUrl('approval-rules/levels/bill'), ['levels' => [['from' => '1000', 'approvers' => 2]]])->assertSessionHasNoErrors();
    baTurnOn();

    baAs('accountant');
    baBill('1500')->assertSessionHasNoErrors();
    $draft = baDraft();
    expect($draft->approvals_required)->toBe(2);

    baAs('finance_manager');
    $this->post(baUrl("bill-approvals/{$draft->id}/approve"))->assertSessionHasNoErrors();
    expect($draft->fresh()->status)->toBe(BillDraft::PENDING)->and(baCount(Bill::class))->toBe(0);
    $this->post(baUrl("bill-approvals/{$draft->id}/approve"))->assertSessionHasErrors('draft');

    baAs('finance_manager', 'B');
    $this->post(baUrl("bill-approvals/{$draft->id}/approve"))->assertSessionHasNoErrors();
    expect($draft->fresh()->status)->toBe(BillDraft::APPROVED)->and(baCount(Bill::class))->toBe(1);
});

it('returns a bill to whoever entered it, who enters it again from it once', function () {
    baTurnOn();
    baAs('accountant');
    baBill('250', ['supplier_reference' => 'INV-9'])->assertSessionHasNoErrors();
    $first = baDraft();

    baAs('finance_manager');
    $this->post(baUrl("bill-approvals/{$first->id}/return"), ['reason' => 'Wrong account'])->assertSessionHasNoErrors();
    expect($first->fresh()->status)->toBe(BillDraft::RETURNED)->and(baCount(Bill::class))->toBe(0);

    // Someone else cannot correct it in their place.
    baAs('accountant', 'B');
    baBill('250', ['corrects' => $first->id])->assertSessionHasErrors('corrects');

    baAs('accountant');
    $this->get(baUrl('bill-approvals'))->assertInertia(fn (Assert $page) => $page->where('decided.0.canCorrect', true));
    $this->get(baUrl('bills/create?corrects='.$first->id))->assertInertia(fn (Assert $page) => $page
        ->where('corrects.number', $first->number)
        ->where('corrects.note', 'Wrong account')
        ->where('corrects.supplierReference', 'INV-9')
        ->where('corrects.lines.0.amount', '250.00'));

    // The returned one no longer blocks its own reference.
    baBill('240', ['corrects' => $first->id, 'supplier_reference' => 'INV-9'])->assertSessionHasNoErrors();
    $second = baDraft();
    expect($second->corrects_id)->toBe($first->id)->and($second->status)->toBe(BillDraft::PENDING);
    baBill('240', ['corrects' => $first->id])->assertSessionHasErrors('corrects');
});

it('rejects or withdraws a waiting bill without recording it', function () {
    baTurnOn();
    baAs('accountant');
    baBill('250')->assertSessionHasNoErrors();
    $rejected = baDraft();
    baBill('300')->assertSessionHasNoErrors();
    $withdrawn = baDraft();

    $this->post(baUrl("bill-approvals/{$withdrawn->id}/withdraw"))->assertSessionHasNoErrors();
    baAs('finance_manager');
    $this->post(baUrl("bill-approvals/{$withdrawn->id}/withdraw"))->assertForbidden();
    $this->post(baUrl("bill-approvals/{$rejected->id}/reject"), ['reason' => 'Not ours'])->assertSessionHasNoErrors();

    expect($rejected->fresh()->status)->toBe(BillDraft::REJECTED)
        ->and($withdrawn->fresh()->status)->toBe(BillDraft::WITHDRAWN)
        ->and(baCount(Bill::class))->toBe(0);
});

it('checks the budget when the bill is approved, with the approver giving any override', function () {
    baAs('chief_accountant');
    $this->post(baUrl('periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
    $this->asTenant('acme', function () {
        $budget = Budget::query()->create(['fiscal_year_id' => FiscalYear::query()->whereDate('starts_on', '2026-01-01')->sole()->id, 'name' => 'Plan']);
        BudgetLine::query()->create(['budget_id' => $budget->id, 'account_id' => Account::query()->where('code', '6900')->sole()->id, 'period' => 3, 'amount_minor' => 100_00]);
    });
    baAs('system_administrator');
    $this->put(baUrl('budgets/control'), ['budget_control' => '1'])->assertSessionHasNoErrors();
    baTurnOn();

    // Entered while waiting: not checked against the budget yet.
    baAs('accountant');
    baBill('250')->assertSessionHasNoErrors();
    $draft = baDraft();

    baAs('finance_manager');
    $this->post(baUrl("bill-approvals/{$draft->id}/approve"))->assertSessionHasErrors('budget_override');
    expect($draft->fresh()->status)->toBe(BillDraft::PENDING)
        ->and($this->asTenant('acme', fn () => ApprovalStep::query()->where('subject_id', $draft->id)->count()))->toBe(0);

    $this->post(baUrl("bill-approvals/{$draft->id}/approve"), ['budget_override' => 'Board approved'])->assertSessionHasNoErrors();
    expect(baCount(Bill::class))->toBe(1)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'budget.overridden')->sole()->actor_id))->toBe($this->people['finance_manager']->id);
});
