<?php

use App\Models\BankDeposit;
use App\Models\CashCarry;
use App\Models\CashierSession;
use App\Models\CashMovement;
use App\Models\CashTransfer;
use App\Models\ExpensePolicy;
use App\Models\Safe;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\User;
use App\Petrol\Cashbook;
use App\Petrol\CashCarries;
use App\Petrol\Custody;
use Inertia\Testing\AssertableInertia;

/*
| Cash custody fixes (audit 2026-12-07, G7 and G8).
*/

beforeEach(fn () => petrolWorkspace());

function actAs(User $user): void
{
    manager($user);
    test()->put(at('branch'), ['branch_id' => test()->juba]);
}

/** @return array{0: array<string, string>, 1: User, 2: User, 3: Safe} */
function safeDay(): array
{
    $yard = forecourt();
    $custodian = manager();
    $cashier = manager();
    actAs($cashier);
    test()->post(at('cash/safes'), ['name' => 'Front safe', 'code' => 'SF1', 'custodian_user_id' => $custodian->id])->assertSessionHasNoErrors();
    $safe = test()->asTenant('acme', fn () => Safe::query()->where('code', 'SF1')->sole());

    return [$yard, $custodian, $cashier, $safe];
}

it('will not close a shift while cash sent from the drawer waits for the custodian', function () {
    [$yard, $custodian, $cashier, $safe] = safeDay();
    $this->post(at('cash/safes/transfer'), ['safe_id' => $safe->id, 'amount' => '20.00'])->assertSessionHasNoErrors();
    $close = fn () => $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '80.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1000']],
    ]);
    $close()->assertSessionHasErrors('shift');

    actAs($custodian);
    $transfer = $this->asTenant('acme', fn () => CashTransfer::query()->where('kind', CashTransfer::TO_SAFE)->sole());
    $this->post(at("cash/transfers/{$transfer->id}/confirm"), ['counted' => '20.00'])->assertSessionHasNoErrors();
    actAs($cashier);
    $close()->assertSessionHasNoErrors();
});

it('keeps a refused deposit in transit until the custodian counts it back, and flags what is missing', function () {
    [$yard, $custodian, $cashier, $safe] = safeDay();
    $this->post(at('cash/safes/transfer'), ['safe_id' => $safe->id, 'amount' => '50.00'])->assertSessionHasNoErrors();
    actAs($custodian);
    $transfer = $this->asTenant('acme', fn () => CashTransfer::query()->where('kind', CashTransfer::TO_SAFE)->sole());
    $this->post(at("cash/transfers/{$transfer->id}/confirm"), ['counted' => '50.00'])->assertSessionHasNoErrors();
    $balance = fn () => $this->asTenant('acme', fn () => app(Custody::class)->safeBalance($safe->fresh(), 'SSP'));

    actAs($cashier);
    $this->post(at('cash/deposits'), ['safe_id' => $safe->id, 'bank_reference' => 'KCB-7', 'amount' => '20.00', 'deposit_on' => '2026-11-08'])->assertSessionHasNoErrors();
    $deposit = $this->asTenant('acme', fn () => BankDeposit::query()->sole());
    $this->post(at("cash/deposits/{$deposit->id}/submit"))->assertSessionHasNoErrors();
    actAs(manager());
    $this->post(at("cash/deposits/{$deposit->id}/reject"), ['notes' => 'Bank closed'])->assertSessionHasNoErrors();
    expect($balance())->toBe(3000);

    actAs($custodian);
    $this->post(at("cash/deposits/{$deposit->id}/returned"), ['counted' => '15.00'])->assertSessionHasNoErrors();
    $this->post(at("cash/deposits/{$deposit->id}/returned"), ['counted' => '15.00'])->assertSessionHasNoErrors();

    expect($balance())->toBe(4500)
        ->and(exceptionsOf('deposit_not_returned'))->toHaveCount(1)
        ->and($this->asTenant('acme', fn () => $deposit->fresh()->return_pending))->toBeFalse();
});

