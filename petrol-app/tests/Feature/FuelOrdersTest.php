<?php

use App\Models\Attendant;
use App\Models\CashMovement;
use App\Models\Customer;
use App\Models\DeliveryVehicle;
use App\Models\FuelOrder;
use App\Models\FuelProduct;
use App\Models\FuelSale;
use App\Models\ShiftAssignment;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Fuel the station delivers: vehicles, customers' orders, loading at a pump
| (the sale, billed to the customer), delivery, and cash on delivery.
*/

beforeEach(fn () => petrolWorkspace());

/** @return array{0: array<string, string>, 1: string, 2: string, 3: string} yard, customer, vehicle, driver */
function deliveryYard(string $limit = '5000.00'): array
{
    $yard = forecourt();
    test()->post(at('customers'), ['name' => 'Kator Builders', 'kind' => 'fleet', 'credit_limit' => $limit])->assertSessionHasNoErrors();
    test()->post(at('attendants'), ['name' => 'Lado', 'employee_code' => 'D1', 'active' => 1, 'at_station' => 1])->assertSessionHasNoErrors();
    $driver = test()->asTenant('acme', fn () => Attendant::query()->where('employee_code', 'D1')->sole()->id);
    test()->post(at('fleet'), ['name' => 'Tanker 1', 'plate' => 'ssd 123a', 'capacity' => '2000', 'driver_id' => $driver, 'active' => 1])->assertSessionHasNoErrors();
    $customer = test()->asTenant('acme', fn () => Customer::query()->where('name', 'Kator Builders')->sole()->id);
    $vehicle = test()->asTenant('acme', fn () => DeliveryVehicle::query()->sole()->id);

    return [$yard, $customer, $vehicle, $driver];
}

function takeOrder(string $customer, string $product, string $litres, string $payment = 'account'): FuelOrder
{
    test()->post(at('orders'), [
        'customer_id' => $customer, 'fuel_product_id' => $product, 'litres' => $litres,
        'address' => 'Gudele block 4', 'payment' => $payment,
    ])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => FuelOrder::query()->orderByDesc('number')->first());
}

function pmsId(): string
{
    return test()->asTenant('acme', fn () => FuelProduct::query()->where('code', 'PMS')->sole()->id);
}

it('takes an order, sends the tanker, bills the loading to the customer and delivers', function () {
    [$yard, $customer, $vehicle, $driver] = deliveryYard();
    expect(test()->asTenant('acme', fn () => DeliveryVehicle::query()->sole()->plate))->toBe('SSD 123A');

    $order = takeOrder($customer, pmsId(), '500');
    expect($order->status)->toBe(FuelOrder::REQUESTED)->and($order->number)->toStartWith('ORD');

    // Loading before scheduling is refused.
    $this->post(at("orders/{$order->id}/load"), ['nozzle_id' => $yard['nozzle'], 'litres' => '500'])->assertSessionHasErrors('order');

    // The order is bigger than nothing the tanker carries: fine at 500 L.
    $this->post(at("orders/{$order->id}/schedule"), ['vehicle_id' => $vehicle, 'driver_id' => $driver])->assertSessionHasNoErrors();
    $tank = bookLitres($yard['tank']);
    $this->post(at("orders/{$order->id}/load"), ['nozzle_id' => $yard['nozzle'], 'litres' => '480'])->assertSessionHasNoErrors();

    $order = test()->asTenant('acme', fn () => FuelOrder::query()->with('sale.payments')->findOrFail($order->id));
    expect($order->status)->toBe(FuelOrder::LOADED)
        ->and($order->loaded_milli)->toBe(480000)
        ->and($order->total_minor)->toBe(480000)
        ->and($order->sale->attendant_id)->toBe($yard['attendant'])
        ->and($order->sale->customer_id)->toBe($customer)
        ->and(bookLitres($yard['tank']))->toBe($tank - 480000);

    $this->post(at("orders/{$order->id}/deliver"), ['received_by' => 'Site foreman'])->assertSessionHasNoErrors();
    expect(test()->asTenant('acme', fn () => FuelOrder::query()->findOrFail($order->id)->status))->toBe(FuelOrder::DELIVERED);

    $this->get(at('orders?status=all'))->assertInertia(fn (Assert $page) => $page
        ->component('orders/index')
        ->where('counts.delivered', 1)
        ->where('orders.0.receivedBy', 'Site foreman')
        ->where('orders.0.vehicle.plate', 'SSD 123A'));
});

it('refuses an order larger than the vehicle and loading over its capacity', function () {
    [$yard, $customer, $vehicle, $driver] = deliveryYard();
    $order = takeOrder($customer, pmsId(), '2500');
    $this->post(at("orders/{$order->id}/schedule"), ['vehicle_id' => $vehicle, 'driver_id' => $driver])->assertSessionHasErrors('vehicle_id');

    $small = takeOrder($customer, pmsId(), '1000');
    $this->post(at("orders/{$small->id}/schedule"), ['vehicle_id' => $vehicle, 'driver_id' => $driver])->assertSessionHasNoErrors();
    $this->post(at("orders/{$small->id}/load"), ['nozzle_id' => $yard['nozzle'], 'litres' => '2100'])->assertSessionHasErrors('litres');
});

