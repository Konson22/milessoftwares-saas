<?php

/*
| Helpers shared by the petrol feature tests (moved from PetrolOperationsTest).
*/

use App\Models\Attendant;
use App\Models\ExpenseCategory;
use App\Models\FuelProduct;
use App\Models\Nozzle;
use App\Models\PaymentMethod;
use App\Models\Pump;
use App\Models\SaleReversal;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Tank;
use App\Models\User;
use App\Models\Workspace;
use App\Petrol\Cashbook;
use App\Petrol\Permissions;
use Carbon\CarbonImmutable;
use Miles\SharedModuleKit\Envelope;

/**
 * The workspace every petrol test starts from: Acme, SSP, branches Juba and Wau.
 */
function petrolWorkspace(): void
{
    config(['platform-client.modules.finance' => 'https://finance.internal/events']);
    config(['platform-client.mobile.client_id' => 'mobile-client']);
    test()->travelTo(CarbonImmutable::parse('2026-11-08 12:00', 'UTC'));
    test()->juba = test()->platform()->branch('acme', 'Juba');
    test()->wau = test()->platform()->branch('acme', 'Wau');
    test()->asTenant('acme', fn () => Workspace::query()->create([
        'display_name' => 'Acme',
        'currency' => 'SSP',
        'timezone' => 'Africa/Juba',
    ]));
    test()->platform()->moduleEvents = [];
}

/**
 * @return list<string>
 */
function petrolPermissions(): array
{
    return array_values(array_filter(
        (new ReflectionClass(Permissions::class))->getConstants(),
        fn (mixed $value): bool => is_string($value) && substr_count($value, '.') === 2,
    ));
}

function at(string $path = ''): string
{
    return test()->workspaceUrl('acme', $path);
}

/**
 * @return list<string>
 */
function financeEvents(): array
{
    return array_map(
        fn (array $event) => Envelope::fromArray($event)->eventType,
        test()->platform()->moduleEvents['finance'] ?? [],
    );
}

function manager(?User $user = null): User
{
    $member = test()->actingAsMember('acme', petrolPermissions(), branch: test()->juba, user: $user);
    assert($member instanceof User);

    return $member;
}

/**
 * A station ready to sell: PMS at 10.00, 5,000 L in tank T1, nozzle N1, one attendant, an open shift.
 *
 * @return array{tank: string, nozzle: string, attendant: string, shift: string, cash: string, credit: string}
 */
function forecourt(): array
{
    manager();
    test()->post(at('settings/station'), [
        'code' => 'JUBA',
        'collection_mode' => 'both',
        'low_stock_percent' => 15,
        'active' => 1,
        // The tests below record every sale; BillsOnlyTest switches.
        'sales_entry' => 'every_sale',
    ])->assertSessionHasNoErrors();

    test()->post(at('products'), ['name' => 'Petrol', 'code' => 'PMS', 'active' => 1])->assertSessionHasNoErrors();
    $product = test()->asTenant('acme', fn () => FuelProduct::query()->where('code', 'PMS')->sole());
    test()->post(at('settings/prices'), ['fuel_product_id' => $product->id, 'selling_price' => '10.00'])->assertSessionHasNoErrors();

    test()->post(at('tanks'), [
        'fuel_product_id' => $product->id,
        'name' => 'Tank 1',
        'code' => 'T1',
        'capacity' => '20000',
        'status' => 'active',
    ])->assertSessionHasNoErrors();
    $tank = test()->asTenant('acme', fn () => Tank::query()->where('code', 'T1')->sole());
    test()->post(at("tanks/{$tank->id}/opening"), ['litres' => '5000', 'cost' => '8.00'])->assertSessionHasNoErrors();

    test()->post(at('pumps'), ['name' => 'Pump 1', 'code' => 'P1', 'status' => 'active'])->assertSessionHasNoErrors();
    $pump = test()->asTenant('acme', fn () => Pump::query()->where('code', 'P1')->sole());
    test()->post(at("pumps/{$pump->id}/nozzles"), [
        'fuel_product_id' => $product->id,
        'name' => 'Nozzle 1',
        'code' => 'N1',
    ])->assertSessionHasNoErrors();
    $nozzle = test()->asTenant('acme', fn () => Nozzle::query()->where('code', 'N1')->sole());
    test()->post(at("nozzles/{$nozzle->id}/connect"), ['tank_id' => $tank->id])->assertSessionHasNoErrors();

    test()->post(at('attendants'), [
        'name' => 'Amina',
        'employee_code' => 'A1',
        'active' => 1,
        'at_station' => 1,
    ])->assertSessionHasNoErrors();
    $attendant = test()->asTenant('acme', fn () => Attendant::query()->where('employee_code', 'A1')->sole());

    test()->post(at('shifts'), [
        'opening_float' => '100.00',
        'openings' => [['nozzle_id' => $nozzle->id, 'reading' => '1000']],
    ])->assertRedirect();
    $shift = test()->asTenant('acme', fn () => Shift::query()->where('status', Shift::OPEN)->sole());
    test()->post(at("shifts/{$shift->id}/assignments"), [
        'attendant_id' => $attendant->id,
        'nozzle_id' => $nozzle->id,
    ])->assertSessionHasNoErrors();

    $methods = test()->asTenant('acme', fn () => PaymentMethod::query()->where('branch_id', test()->juba)->pluck('id', 'code'));

    return [
        'tank' => $tank->id,
        'nozzle' => $nozzle->id,
        'attendant' => $attendant->id,
        'shift' => $shift->id,
        'cash' => (string) $methods['CASH'],
        'credit' => (string) $methods['CREDIT'],
    ];
}

