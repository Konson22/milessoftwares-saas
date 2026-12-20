<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\SupplierCredit;
use App\Models\SupplierPayment;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 8a supplier and customer accounts (App\Finance\SupplierAccounts):
| payment terms, debit notes, amounts on account set against bills later,
| and statements.
*/

const SA_CLERK = [
    'finance.payables.view', 'finance.bills.manage', 'finance.payments.view', 'finance.payments.prepare', 'finance.payments.disburse',
    'finance.receivables.view', 'finance.receivables.manage', 'finance.journals.view',
];

function saUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function saAccount(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

function saBalance(string $code): int
{
    return test()->asTenant('acme', function () use ($code) {
        $account = Account::query()->where('code', $code)->sole();

        return (int) $account->lines()->sum('debit_minor') - (int) $account->lines()->sum('credit_minor');
    });
}

function saBill(Supplier $supplier, string $date, string $amount, ?string $dueOn = null): Bill
{
    test()->post(saUrl('bills'), ['supplier_id' => $supplier->id, 'bill_date' => $date, 'due_on' => $dueOn, 'lines' => [
        ['account_id' => saAccount('6900'), 'description' => 'Supplies', 'amount' => $amount],
    ]])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => Bill::query()->orderByDesc('number')->firstOrFail());
}

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    $this->travelTo('2026-10-20 09:00');
    $this->actingAsMember('acme', SA_CLERK, user: $this->platformUser(['name' => 'Clerk', 'email' => 'clerk@acme.test']));
    $this->post(saUrl('suppliers'), ['name' => 'Office Mart', 'payment_terms_days' => '30'])->assertSessionHasNoErrors();
    $this->supplier = $this->asTenant('acme', fn () => Supplier::query()->sole());
});

it('dates a bill by the supplier\'s terms, and sets a payment left on account against a later bill', function () {
    $first = saBill($this->supplier, '2026-09-01', '100');
    expect($first->due_on->toDateString())->toBe('2026-10-01');
    expect(saBill($this->supplier, '2026-09-02', '10', '2026-09-05')->due_on->toDateString())->toBe('2026-09-05');

    // An advance: paid with nothing set against bills.
    $this->payThroughRequest(['kind' => 'supplier', 'supplier_id' => $this->supplier->id, 'account_id' => saAccount('1010'), 'amount' => '150', 'pay_on' => '2026-10-02', 'description' => 'Advance'])->assertSessionHasNoErrors();
    $payment = $this->asTenant('acme', fn () => SupplierPayment::query()->sole());

    $apply = fn (Bill $bill, string $amount) => $this->post(saUrl("supplier-payments/{$payment->id}/apply"), ['bill_id' => $bill->id, 'amount' => $amount]);
    $apply($first, '120')->assertSessionHasErrors('amount'); // only 100 outstanding
    $apply($first, '100')->assertSessionHasNoErrors();
    $later = saBill($this->supplier, '2026-10-10', '80');
    $apply($later, '60')->assertSessionHasErrors('amount'); // 50 left on account
    $apply($later, '50')->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => [$first->fresh()->outstanding(), $later->fresh()->outstanding()]))->toBe([0, 30_00])
        ->and(saBalance('2000'))->toBe(-40_00); // 190 billed, 150 paid

    $this->get(saUrl("suppliers/{$this->supplier->id}/statement?from=2026-10-01&to=2026-10-31"))->assertInertia(fn (Assert $page) => $page
        ->component('suppliers/statement')
        ->where('openingMinor', 110_00)
        ->has('rows', 2)
        ->where('rows.0.paymentMinor', 150_00)
        ->where('rows.1.balanceMinor', 40_00)
        ->where('closingMinor', 40_00));
    $this->get(saUrl("suppliers/{$this->supplier->id}/statement?from=2026-10-01&to=2026-10-31&export=1"))->assertOk()->assertDownload();
});