it('returns nothing to count for a deposit refused before it left the safe', function () {
    [, , , $safe] = safeDay();
    $this->post(at('cash/deposits'), ['safe_id' => $safe->id, 'bank_reference' => 'KCB-8', 'amount' => '5.00', 'deposit_on' => '2026-11-08'])->assertSessionHasNoErrors();
    $deposit = $this->asTenant('acme', fn () => BankDeposit::query()->sole());
    $this->post(at("cash/deposits/{$deposit->id}/reject"), ['notes' => 'Changed my mind'])->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => $deposit->fresh()->return_pending))->toBeFalse();
    $this->post(at("cash/deposits/{$deposit->id}/returned"), ['counted' => '5.00'])->assertSessionHasErrors('deposit');
});

/*
| G5: drawer cash carried from one shift to the next.
*/

function closeShift(array $yard, string $counted): void
{
    test()->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => $counted,
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1000']],
    ])->assertSessionHasNoErrors();
}

function openNext(array $yard, string $float): Shift
{
    test()->post(at('shifts'), [
        'opening_float' => $float,
        'openings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1000']],
    ])->assertRedirect();

    return test()->asTenant('acme', fn () => Shift::query()->where('status', Shift::OPEN)->sole());
}

it('carries the closing count to the next float, and flags cash missing between shifts', function () {
    $yard = forecourt();
    closeShift($yard, '100.00');
    expect($this->asTenant('acme', fn () => app(CashCarries::class)->waiting($this->juba)))->toBe(['SSP' => 10000]);

    $next = openNext($yard, '90.00');
    $carry = $this->asTenant('acme', fn () => CashCarry::query()->sole());
    expect($carry->status)->toBe(CashCarry::RECEIVED)
        ->and($carry->to_shift_id)->toBe($next->id)
        ->and($carry->received_minor)->toBe(9000)
        ->and(exceptionsOf('carry_difference'))->toHaveCount(1)
        ->and(exceptionsOf('carry_difference')->first()->severity)->toBe(ShiftException::CRITICAL);
});

it('raises nothing when the float matches what was carried', function () {
    $yard = forecourt();
    closeShift($yard, '100.00');
    openNext($yard, '100.00');

    expect(exceptionsOf('carry_difference'))->toHaveCount(0);
});

it('cancels the carry when a refused shift is reopened, and carries the new count', function () {
    $yard = forecourt();
    closeShift($yard, '100.00');
    $reviewer = manager();
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at("shifts/{$yard['shift']}/reject"), ['reason' => 'Recount'])->assertSessionHasNoErrors();
    $this->post(at("shifts/{$yard['shift']}/reopen"))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => app(CashCarries::class)->waiting($this->juba)))->toBe([]);

    closeShift($yard, '95.00');
    expect($this->asTenant('acme', fn () => app(CashCarries::class)->waiting($this->juba)))->toBe(['SSP' => 9500]);
});

/*
| G6, G15: the desk changes hands by a count, per person.
*/

it('charges a desk shortage to the cashier who handed over, not the one taking over', function () {
    $yard = forecourt();
    $opener = auth()->user();
    $incoming = manager();
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('cash/desk/take'), ['counts' => [['currency' => 'SSP', 'amount' => '90.00']]])->assertSessionHasNoErrors();

    $exception = exceptionsOf('cashier_handover_difference')->sole();
    expect($exception->severity)->toBe(ShiftException::CRITICAL)
        ->and(drawerNow($yard['shift']))->toBe(9000);

    $sessions = $this->asTenant('acme', fn () => CashierSession::query()->orderBy('opened_at')->orderBy('created_at')->get());
    expect($sessions)->toHaveCount(2)
        ->and($sessions[0]->cashier_user_id)->toBe($opener->id)
        ->and($sessions[0]->closed_how)->toBe(CashierSession::HANDED_OVER)
        ->and($sessions[0]->expected)->toMatchArray(['SSP' => 10000])
        ->and($sessions[0]->counted)->toMatchArray(['SSP' => 9000])
        ->and($sessions[1]->cashier_user_id)->toBe($incoming->id)
        ->and($sessions[1]->opening)->toMatchArray(['SSP' => 9000]);

    // The shortage was booked in the outgoing session.
    $adjustment = $this->asTenant('acme', fn () => CashMovement::query()->where('kind', CashMovement::ADJUSTMENT)->sole());
    expect($adjustment->cashier_session_id)->toBe($sessions[0]->id);

    // Closing the shift closes the incoming cashier's session with the count.
    closeShift($yard, '90.00');
    expect($this->asTenant('acme', fn () => $sessions[1]->fresh()->closed_how))->toBe(CashierSession::SHIFT_CLOSED);
});