it('keeps the credit limit for account orders but lets cash on delivery past it, the cash going into the drawer', function () {
    [$yard, $customer, $vehicle, $driver] = deliveryYard('1000.00');

    $account = takeOrder($customer, pmsId(), '200');
    $this->post(at("orders/{$account->id}/schedule"), ['vehicle_id' => $vehicle, 'driver_id' => $driver])->assertSessionHasNoErrors();
    // 2,000.00 on account is past the 1,000.00 limit.
    $this->post(at("orders/{$account->id}/load"), ['nozzle_id' => $yard['nozzle'], 'litres' => '200'])->assertSessionHasErrors('payments');

    $cod = takeOrder($customer, pmsId(), '200', 'on_delivery');
    $this->post(at("orders/{$cod->id}/schedule"), ['vehicle_id' => $vehicle, 'driver_id' => $driver])->assertSessionHasNoErrors();
    $this->post(at("orders/{$cod->id}/load"), ['nozzle_id' => $yard['nozzle'], 'litres' => '200'])->assertSessionHasNoErrors();

    $drawer = drawerNow($yard['shift']);
    asCashier();
    // Not more than is due.
    $this->post(at("orders/{$cod->id}/collect"), ['amount' => '2500.00'])->assertSessionHasErrors('amount');
    $this->post(at("orders/{$cod->id}/collect"), ['amount' => '1500.00'])->assertSessionHasNoErrors();
    $this->post(at("orders/{$cod->id}/collect"), ['amount' => '500.00'])->assertSessionHasNoErrors();

    $cod = test()->asTenant('acme', fn () => FuelOrder::query()->findOrFail($cod->id));
    expect($cod->paid_minor)->toBe(200000)
        ->and($cod->dueMinor())->toBe(0)
        ->and(drawerNow($yard['shift']))->toBe($drawer + 200000)
        ->and(test()->asTenant('acme', fn () => CashMovement::query()->where('kind', CashMovement::CUSTOMER_PAYMENT)->count()))->toBe(2);
});

it('cancels an order before loading only', function () {
    [$yard, $customer, $vehicle, $driver] = deliveryYard();
    $order = takeOrder($customer, pmsId(), '100');
    $this->post(at("orders/{$order->id}/cancel"), ['reason' => 'Customer changed mind'])->assertSessionHasNoErrors();
    expect(test()->asTenant('acme', fn () => FuelOrder::query()->findOrFail($order->id)->status))->toBe(FuelOrder::CANCELLED);

    $loaded = takeOrder($customer, pmsId(), '100');
    $this->post(at("orders/{$loaded->id}/schedule"), ['vehicle_id' => $vehicle, 'driver_id' => $driver])->assertSessionHasNoErrors();
    $this->post(at("orders/{$loaded->id}/load"), ['nozzle_id' => $yard['nozzle'], 'litres' => '100'])->assertSessionHasNoErrors();
    $this->post(at("orders/{$loaded->id}/cancel"), ['reason' => 'Too late'])->assertSessionHasErrors('order');
    expect(test()->asTenant('acme', fn () => FuelSale::query()->where('status', FuelSale::POSTED)->count()))->toBe(1);
});

it('lets the cashier take orders and collect cash, but not dispatch, load or manage vehicles', function () {
    [$yard, $customer, $vehicle, $driver] = deliveryYard();
    asCashier();

    $order = takeOrder($customer, pmsId(), '100');
    $this->get(at('orders'))->assertInertia(fn (Assert $page) => $page
        ->where('canCreate', true)->where('canDispatch', false)->where('canCollect', true)->where('canFleet', false)
        ->where('vehicles', [])->where('nozzles', []));
    $this->post(at("orders/{$order->id}/schedule"), ['vehicle_id' => $vehicle, 'driver_id' => $driver])->assertForbidden();
    $this->post(at("orders/{$order->id}/load"), ['nozzle_id' => $yard['nozzle'], 'litres' => '100'])->assertForbidden();
    $this->get(at('fleet'))->assertForbidden();
    $this->post(at('fleet'), ['name' => 'Truck', 'plate' => 'X1'])->assertForbidden();

    $roles = collect(json_decode((string) file_get_contents(base_path('platform/catalog.json')), true)['roles'])->keyBy('key');
    expect($roles['attendant']['permissions'])->not->toContain('petrol.orders.view', 'petrol.orders.create', 'petrol.fleet.manage')
        ->and($roles['cashier']['permissions'])->not->toContain('petrol.orders.dispatch', 'petrol.fleet.manage')
        ->and($roles['manager']['permissions'])->toContain('petrol.orders.dispatch', 'petrol.fleet.manage');
});

it('does not let the cashier put attendants on pumps', function () {
    $yard = forecourt();
    $assignment = test()->asTenant('acme', fn () => ShiftAssignment::query()->sole());
    asCashier();

    expect(rolePermissions('cashier'))->not->toContain('petrol.assignments.create');
    $this->post(at("shifts/{$yard['shift']}/assignments"), ['attendant_id' => $yard['attendant'], 'nozzle_id' => $yard['nozzle']])->assertForbidden();
    $this->delete(at("shifts/{$yard['shift']}/assignments/{$assignment->id}"))->assertForbidden();
    $this->get(at("shifts/{$yard['shift']}"))->assertInertia(fn (Assert $page) => $page->where('canAssign', false)->where('canOpen', true));
});

it('shows the cashier the hand-ins waiting at the cash desk on the home page', function () {
    [$yard, $manager, $amina] = cashDay();
    asAttendant($amina);
    $this->post(at('cash/remittances'), ['amount' => '120.00', 'currency' => 'SSP'])->assertSessionHasNoErrors();

    asCashier();
    $this->get(at())->assertInertia(fn (Assert $page) => $page
        ->component('home')
        ->where('cashDesk.waiting', 1)
        ->where('cashDesk.waitingByCurrency.SSP', 12000));
});
