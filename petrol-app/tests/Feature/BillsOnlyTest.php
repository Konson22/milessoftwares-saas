<?php

use App\Models\Attendant;
use App\Models\CashTransfer;
use App\Models\Customer;
use App\Models\FuelSale;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftException;
use App\Models\Station;
use App\Models\User;
use App\Petrol\Reconciliation;
use Inertia\Testing\AssertableInertia;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A bills-only station: attendants enter only fuel billed to a customer. The
| rest of what the meter shows was sold for cash, and that cash is the
| attendant's to hand in.
*/

beforeEach(fn () => petrolWorkspace());

/** @return array{0: array<string, string>, 1: User, 2: User, 3: string} */
function billsOnlyDay(): array
{
    [$yard, $manager, $amina] = cashDay();
    test()->post(at('settings/station'), [
        'code' => 'JUBA', 'collection_mode' => 'both', 'low_stock_percent' => 15, 'active' => 1, 'sales_entry' => 'bills_only',
    ])->assertSessionHasNoErrors();
    test()->post(at('customers'), ['name' => 'Fleet Co', 'kind' => 'fleet', 'credit_limit' => '5000.00'])->assertSessionHasNoErrors();
    $customer = test()->asTenant('acme', fn () => Customer::query()->sole()->id);

    return [$yard, $manager, $amina, $customer];
}

it('counts metered litres beyond the bills as the attendant\'s cash', function () {
    [$yard, $manager, $amina, $customer] = billsOnlyDay();
    expect(test()->asTenant('acme', fn () => Station::query()->sole()->sales_entry))->toBe(Station::BILLS_ONLY);

    asAttendant($amina);
    // The phone knows she is a pump attendant at a bills-only station.
    $this->get(at('sales/create'))->assertInertia(fn (Assert $page) => $page
        ->where('salesEntry', 'bills_only')
        ->where('crew.attendantId', $yard['attendant'])
        ->where('crew.billsOnly', true));

    // One bill of 20 L; cash sales are not entered.
    $this->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'], 'litres' => '20', 'attendant_id' => $yard['attendant'], 'collected_by' => 'attendant',
        'payments' => [['method_id' => $yard['credit'], 'amount' => '200.00', 'customer_id' => $customer]],
    ])->assertSessionHasNoErrors();

    // Mid-shift she hands in cash the station cannot see yet: taken all the same.
    $this->post(at('cash/remittances'), ['amount' => '300.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();
    manager($manager);
    $handIn = $this->asTenant('acme', fn () => CashTransfer::query()->sole());
    $this->post(at("cash/transfers/{$handIn->id}/confirm"), ['counted' => '300.00'])->assertSessionHasNoErrors();

    // The meter moved 100 L: 20 L billed, 80 L (800.00) sold for cash; 300.00 handed in, 500.00 counted at closing.
    $assignment = $this->asTenant('acme', fn () => ShiftAssignment::query()->sole());
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '400.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1100']],
        'counts' => [['id' => $assignment->id, 'amount' => '500.00']],
    ])->assertSessionHasNoErrors();

    $detail = $this->asTenant('acme', fn () => app(Reconciliation::class)->detail(Shift::query()->findOrFail($yard['shift'])));
    expect($detail['billsOnly'])->toBeTrue()
        ->and($detail['assignments'][0]['expected_minor'])->toBe(50000)
        ->and($detail['difference_minor'])->toBe(0);

    // No alarm for the unbilled litres, and nothing held back.
    expect($this->asTenant('acme', fn () => ShiftException::query()->whereIn('type', ['fuel_variance', 'attendant_cash_held'])->count()))->toBe(0);
});

it('expects the unbilled litres\' cash in the cashier\'s drawer where customers pay the cashier', function () {
    [$yard, $manager, $amina, $customer] = billsOnlyDay();
    $this->post(at('settings/station'), [
        'code' => 'JUBA', 'collection_mode' => 'cashier', 'low_stock_percent' => 15, 'active' => 1, 'sales_entry' => 'bills_only',
    ])->assertSessionHasNoErrors();

    // The attendant has no phone: the cashier enters the one bill (20 L) on the web.
    manager($manager);
    $this->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'], 'litres' => '20', 'attendant_id' => $yard['attendant'], 'collected_by' => 'cashier',
        'payments' => [['method_id' => $yard['credit'], 'amount' => '200.00', 'customer_id' => $customer]],
    ])->assertSessionHasNoErrors();

    // The meter moved 100 L: 80 L (800.00) paid to the cashier, all of it in the drawer. Amina hands in nothing.
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '900.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1100']],
    ])->assertSessionHasNoErrors();

    $detail = $this->asTenant('acme', fn () => app(Reconciliation::class)->detail(Shift::query()->findOrFail($yard['shift'])));
    expect($detail['assignments'][0]['expected_minor'])->toBe(0)
        ->and($detail['cashier_metered_minor'])->toBe(80000)
        ->and($detail['difference_minor'])->toBe(0);
    expect($this->asTenant('acme', fn () => ShiftException::query()->whereIn('type', ['fuel_variance', 'attendant_cash_held'])->count()))->toBe(0);

});

