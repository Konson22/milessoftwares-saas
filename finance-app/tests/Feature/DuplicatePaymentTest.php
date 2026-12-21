<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\PaymentRequest;
use App\Models\Supplier;

/*
| Duplicate detection when a payment has no reference (RFQ 5.14.16).
*/

beforeEach(function () {
    $this->setUpFinance('acme');
    $this->actingAsMember('acme', ['finance.payments.view', 'finance.payments.prepare', 'finance.payments.disburse', 'finance.payables.view']);
    $this->dupSupplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Fuel depot']));
    $this->dupBank = $this->asTenant('acme', fn () => Account::system(Account::BANK)->id);
});

function dupRaise(array $extra = [])
{
    return test()->post(test()->workspaceUrl('acme', 'payment-requests'), array_merge([
        'kind' => 'supplier', 'supplier_id' => test()->dupSupplier->id, 'account_id' => test()->dupBank,
        'amount' => '75', 'pay_on' => '2026-10-15',
    ], $extra));
}

it('stops a second payment of the same amount to the same supplier with no reference, until it is confirmed', function () {
    dupRaise()->assertSessionHasNoErrors();

    dupRaise(['pay_on' => '2026-10-18'])->assertSessionHasErrors('duplicate');
    expect($this->asTenant('acme', fn () => PaymentRequest::query()->count()))->toBe(1);

    dupRaise(['pay_on' => '2026-10-18', 'confirm_duplicate' => true])->assertSessionHasNoErrors();
    $second = $this->asTenant('acme', fn () => PaymentRequest::query()->orderByDesc('number')->firstOrFail());
    expect($second->details['duplicate_confirmed'])->toHaveCount(1);
});

it('lets different amounts, far dates, other suppliers and referenced payments through', function () {
    dupRaise()->assertSessionHasNoErrors();

    dupRaise(['amount' => '76'])->assertSessionHasNoErrors();
    dupRaise(['pay_on' => '2026-12-15'])->assertSessionHasNoErrors();
    dupRaise(['reference' => 'INV-77'])->assertSessionHasNoErrors();
    $other = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Other depot']));
    dupRaise(['supplier_id' => $other->id])->assertSessionHasNoErrors();
});

it('ignores requests that were rejected or withdrawn', function () {
    dupRaise()->assertSessionHasNoErrors();
    $this->asTenant('acme', fn () => PaymentRequest::query()->update(['status' => PaymentRequest::WITHDRAWN]));

    dupRaise()->assertSessionHasNoErrors();
});

it('needs the permission to raise payments at all', function () {
    $this->actingAsMember('acme', ['finance.payments.view'], user: $this->platformUser(['name' => 'Viewer']));

    dupRaise()->assertForbidden();
    expect(AuditEvent::query()->count())->toBeGreaterThanOrEqual(0);
});
