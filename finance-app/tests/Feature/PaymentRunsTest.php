<?php

use App\Finance\PaymentRuns;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\PaymentRequest;
use App\Models\PaymentRun;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Scheduled payment runs (App\Finance\PaymentRuns, RFQ 5.5.10).
*/

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme', 100_00);
    $this->travelTo('2026-10-25 09:00');
    $this->actingAsMember('acme', ['finance.payments.view', 'finance.payments.prepare', 'finance.bills.manage', 'finance.payables.view'], user: $this->platformUser(['name' => 'Clerk']));
    $this->prRent = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Landlord']));
    $this->prFuel = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Fuel depot']));
});

function prBill(Supplier $supplier, string $date, ?string $due, string $amount): void
{
    test()->post(test()->workspaceUrl('acme', 'bills'), ['supplier_id' => $supplier->id, 'bill_date' => $date, 'due_on' => $due, 'lines' => [
        ['account_id' => test()->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id), 'description' => 'Goods', 'amount' => $amount],
    ]])->assertSessionHasNoErrors();
}

function prSchedule(string $runOn = '2026-10-25', string $dueBy = '2026-10-31')
{
    return test()->post(test()->workspaceUrl('acme', 'payment-runs'), [
        'name' => 'End of month', 'run_on' => $runOn, 'due_by' => $dueBy,
        'account_id' => test()->asTenant('acme', fn () => Account::system(Account::BANK)->id),
    ]);
}

it('raises one payment request per supplier for the bills due, and only those', function () {
    prBill($this->prRent, '2026-10-01', '2026-10-20', '300');
    prBill($this->prRent, '2026-10-02', '2026-10-30', '200');
    prBill($this->prRent, '2026-10-03', '2026-12-30', '999'); // not due by the end of October
    prBill($this->prFuel, '2026-10-04', '2026-10-28', '80');

    prSchedule()->assertSessionHasNoErrors();
    $run = $this->asTenant('acme', fn () => PaymentRun::query()->sole());
    $this->post($this->workspaceUrl('acme', "payment-runs/{$run->id}/raise"))->assertSessionHasNoErrors();

    $requests = $this->asTenant('acme', fn () => PaymentRequest::query()->orderBy('number')->get());
    expect($requests)->toHaveCount(2)
        ->and($requests->pluck('amount_minor')->sort()->values()->all())->toBe([80_00, 500_00])
        ->and($requests->every(fn ($request) => $request->kind === PaymentRequest::SUPPLIER && $request->pay_on->toDateString() === '2026-10-25'))->toBeTrue()
        ->and($this->asTenant('acme', fn () => $run->refresh()->status))->toBe(PaymentRun::RAISED)
        ->and(AuditEvent::query()->whereIn('action', ['payment_run.scheduled', 'payment_run.raised'])->count())->toBe(2);
    // Nothing is paid yet.
    expect($this->asTenant('acme', fn () => Bill::query()->sum('paid_minor')))->toBe(0);
    // Raised once only.
    $this->post($this->workspaceUrl('acme', "payment-runs/{$run->id}/raise"))->assertSessionHasErrors('run');
    expect($this->asTenant('acme', fn () => PaymentRequest::query()->count()))->toBe(2);
});

it('leaves out bills that are already on an open request, and raises them on the day only', function () {
    prBill($this->prFuel, '2026-10-04', '2026-10-28', '80');
    prSchedule('2026-10-25')->assertSessionHasNoErrors();
    prSchedule('2026-11-10')->assertSessionHasNoErrors();
    $runs = $this->asTenant('acme', fn () => PaymentRun::query()->orderBy('number')->get());

    // The daily job raises what is due today, not the later run.
    $raised = $this->asTenant('acme', fn () => app(PaymentRuns::class)->raiseDue(CarbonImmutable::today()));
    expect($raised)->toBe(1)
        ->and($this->asTenant('acme', fn () => $runs[1]->refresh()->status))->toBe(PaymentRun::SCHEDULED);

    // The later run finds the bill already requested.
    $this->post($this->workspaceUrl('acme', "payment-runs/{$runs[1]->id}/raise"))->assertSessionHasNoErrors();
    $second = $this->asTenant('acme', fn () => $runs[1]->refresh());
    expect($second->result['requests'])->toBe([])
        ->and($second->result['skipped'][0]['supplier'])->toBe('Fuel depot')
        ->and($this->asTenant('acme', fn () => PaymentRequest::query()->count()))->toBe(1);
});

it('cancels a scheduled run, only by its owner, and lists runs', function () {
    prSchedule()->assertSessionHasNoErrors();
    $run = $this->asTenant('acme', fn () => PaymentRun::query()->sole());

    $this->actingAsMember('acme', ['finance.payments.view', 'finance.payments.prepare'], user: $this->platformUser(['name' => 'Other clerk']));
    $this->post($this->workspaceUrl('acme', "payment-runs/{$run->id}/cancel"))->assertSessionHasErrors('run');
    $this->post($this->workspaceUrl('acme', "payment-runs/{$run->id}/raise"))->assertForbidden();

    $this->actingAsMember('acme', ['finance.payments.view', 'finance.payments.prepare'], user: $this->asTenant('acme', fn () => $run->creator));
    $this->post($this->workspaceUrl('acme', "payment-runs/{$run->id}/cancel"))->assertSessionHasNoErrors();
    $this->get($this->workspaceUrl('acme', 'payment-runs'))->assertInertia(fn (Assert $page) => $page
        ->component('payment-runs/index')->where('runs.0.status', 'cancelled'));
    $this->post($this->workspaceUrl('acme', "payment-runs/{$run->id}/raise"))->assertSessionHasErrors('run');
});

it('refuses past dates and members who may not prepare payments', function () {
    prSchedule('2026-10-01')->assertSessionHasErrors('run_on');

    $this->actingAsMember('acme', ['finance.payments.view'], user: $this->platformUser(['name' => 'Viewer']));
    prSchedule()->assertForbidden();
    $this->get($this->workspaceUrl('acme', 'payment-runs'))->assertOk();
});
