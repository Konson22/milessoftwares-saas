<?php

use App\Models\Attendant;
use App\Models\CashTransfer;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftException;
use App\Petrol\Cashbook;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The attendant's day: sell and keep the cash, hand it in to the cashier on
| duty when the bag is full, go back to the pump, hand in the rest at the
| end. The cashier counts every hand-in at the cash desk.
*/

beforeEach(fn () => petrolWorkspace());

it('tells the attendant their bag is full and takes the cash to the cashier on duty', function () {
    [$yard, $manager, $amina] = cashDay();
    $this->actingAsMember('acme', petrolPermissions(), owner: true);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('settings/tolerances'), [
        'fuel_litres' => '2', 'fuel_percent' => '0.5', 'meter_gap_litres' => '0', 'dip_litres' => '20', 'dip_percent' => '0.5',
        'delivery_litres' => '20', 'delivery_percent' => '0.5', 'reversals_per_shift' => '3', 'bag' => ['SSP' => '300.00'],
    ])->assertSessionHasNoErrors();

    asAttendant($amina);
    attendantSale($yard, '20');
    attendantSale($yard, '15');

    $this->get(at('sales/create'))->assertInertia(fn (Assert $page) => $page
        ->where('bag.0.currency', 'SSP')
        ->where('bag.0.heldMinor', 35000)
        ->where('bag.0.overLimit', true));

    // No cashier picked: it goes to whoever is on duty (the opener).
    $this->post(at('cash/remittances'), ['amount' => '350.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();
    $handIn = $this->asTenant('acme', fn () => CashTransfer::query()->sole());
    expect($handIn->destination_id)->toBe($manager->id);

    $this->get(at('cash/mine'))->assertInertia(fn (Assert $page) => $page
        ->component('cash/mine')
        ->where('me.currencies.0.pendingMinor', 35000)
        ->where('me.currencies.0.toHandInMinor', 0)
        ->where('cashier.name', $manager->name));

    // The cashier counts it: the drawer gets what was counted, the bag is empty.
    manager($manager);
    $this->get(at('cash/desk'))->assertInertia(fn (Assert $page) => $page
        ->component('cash/desk')
        ->where('isCashier', true)
        ->where('waiting.0.declaredMinor', 35000)
        ->where('attendants.0.currencies.0.pendingMinor', 35000)
        // Already on its way to the cashier: the bag is no longer full.
        ->where('attendants.0.currencies.0.overLimit', false));
    $before = $this->asTenant('acme', fn () => app(Cashbook::class)->drawer($yard['shift']));
    $this->post(at("cash/transfers/{$handIn->id}/confirm"), ['counted' => '350.00'])->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => app(Cashbook::class)->drawer($yard['shift'])))->toBe($before + 35000);
    asAttendant($amina);
    $this->get(at('sales/create'))->assertInertia(fn (Assert $page) => $page
        ->where('bag.0.heldMinor', 0)
        ->where('bag.0.handedInMinor', 35000)
        ->where('bag.0.overLimit', false));
});