it('refuses a takeover without a count', function () {
    forecourt();
    manager();
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('cash/desk/take'))->assertSessionHasErrors('counts');
});

/*
| G12: the cashier records a hand-in for an attendant without a phone.
*/

it('lets the cashier on duty count in an attendant\'s cash, with a slip and an optional acknowledgement', function () {
    [$yard, $manager, $amina] = cashDay();
    asAttendant($amina);
    attendantSale($yard, '10');
    $before = drawerNow($yard['shift']);

    // Somebody who is not on the desk cannot.
    actAs(manager());
    $this->post(at('cash/remittances'), ['attendant_id' => $yard['attendant'], 'amount' => '50.00', 'currency' => 'SSP'])->assertSessionHasErrors('attendant');

    manager($manager);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('cash/remittances'), ['attendant_id' => $yard['attendant'], 'amount' => '50.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();
    $handIn = $this->asTenant('acme', fn () => CashTransfer::query()->sole());
    expect($handIn->status)->toBe(CashTransfer::CONFIRMED)
        ->and($handIn->recorded_by_cashier)->toBeTrue()
        ->and(drawerNow($yard['shift']))->toBe($before + 5000);
    $this->get(at("cash/transfers/{$handIn->id}/slip"))->assertOk()->assertSee($handIn->number);

    $this->post(at("cash/transfers/{$handIn->id}/acknowledge"))->assertSessionHasErrors('transfer');
    asAttendant($amina);
    $this->post(at("cash/transfers/{$handIn->id}/acknowledge"))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $handIn->fresh()->acknowledged_at))->not->toBeNull();
});

/*
| G13: reversals.
*/

it('reverses a confirmed transfer to the safe once, by a third person, while the shift is open', function () {
    [$yard, $custodian, $cashier, $safe] = safeDay();
    $this->post(at('cash/safes/transfer'), ['safe_id' => $safe->id, 'amount' => '30.00'])->assertSessionHasNoErrors();
    $transfer = $this->asTenant('acme', fn () => CashTransfer::query()->where('kind', CashTransfer::TO_SAFE)->sole());
    actAs($custodian);
    $this->post(at("cash/transfers/{$transfer->id}/confirm"), ['counted' => '30.00'])->assertSessionHasNoErrors();
    expect(drawerNow($yard['shift']))->toBe(7000);

    $this->post(at("cash/transfers/{$transfer->id}/reverse"), ['reason' => 'Wrong safe'])->assertSessionHasErrors('transfer');
    actAs(manager());
    $this->post(at("cash/transfers/{$transfer->id}/reverse"), ['reason' => 'Wrong safe'])->assertSessionHasNoErrors();
    $this->post(at("cash/transfers/{$transfer->id}/reverse"), ['reason' => 'Wrong safe'])->assertSessionHasNoErrors();

    expect(drawerNow($yard['shift']))->toBe(10000)
        ->and($this->asTenant('acme', fn () => app(Custody::class)->safeBalance($safe->fresh(), 'SSP')))->toBe(0)
        ->and($this->asTenant('acme', fn () => $transfer->fresh()->status))->toBe(CashTransfer::REVERSED);
});

it('puts a wrongly confirmed deposit back in transit', function () {
    [$yard, $custodian, $cashier, $safe] = safeDay();
    $this->post(at('cash/safes/transfer'), ['safe_id' => $safe->id, 'amount' => '30.00'])->assertSessionHasNoErrors();
    $transfer = $this->asTenant('acme', fn () => CashTransfer::query()->sole());
    actAs($custodian);
    $this->post(at("cash/transfers/{$transfer->id}/confirm"), ['counted' => '30.00'])->assertSessionHasNoErrors();
    actAs($cashier);
    $this->post(at('cash/deposits'), ['safe_id' => $safe->id, 'bank_reference' => 'KCB-9', 'amount' => '10.00', 'deposit_on' => '2026-11-08'])->assertSessionHasNoErrors();
    $deposit = $this->asTenant('acme', fn () => BankDeposit::query()->sole());
    $this->post(at("cash/deposits/{$deposit->id}/submit"))->assertSessionHasNoErrors();
    $confirmer = manager();
    actAs($confirmer);
    $this->post(at("cash/deposits/{$deposit->id}/confirm"))->assertSessionHasNoErrors();
    $this->post(at("cash/deposits/{$deposit->id}/reopen"), ['reason' => 'Wrong slip'])->assertSessionHasErrors('deposit');

    actAs(manager());
    $this->post(at("cash/deposits/{$deposit->id}/reopen"), ['reason' => 'Wrong slip'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $deposit->fresh()->status))->toBe(BankDeposit::SUBMITTED)
        ->and($this->asTenant('acme', fn () => app(Custody::class)->safeBalance($safe->fresh(), 'SSP')))->toBe(2000);
});