/**
 * Cancel a sale the way a station does: the current user asks, a second
 * person approves, and the first user carries on.
 */
function cancelSale(string $saleId, string $reason, string $type = 'not_dispensed'): void
{
    $asker = auth()->user();
    test()->post(at("sales/{$saleId}/void"), ['reason' => $reason, 'type' => $type])->assertSessionHasNoErrors();
    $reversal = test()->asTenant('acme', fn () => SaleReversal::query()->where('fuel_sale_id', $saleId)->where('status', 'pending')->sole());
    manager();
    test()->post(at("reversals/{$reversal->id}/approve"))->assertSessionHasNoErrors();
    manager($asker);
}

function sell(array $yard, string $litres, string $amount): void
{
    test()->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'],
        'litres' => $litres,
        'attendant_id' => $yard['attendant'],
        'collected_by' => 'cashier',
        'payments' => [['method_id' => $yard['cash'], 'amount' => $amount]],
    ])->assertSessionHasNoErrors();
}

function bookLitres(string $tankId): int
{
    return test()->asTenant('acme', fn () => Tank::query()->findOrFail($tankId)->quantity_milli);
}

function exceptionsOf(string $type)
{
    return test()->asTenant('acme', fn () => ShiftException::query()->where('type', $type)->get());
}

function expenseCategory(): string
{
    return test()->asTenant('acme', fn () => ExpenseCategory::query()->create([
        'name' => 'Operations',
        'code' => 'OPS',
        'default_type' => 'once',
        'active' => true,
    ])->id);
}

/**
 * Forecourt with Amina linked to her own sign-in, a 300.00 bag limit, and
 * the opener (the manager) as cashier on duty.
 *
 * @return array{0: array<string, string>, 1: User, 2: User}
 */
function cashDay(): array
{
    $yard = forecourt();
    $manager = auth()->user();
    test()->post(at('settings/tolerances'), [
        'fuel_litres' => '2', 'fuel_percent' => '0.5', 'meter_gap_litres' => '0', 'dip_litres' => '20', 'dip_percent' => '0.5',
        'delivery_litres' => '20', 'delivery_percent' => '0.5', 'reversals_per_shift' => '3', 'bag' => ['SSP' => '300.00'],
    ]);
    $amina = test()->platformUser(['name' => 'Amina']);
    test()->asTenant('acme', fn () => Attendant::query()->whereKey($yard['attendant'])->update(['user_id' => $amina->id]));

    return [$yard, $manager, $amina];
}

function asAttendant(User $user): void
{
    test()->actingAsMember('acme', ['petrol.sales.view', 'petrol.sales.create', 'petrol.shifts.view', 'petrol.cash.view', 'petrol.cash.submit'], user: $user, branch: test()->juba);
    test()->put(at('branch'), ['branch_id' => test()->juba]);
}

function rolePermissions(string $role): array
{
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);

    return collect($catalog['roles'])->firstWhere('key', $role)['permissions'];
}

function asCashier(?User $user = null): User
{
    $member = test()->actingAsMember('acme', rolePermissions('cashier'), branch: test()->juba, user: $user);
    test()->put(at('branch'), ['branch_id' => test()->juba]);

    return $member;
}

function drawerNow(string $shiftId): int
{
    return test()->asTenant('acme', fn () => app(Cashbook::class)->drawer($shiftId));
}

function attendantSale(array $yard, string $litres): void
{
    test()->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'],
        'litres' => $litres,
        'attendant_id' => $yard['attendant'],
        'collected_by' => 'attendant',
        'payments' => [['method_id' => $yard['cash'], 'amount' => number_format((float) $litres * 10, 2, '.', '')]],
    ])->assertSessionHasNoErrors();
}