it('sends hand-ins to the cashier who took the desk, and only they count them', function () {
    [$yard, $manager, $amina] = cashDay();
    $cashier = $this->platformUser(['name' => 'Deng Cashier']);
    $this->actingAsMember('acme', ['petrol.cash.view', 'petrol.cash.confirm', 'petrol.cash.reject', 'petrol.sales.view'], user: $cashier, branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('cash/desk/take'), deskCount($yard))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift'])->cashier_user_id))->toBe($cashier->id);

    asAttendant($amina);
    attendantSale($yard, '10');
    $this->post(at('cash/remittances'), ['amount' => '100.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();
    $handIn = $this->asTenant('acme', fn () => CashTransfer::query()->sole());
    expect($handIn->destination_id)->toBe($cashier->id);

    manager($manager);
    $this->post(at("cash/transfers/{$handIn->id}/confirm"), ['counted' => '100.00'])->assertSessionHasErrors('transfer');

    $this->actingAsMember('acme', ['petrol.cash.view', 'petrol.cash.confirm'], user: $cashier, branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at("cash/transfers/{$handIn->id}/confirm"), ['counted' => '90.00'])->assertSessionHasNoErrors();

    // Counted short: the difference stays with the attendant and is a difference to explain.
    asAttendant($amina);
    $this->get(at('cash/mine'))->assertInertia(fn (Assert $page) => $page
        ->where('me.currencies.0.heldMinor', 1000)
        ->where('me.currencies.0.shortMinor', 1000));
    expect($this->asTenant('acme', fn () => ShiftException::query()->where('type', 'cash_dispute')->count()))->toBe(1);
});

it('sends a hand-in made on the cash page to the cashier on duty, not to the manager who opened the shift', function () {
    [$yard, $manager, $amina] = cashDay();
    $cashier = $this->platformUser(['name' => 'Deng Cashier']);
    $this->actingAsMember('acme', ['petrol.cash.view', 'petrol.cash.submit', 'petrol.cash.confirm'], user: $cashier, branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('cash/desk/take'), deskCount($yard))->assertSessionHasNoErrors();

    $this->get(at('cash'))->assertInertia(fn (Assert $page) => $page->where('shift.cashierId', $cashier->id));

    // Amina hands in from the cash page's form (it names her, and no cashier).
    asAttendant($amina);
    attendantSale($yard, '10');
    $this->post(at('cash/remittances'), ['attendant_id' => $yard['attendant'], 'amount' => '100.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();

    $handIn = $this->asTenant('acme', fn () => CashTransfer::query()->sole());
    expect($handIn->destination_id)->toBe($cashier->id)->and($handIn->destination_id)->not->toBe($manager->id);
    $this->actingAsMember('acme', ['petrol.cash.view', 'petrol.cash.confirm'], user: $cashier, branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at("cash/transfers/{$handIn->id}/confirm"), ['counted' => '100.00'])->assertSessionHasNoErrors();
    expect($handIn->refresh()->status)->not->toBe(CashTransfer::PENDING);
});

it('will not close while a hand-in waits, and flags cash neither handed in nor counted at closing', function () {
    [$yard, $manager, $amina] = cashDay();
    asAttendant($amina);
    attendantSale($yard, '30');
    $assignment = $this->asTenant('acme', fn () => ShiftAssignment::query()->where('attendant_id', $yard['attendant'])->sole());
    $this->post(at('cash/remittances'), ['amount' => '200.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();
    $handIn = $this->asTenant('acme', fn () => CashTransfer::query()->sole());

    manager($manager);
    $close = fn () => $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '300.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1030']],
        // The last 100.00 is the end-of-day hand-in, counted at closing: only 60.00 is there.
        'counts' => [['id' => $assignment->id, 'amount' => '60.00']],
    ]);
    $close()->assertSessionHasErrors('shift');

    $this->post(at("cash/transfers/{$handIn->id}/confirm"), ['counted' => '200.00'])->assertSessionHasNoErrors();
    $close()->assertSessionHasNoErrors();

    $held = $this->asTenant('acme', fn () => ShiftException::query()->where('type', 'attendant_cash_held')->sole());
    expect($held->severity)->toBe(ShiftException::CRITICAL)
        ->and($held->attendant_id)->toBe($yard['attendant'])
        ->and($held->actual_value)->toBe(4000)
        ->and($held->unit)->toBe('SSP');
});

it('offers exactly four roles: admin, branch manager, branch cashier and attendant', function () {
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
    $roles = collect($catalog['roles'])->keyBy('key');

    expect($roles->keys()->all())->toBe(['admin', 'manager', 'cashier', 'attendant'])
        ->and($roles['cashier']['scopes'])->toBe(['branch'])
        ->and($roles['cashier']['permissions'])->toContain('petrol.cash.confirm', 'petrol.staff.attendance', 'petrol.staff.pay')
        ->and($roles['cashier']['permissions'])->not->toContain('petrol.shifts.approve', 'petrol.staff.approve', 'petrol.stock.adjust');
});

it('keeps the cashier\'s day record of each attendant\'s hand-ins after the shift closes', function () {
    [$yard, $manager, $amina] = cashDay();
    asAttendant($amina);
    attendantSale($yard, '30');
    $this->post(at('cash/remittances'), ['amount' => '200.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();
    $handIn = $this->asTenant('acme', fn () => CashTransfer::query()->sole());

    manager($manager);
    $this->post(at("cash/transfers/{$handIn->id}/confirm"), ['counted' => '200.00'])->assertSessionHasNoErrors();
    $assignment = $this->asTenant('acme', fn () => ShiftAssignment::query()->sole());
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '300.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1030']],
        'counts' => [['id' => $assignment->id, 'amount' => '100.00']],
    ])->assertSessionHasNoErrors();

    // A branch cashier (no reports) opens the day's record.
    $cashier = $this->platformUser(['name' => 'Deng Cashier']);
    $this->actingAsMember('acme', ['petrol.cash.view', 'petrol.cash.confirm'], user: $cashier, branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->get(at('cash/records'))->assertInertia(fn (Assert $page) => $page
        ->component('cash/records')
        ->where('shifts.0.id', $yard['shift'])
        ->where('handIns.0.attendant', 'Amina')
        ->where('handIns.0.countedMinor', 20000)
        ->where('attendants.0.name', 'Amina')
        ->where('attendants.0.currencies.0.handedInMinor', 20000)
        ->where('attendants.0.currencies.0.countedAtCloseMinor', 10000)
        ->where('attendants.0.currencies.0.heldMinor', 0));

    // Another day: nothing; a day in the future is refused for today.
    $this->get(at('cash/records?date=2020-01-01'))->assertInertia(fn (Assert $page) => $page->where('handIns', []));
    $this->get(at('cash/records?date=2999-01-01'))->assertInertia(fn (Assert $page) => $page->where('date', $page->toArray()['props']['today']));
});

/** The incoming cashier counts exactly what the drawer holds. */
function deskCount(array $yard): array
{
    return ['counts' => [['currency' => 'SSP', 'amount' => number_format(drawerNow($yard['shift']) / 100, 2, '.', '')]]];
}