/*
| G14: foreign cash settling what an attendant owes in the books currency.
*/

it('credits dollars handed in for shilling fuel at the station rate, never a typed one', function () {
    [$yard, $manager, $amina] = cashDay();
    $this->actingAsMember('acme', petrolPermissions(), owner: true);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('rates'), ['base_currency' => 'USD', 'quote_currency' => 'SSP', 'rate' => '50'])->assertSessionHasNoErrors();
    asAttendant($amina);
    attendantSale($yard, '10');
    $owed = fn (string $code) => $this->asTenant('acme', fn () => app(Custody::class)->attendantHeld($yard['shift'], $yard['attendant'], $code));
    expect($owed('SSP'))->toBe(10000);

    manager($manager);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('cash/remittances'), ['attendant_id' => $yard['attendant'], 'amount' => '1.00', 'currency' => 'USD', 'settles' => 1, 'rate' => '1'])->assertSessionHasNoErrors();

    $handIn = $this->asTenant('acme', fn () => CashTransfer::query()->sole());
    expect($handIn->settles_currency)->toBe('SSP')
        ->and($handIn->settles_minor)->toBe(5000)
        ->and($owed('SSP'))->toBe(5000)
        ->and($owed('USD'))->toBe(0)
        // The drawer keeps each currency apart: the dollars are dollars.
        ->and($this->asTenant('acme', fn () => app(Cashbook::class)->drawer($yard['shift'], 'USD')))->toBe(100);

    // Shillings cannot "settle" shillings.
    $this->post(at('cash/remittances'), ['attendant_id' => $yard['attendant'], 'amount' => '1.00', 'currency' => 'SSP', 'settles' => 1])->assertSessionHasErrors('settles');

    // The rest in shillings; the shift closes with no attendant cash outstanding and no drawer difference.
    $this->post(at('cash/remittances'), ['attendant_id' => $yard['attendant'], 'amount' => '50.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();
    expect($owed('SSP'))->toBe(0);
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => number_format(drawerNow($yard['shift']) / 100, 2, '.', ''),
        'foreign_counts' => [['currency' => 'USD', 'amount' => '1.00']],
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1010']],
    ])->assertSessionHasNoErrors();
    $shift = $this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift']));
    expect(exceptionsOf('cash_variance'))->toHaveCount(0)
        ->and(exceptionsOf('cash_count'))->toHaveCount(0);
});

/*
| G17: the cashier's daily report.
*/

it('reports each cashier session with expenses, on screen, as PDF and as CSV', function () {
    $yard = forecourt();
    $this->asTenant('acme', fn () => ExpensePolicy::query()->create([
        'branch_id' => null, 'currency' => 'SSP', 'cashier_limit_minor' => 5000, 'cashier_daily_minor' => null,
        'manager_limit_minor' => null, 'receipt_required' => false, 'effective_from' => now(), 'created_by' => $yard['shift'],
    ]));
    $category = expenseCategory();
    $this->post(at('expenses'), ['category_id' => $category, 'description' => 'Bulbs', 'amount' => '20.00', 'paid_from' => 'cash'])->assertSessionHasNoErrors();
    closeShift($yard, '80.00');
    $date = $this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift'])->business_date->toDateString());

    $this->get(at('cash/report?date='.$date))->assertInertia(fn (AssertableInertia $page) => $page
        ->component('cash/report')
        ->where('report.rows.0.opening', 10000)
        ->where('report.rows.0.expenses', -2000)
        ->where('report.rows.0.expected', 8000)
        ->where('report.rows.0.counted', 8000)
        ->where('report.rows.0.difference', 0)
        ->where('report.expenses.0.selfAuthorised', true));
    $this->get(at('cash/report/csv?date='.$date))->assertOk()->assertSee('Bulbs');
    $this->get(at('cash/report/pdf?date='.$date))->assertOk()->assertHeader('content-type', 'application/pdf');
});