it('flags cash short against the meter at a bills-only station', function () {
    [$yard, $manager] = billsOnlyDay();
    manager($manager);
    $assignment = $this->asTenant('acme', fn () => ShiftAssignment::query()->sole());
    // 50 L metered, nothing billed: 500.00 owed, 450.00 counted.
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1050']],
        'counts' => [['id' => $assignment->id, 'amount' => '450.00']],
    ])->assertSessionHasNoErrors();

    $detail = $this->asTenant('acme', fn () => app(Reconciliation::class)->detail(Shift::query()->findOrFail($yard['shift'])));
    expect($detail['assignments'][0]['expected_minor'])->toBe(50000)
        ->and($detail['difference_minor'])->toBe(-5000);
});

it('bills a customer typed in at the pump and flags it until a manager sets a limit', function () {
    [$yard, $manager, $amina, $fleet] = billsOnlyDay();
    asAttendant($amina);
    $bill = fn (string $name, string $litres) => $this->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'], 'litres' => $litres, 'attendant_id' => $yard['attendant'], 'collected_by' => 'attendant',
        'payments' => [['method_id' => $yard['credit'], 'amount' => number_format((float) $litres * 10, 2, '.', ''), 'customer_name' => $name]],
    ]);

    // A name already on the list bills that customer, under their limit.
    $bill('  fleet   co ', '10')->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => Customer::query()->count()))->toBe(1);

    // A new name: a customer is added, the bill goes through and is flagged.
    $bill('Deng Garang', '15')->assertSessionHasNoErrors();
    $bill('deng garang', '5')->assertSessionHasNoErrors();
    $deng = $this->asTenant('acme', fn () => Customer::query()->where('name', 'Deng Garang')->sole());
    expect($deng->needs_review)->toBeTrue()
        ->and($deng->credit_limit_minor)->toBe(0)
        ->and($this->asTenant('acme', fn () => ShiftException::query()->where('type', 'unreviewed_credit')->count()))->toBe(2);

    // The manager sets a limit: reviewed, and the limit now applies.
    manager($manager);
    $this->put(at("customers/{$deng->id}/limit"), ['credit_limit' => '250.00'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $deng->refresh()->needs_review))->toBeFalse();
    asAttendant($amina);
    $bill('Deng Garang', '10')->assertSessionHasErrors('payments');
    $bill('Deng Garang', '5')->assertSessionHasNoErrors();
});

it('takes meter readings and handovers away from attendants (catalog 1.8.0, still so in 1.10.0)', function () {
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
    $attendant = collect($catalog['roles'])->firstWhere('key', 'attendant');

    expect($catalog['version'])->toBe('1.10.0')
        ->and($attendant['permissions'])->not->toContain('petrol.meters.record', 'petrol.measurements.record', 'petrol.handovers.initiate');
});

it('shows a bills-only attendant what they handed in while the meter is open, never a negative bag', function () {
    [$yard, $manager, $amina] = cashDay();
    $this->asTenant('acme', fn () => Station::query()->update(['sales_entry' => 'bills_only']));
    asAttendant($amina);
    $this->post(at('cash/remittances'), ['amount' => '150.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();

    $this->get(at('cash/mine'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('me.meterOpen', true)
        ->where('me.currencies.0.heldMinor', 0)
        ->where('me.currencies.0.pendingMinor', 15000));
});

it('keeps a pump attendant to their own sales', function () {
    [$yard, $manager, $amina] = cashDay();
    $other = attendantSale($yard, '10');
    asAttendant($amina);
    $this->get(at('sales?attendant=00000000-0000-0000-0000-000000000000'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('filters.attendant', $this->asTenant('acme', fn () => Attendant::query()->where('name', 'Amina')->value('id'))));
});

it('keeps the vehicle plate on a bill and prints it on the receipt', function () {
    [$yard, $manager, $amina, $customer] = billsOnlyDay();
    asAttendant($amina);

    $this->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'], 'litres' => '20', 'attendant_id' => $yard['attendant'], 'collected_by' => 'attendant',
        'vehicle_plate' => '  ssd   123a ',
        'driver_name' => ' Lado  Wani ',
        'payments' => [['method_id' => $yard['credit'], 'amount' => '200.00', 'customer_name' => 'Kator Builders']],
    ])->assertSessionHasNoErrors();
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());
    expect($sale->vehicle_plate)->toBe('SSD 123A')->and($sale->driver_name)->toBe('Lado Wani');

    $this->get(at("sales/{$sale->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('sale.vehiclePlate', 'SSD 123A')
        ->where('sale.driverName', 'Lado Wani')
        ->where('sale.payments.0.customer', 'Kator Builders'));

    manager($manager);
    $this->get(at("sales/{$sale->id}/receipt"))->assertOk()->assertSee('SSD 123A')->assertSee('Kator Builders')->assertSee('Lado Wani');

    // Without a plate, nothing extra.
    asAttendant($amina);
    $this->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'], 'litres' => '5', 'attendant_id' => $yard['attendant'], 'collected_by' => 'attendant',
        'payments' => [['method_id' => $yard['credit'], 'amount' => '50.00', 'customer_id' => $customer]],
    ])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => FuelSale::query()->whereNull('vehicle_plate')->count()))->toBe(1);
});
