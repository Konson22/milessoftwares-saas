<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\WithholdingRate;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 8b withholding tax (App\Finance\Withholding): rates the organization
| sets with the dates they apply, deducted from supplier payments and owed
| to the tax authority until paid.
*/

const WH_CLERK = [
    'finance.payables.view', 'finance.bills.manage', 'finance.payments.view', 'finance.payments.prepare', 'finance.payments.disburse',
    'finance.reports.view', 'finance.tax.manage', 'finance.journals.view',
];

function whUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function whAccount(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

function whBalance(string $code): int
{
    return test()->asTenant('acme', function () use ($code) {
        $account = Account::query()->where('code', $code)->sole();

        return (int) $account->lines()->sum('debit_minor') - (int) $account->lines()->sum('credit_minor');
    });
}

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    $this->travelTo('2026-10-20 09:00');
    $this->actingAsMember('acme', WH_CLERK, user: $this->platformUser(['name' => 'Clerk', 'email' => 'clerk@acme.test']));
    $this->post(whUrl('withholding'), ['code' => 'wht6', 'name' => 'Contractors', 'rate' => '6', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])->assertSessionHasNoErrors();
    $this->rate = $this->asTenant('acme', fn () => WithholdingRate::query()->sole());
});

it('withholds tax from a supplier payment, reports it, and clears it when the authority is paid', function () {
    expect($this->rate->code)->toBe('WHT6')->and($this->rate->rate_bp)->toBe(600);
    $this->post(whUrl('suppliers'), ['name' => 'Builder', 'withholding_rate_id' => $this->rate->id])->assertSessionHasNoErrors();
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->sole());
    $this->post(whUrl('bills'), ['supplier_id' => $supplier->id, 'bill_date' => '2026-10-01', 'lines' => [
        ['account_id' => whAccount('6900'), 'description' => 'Works', 'amount' => '1000'],
    ]])->assertSessionHasNoErrors();
    $bill = $this->asTenant('acme', fn () => Bill::query()->sole());

    // The supplier's usual rate is offered on the form.
    $this->get(whUrl("payment-requests/create?kind=supplier&supplier={$supplier->id}"))->assertInertia(fn (Assert $page) => $page->where('supplierWithholdingId', $this->rate->id));
    $this->payThroughRequest([
        'kind' => 'supplier', 'supplier_id' => $supplier->id, 'account_id' => whAccount('1010'), 'amount' => '1000', 'pay_on' => '2026-10-10',
        'allocations' => [$bill->id => '1000'], 'withholding_rate_id' => $this->rate->id,
    ])->assertSessionHasNoErrors();

    $payment = $this->asTenant('acme', fn () => SupplierPayment::query()->sole());
    expect($payment->withheld_minor)->toBe(60_00)
        ->and($this->asTenant('acme', fn () => $bill->fresh()->outstanding()))->toBe(0)
        ->and(whBalance('1010'))->toBe(-940_00)
        ->and(whBalance('2220'))->toBe(-60_00)
        ->and(whBalance('2000'))->toBe(0);

    $this->get(whUrl('withholding?from=2026-10-01&to=2026-10-31'))->assertInertia(fn (Assert $page) => $page
        ->component('withholding/index')
        ->where('rows.0.supplier', 'Builder')
        ->where('rows.0.netMinor', 940_00)
        ->where('withheldMinor', 60_00)
        ->where('owedMinor', 60_00));
    $this->get(whUrl('withholding?from=2026-10-01&to=2026-10-31&export=1'))->assertOk()->assertDownload();

    // Paying the authority: an ordinary payment request against 2220.
    $this->payThroughRequest(['kind' => 'expense', 'account_id' => whAccount('1010'), 'other_account_id' => whAccount('2220'), 'amount' => '60', 'pay_on' => '2026-10-15', 'description' => 'WHT October'])->assertSessionHasNoErrors();
    expect(whBalance('2220'))->toBe(0);
    $this->get(whUrl('withholding?from=2026-10-01&to=2026-10-31'))->assertInertia(fn (Assert $page) => $page->where('owedMinor', 0));
});

it('refuses a rate outside its dates, and keeps a used rate unchanged', function () {
    $this->post(whUrl('suppliers'), ['name' => 'Builder'])->assertSessionHasNoErrors();
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->sole());

    $this->post(whUrl('payment-requests'), [
        'kind' => 'supplier', 'supplier_id' => $supplier->id, 'account_id' => whAccount('1010'), 'amount' => '100', 'pay_on' => '2027-01-05',
        'withholding_rate_id' => $this->rate->id,
    ])->assertSessionHasErrors('withholding_rate_id');

    $this->put(whUrl("withholding/{$this->rate->id}"), ['code' => 'WHT6', 'name' => 'Contractors 2026', 'rate' => '10', 'starts_on' => '2026-01-01', 'ends_on' => '2026-06-30'])->assertSessionHasNoErrors();
    $rate = $this->asTenant('acme', fn () => $this->rate->fresh());
    expect($rate->rate_bp)->toBe(600)->and($rate->ends_on->toDateString())->toBe('2026-06-30')
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->whereIn('action', ['withholding_rate.created', 'withholding_rate.updated'])->count()))->toBe(2);
});