it('records a debit note against a bill, leaves the rest on account, and sets it against another bill', function () {
    $bill = saBill($this->supplier, '2026-10-01', '60');
    $other = saBill($this->supplier, '2026-10-05', '100');
    $stranger = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Elsewhere']));

    $note = fn (array $extra) => $this->post(saUrl("suppliers/{$this->supplier->id}/debit-notes"), $extra + [
        'credited_on' => '2026-10-12', 'reason' => 'Overcharged',
        'lines' => [['account_id' => saAccount('6900'), 'description' => 'Price difference', 'amount' => '90']],
    ]);
    $note(['reason' => ''])->assertSessionHasErrors('reason');
    $note(['bill_id' => $bill->id])->assertSessionHasNoErrors();

    $credit = $this->asTenant('acme', fn () => SupplierCredit::query()->sole());
    expect($credit->number)->toBe('DN-00001')->and($credit->applied_minor)->toBe(60_00)->and($credit->unapplied())->toBe(30_00)
        ->and($this->asTenant('acme', fn () => $bill->fresh()->outstanding()))->toBe(0)
        ->and(saBalance('6900'))->toBe(70_00)
        ->and(saBalance('2000'))->toBe(-70_00);

    $strangerBill = saBill($stranger, '2026-10-06', '20');
    $this->post(saUrl("supplier-credits/{$credit->id}/apply"), ['bill_id' => $strangerBill->id, 'amount' => '10'])->assertSessionHasErrors('bill_id');
    $this->post(saUrl("supplier-credits/{$credit->id}/apply"), ['bill_id' => $other->id, 'amount' => '40'])->assertSessionHasErrors('amount');
    $this->post(saUrl("supplier-credits/{$credit->id}/apply"), ['bill_id' => $other->id, 'amount' => '30'])->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => $other->fresh()->outstanding()))->toBe(70_00)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->whereIn('action', ['debit_note.recorded', 'supplier_credit.applied'])->count()))->toBe(3);
    $this->get(saUrl("suppliers/{$this->supplier->id}"))->assertInertia(fn (Assert $page) => $page->where('supplier.paymentTermsDays', 30)->has('openBills', 1));
});

it('gives a customer an open-item statement of their unpaid invoices', function () {
    $raise = fn (string $customer, string $issued, string $due) => $this->post(saUrl('invoices'), [
        'customer_name' => $customer, 'issued_on' => $issued, 'due_on' => $due,
        'lines' => [['account_id' => saAccount('4900'), 'description' => 'Training', 'amount' => '200']],
    ])->assertSessionHasNoErrors();
    $raise('Juba Clinic', '2026-08-01', '2026-08-31');
    $raise('Juba Clinic', '2026-10-01', '2026-10-31');
    $raise('Wau School', '2026-10-01', '2026-10-31');

    $this->get(saUrl('customer-statement?customer=Juba Clinic'))->assertInertia(fn (Assert $page) => $page
        ->component('invoices/statement')
        ->has('customers', 2)
        ->has('rows', 2)
        ->where('rows.0.daysOverdue', 50)
        ->where('totalMinor', 400_00));
    $this->get(saUrl('customer-statement?customer=Juba Clinic&export=1'))->assertOk()->assertDownload();
    expect($this->asTenant('acme', fn () => Invoice::query()->count()))->toBe(3);
});

it('keeps a supplier\'s bank details encrypted, shows only the last four digits, and audits a change without the values', function () {
    $url = saUrl("suppliers/{$this->supplier->id}");
    $save = fn (array $bank) => $this->put($url, ['name' => 'Office Mart'] + $bank)->assertSessionHasNoErrors();

    $save(['bank' => 'Co-op Bank', 'account_name' => 'Office Mart Ltd', 'account_number' => '0123456789']);
    expect(DB::table('suppliers')->where('id', $this->supplier->id)->value('bank_details'))->not->toContain('0123456789');
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('supplier.bank', 'Co-op Bank')->where('supplier.accountNumber', '••••••6789'));

    // Saving the rest with the number blank keeps it.
    $save(['bank' => 'Equity Bank', 'account_number' => '']);
    expect($this->asTenant('acme', fn () => Supplier::query()->sole()->bank_details))->toBe(['bank' => 'Equity Bank', 'account_name' => 'Office Mart Ltd', 'account_number' => '0123456789']);

    // Nothing changed: no audit entry.
    $save(['bank' => 'Equity Bank']);
    $events = AuditEvent::query()->where('action', 'supplier.bank_details_changed')->get();
    expect($events)->toHaveCount(2)->and(json_encode($events->map->getAttributes()))->not->toContain('0123456789');
});

it('refuses a second payment to a supplier with the same reference', function () {
    $first = saBill($this->supplier, '2026-10-01', '100');
    $second = saBill($this->supplier, '2026-10-02', '100');
    $pay = fn (Bill $bill) => $this->payThroughRequest([
        'kind' => 'supplier', 'supplier_id' => $this->supplier->id, 'account_id' => saAccount('1010'), 'amount' => '100', 'pay_on' => '2026-10-10',
        'allocations' => [$bill->id => '100'], 'reference' => 'TXN-77',
    ]);

    $pay($first)->assertSessionHasNoErrors();
    $pay($second)->assertSessionHasErrors('reference');
    expect($this->asTenant('acme', fn () => SupplierPayment::query()->count()))->toBe(1);
});
