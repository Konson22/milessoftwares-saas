<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\Models\VehicleDetail;
use App\Logbook\ResourceCategories;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * ADR-0034 phase 1: one asset register with lifecycle stages apart from
 * availability, registration and vehicle details, automatic codes,
 * custody (one custodian at a time, history kept), the default
 * categories reaching existing workspaces, and asset type packages
 * applied idempotently.
 */

const FLEET_DEPARTMENT = '01a1f5aa-0000-7000-8000-0000000000d7';

beforeEach(function () {
    $this->team = team();
    $this->platform()->departments['acme'] = [
        ['id' => FLEET_DEPARTMENT, 'branch_id' => null, 'parent_department_id' => null, 'name' => 'Fleet', 'code' => 'FLT', 'status' => 'active'],
    ];
    as_($this->team['manager'], 'logbook_manager');
    $this->vehicles = inTenant(function () {
        ResourceCategories::ensure();

        return ResourceCategory::query()->where('key', 'vehicles')->sole();
    });
});

function registerFoundationAsset(string $code, array $extra = []): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} unit", 'type' => 'Diesel generator', ...$extra])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->latest('created_at')->latest('id')->firstOrFail());
}

it('keeps the lifecycle stage apart from availability, the old status following it', function () {
    $gen = registerFoundationAsset('GEN-01', ['lifecycle_stage' => 'registered']);
    expect($gen->lifecycle_stage)->toBe('registered')->and($gen->status)->toBe('inactive')->and($gen->operational_status)->toBe('available');

    $url = p("resources/{$gen->id}/lifecycle");
    $this->put($url, ['lifecycle_stage' => 'commissioned'])->assertSessionHasNoErrors();
    $gen->refresh();
    expect($gen->status)->toBe('active')->and($gen->commissioned_on)->not->toBeNull();

    // Disposal needs an approved request; registered is behind it.
    $this->put($url, ['lifecycle_stage' => 'disposed'])->assertSessionHasErrors('lifecycle_stage');
    $this->put($url, ['lifecycle_stage' => 'registered'])->assertSessionHasErrors('lifecycle_stage');
    // Decommissioning says why.
    $this->put($url, ['lifecycle_stage' => 'decommissioned'])->assertSessionHasErrors('lifecycle_note');
    $this->put($url, ['lifecycle_stage' => 'decommissioned', 'lifecycle_note' => 'Engine seized'])->assertSessionHasNoErrors();
    expect($gen->fresh()->status)->toBe('retired');

    $events = inTenant(fn () => AuditEvent::query()->where('action', 'resource.lifecycle')->count());
    expect($events)->toBe(2);

    // Later stages are not chosen at registration.
    $this->post(p('resources'), ['code' => 'GEN-02', 'name' => 'x', 'type' => 'Generator', 'lifecycle_stage' => 'retired'])->assertSessionHasErrors('lifecycle_stage');
});

it('moves the stage when an older form sends a status', function () {
    $gen = registerFoundationAsset('GEN-03');
    $this->put(p("resources/{$gen->id}"), ['code' => 'GEN-03', 'name' => 'x', 'type' => 'Generator', 'status' => 'retired'])->assertSessionHasNoErrors();
    expect($gen->fresh()->lifecycle_stage)->toBe('retired');
    $this->put(p("resources/{$gen->id}"), ['code' => 'GEN-03', 'name' => 'x', 'type' => 'Generator', 'status' => 'active'])->assertSessionHasNoErrors();
    expect($gen->fresh()->lifecycle_stage)->toBe('active');
});

it('gives the next code for the category when none is typed', function () {
    $a = registerFoundationAsset('', ['type' => 'Car', 'category_id' => $this->vehicles->id]);
    $b = registerFoundationAsset('', ['type' => 'Pickup', 'category_id' => $this->vehicles->id]);
    $g = registerFoundationAsset('', ['type' => 'Diesel generator']);
    expect([$a->code, $b->code, $g->code])->toBe(['VEH-0001', 'VEH-0002', 'GEN-0001']);
});

it('keeps registration, acquisition and vehicle details, unique where they must be', function () {
    $car = registerFoundationAsset('VEH-10', [
        'type' => 'Pickup', 'category_id' => $this->vehicles->id, 'barcode' => 'BC-123', 'ownership_type' => 'owned',
        'purchase_cost' => '25000.50', 'purchase_currency' => 'usd', 'supplier' => 'Toyota SS', 'warranty_expires_on' => '2027-01-31',
        'useful_life_months' => 96, 'condition' => 'good', 'department_id' => FLEET_DEPARTMENT,
        'vehicle' => ['registration_number' => 'ssd 123 a', 'vin' => 'JT123', 'fuel_type' => 'diesel', 'year' => 2022, 'odometer_at_registration' => 1200],
    ]);
    expect($car->purchase_cost)->toBe('25000.50')->and($car->purchase_currency)->toBe('USD')->and($car->condition)->toBe('good');
    $vehicle = inTenant(fn () => VehicleDetail::query()->sole());
    expect($vehicle->registration_number)->toBe('SSD 123 A')->and($vehicle->odometer_at_registration)->toBe(1200);

    $this->get(p("resources/{$car->id}"))->assertInertia(fn ($page) => $page
        ->where('resource.isVehicle', true)
        ->where('resource.vehicle.registrationNumber', 'SSD 123 A')
        ->where('resource.barcode', 'BC-123'));

    // Another vehicle with the same plate, or the same barcode, is refused.
    $this->post(p('resources'), ['code' => 'VEH-11', 'name' => 'x', 'type' => 'Car', 'category_id' => $this->vehicles->id, 'barcode' => 'BC-123'])
        ->assertSessionHasErrors('barcode');
    $this->post(p('resources'), [
        'code' => 'VEH-11', 'name' => 'x', 'type' => 'Car', 'category_id' => $this->vehicles->id, 'vehicle' => ['registration_number' => 'SSD 123 A'],
    ])->assertSessionHasErrors('vehicle.registration_number');
    // A cost says its currency.
    $this->post(p('resources'), ['code' => 'GEN-12', 'name' => 'x', 'type' => 'Generator', 'purchase_cost' => '10', 'purchase_currency' => ''])
        ->assertSessionHasErrors('purchase_currency');
    // A generator keeps no vehicle row, whatever the form sends.
    registerFoundationAsset('GEN-13', ['vehicle' => ['registration_number' => 'NOPE']]);
    expect(inTenant(fn () => VehicleDetail::query()->count()))->toBe(1);
});

it('keeps one custodian at a time and the custody history', function () {
    $gen = registerFoundationAsset('GEN-20');
    $url = p("resources/{$gen->id}/custodian");
    $staff = inTenant(fn () => Person::query()->create(['name' => 'Gina Guard', 'employment_status' => 'active']));
    $store = inTenant(fn () => Location::query()->create(['name' => 'Main store']));

    $yard = inTenant(fn () => Location::query()->create(['name' => 'Yard']));
    // ADR-0040 O3: custody held by a person ends only with a return, so the history starts at a place.
    $this->post($url, ['target_type' => 'location', 'target_id' => $yard->id, 'starts_on' => '2026-01-01', 'condition' => 'good'])->assertSessionHasNoErrors();
    $this->post($url, ['target_type' => 'department', 'target_id' => FLEET_DEPARTMENT, 'starts_on' => '2026-03-01'])->assertSessionHasNoErrors();
    $this->post($url, ['target_type' => 'department', 'target_id' => FLEET_DEPARTMENT, 'starts_on' => '2026-04-01'])->assertSessionHasErrors('target_id');
    $this->post($url, ['target_type' => 'person', 'target_id' => $staff->id, 'starts_on' => '2026-02-01'])->assertSessionHasErrors('starts_on');
    $this->post($url, ['target_type' => 'location', 'target_id' => $store->id, 'starts_on' => '2026-05-01'])->assertSessionHasNoErrors();
    $this->post($url, ['target_type' => 'person', 'target_id' => $staff->id])->assertSessionHasNoErrors();
    $this->post($url, ['target_type' => 'department', 'target_id' => '01a1f5aa-0000-7000-8000-0000000000ff'])->assertSessionHasErrors('target_id');
    $this->post($url, ['target_type' => 'department', 'target_id' => FLEET_DEPARTMENT])->assertSessionHasErrors(['target_id' => 'It is allocated to Gina Guard: record its return first.']);

    $rows = inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $gen->id)->where('role', 'custodian')->orderBy('starts_on')->get());
    expect($rows)->toHaveCount(4)
        ->and($rows[0]->ends_on->toDateString())->toBe('2026-02-28')
        ->and($rows[1]->ends_on->toDateString())->toBe('2026-04-30')
        ->and($rows[3]->person_id)->toBe($staff->id)->and($rows[3]->ends_on)->toBeNull();

    $this->get(p("resources/{$gen->id}"))->assertInertia(fn ($page) => $page->where('custodian.holder', 'Gina Guard')->where('custodian.type', 'person'));

    // The custodian member may still be an operator of it.
    $this->post(p("resources/{$gen->id}/assignments"), ['user_id' => $this->team['writer']->id])->assertSessionHasNoErrors();

    as_($this->team['writer'], 'logbook_contributor');
    $this->post($url, ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertForbidden();
});

it('adds new default categories to a workspace that already has its own', function () {
    inTenant(function () {
        // An older workspace: these categories (and their subcategories) never existed.
        $old = ResourceCategory::query()->whereIn('key', ['machinery', 'office', 'warehouse'])->pluck('id');
        ResourceSubcategory::query()->whereIn('category_id', $old)->delete();
        ResourceCategory::query()->whereIn('id', $old)->delete();
        // A workspace category already called like a new default is not doubled.
        ResourceCategory::query()->create(['name' => 'Warehouse equipment', 'sort' => 5, 'active' => true]);
        ResourceCategories::ensure();
    });
    $names = inTenant(fn () => ResourceCategory::query()->pluck('name')->all());
    expect(array_count_values($names)['Warehouse equipment'])->toBe(1)
        ->and($names)->toContain('Machinery and tools', 'Office equipment and furniture');
    expect(ResourceCategories::guessKey('Office chair'))->toBe('office')
        ->and(ResourceCategories::guessKey('Forklift'))->toBe('warehouse')
        ->and(ResourceCategories::guessKey('Welding machine'))->toBe('machinery');
});

it('sets up an asset type package once, linking later assets to the same sheets', function () {
    $book = logbook('Power');
    $this->post(p('resources'), ['template' => 'starter:generator', 'code' => 'GEN-31', 'name' => 'Main', 'type' => 'Diesel generator'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['template' => 'starter:generator', 'code' => 'GEN-32', 'name' => 'Backup', 'type' => 'Diesel generator'])->assertSessionHasNoErrors();
    [$first, $second] = inTenant(fn () => [LogResource::query()->where('code', 'GEN-31')->sole(), LogResource::query()->where('code', 'GEN-32')->sole()]);

    $this->post(p("resources/{$first->id}/package"), ['logbook_id' => $book->id])->assertSessionHasNoErrors();
    $sheets = inTenant(fn () => LogSheet::query()->where('logbook_id', $book->id)->whereNotNull('starter_key')->count());
    expect($sheets)->toBe(4);

    // Twice: nothing new.
    $this->post(p("resources/{$first->id}/package"), ['logbook_id' => $book->id])->assertSessionHasNoErrors();
    // Another generator joins the same sheets.
    $this->post(p("resources/{$second->id}/package"), ['logbook_id' => $book->id])->assertSessionHasNoErrors();
    expect(inTenant(fn () => LogSheet::query()->where('logbook_id', $book->id)->count()))->toBe(4)
        ->and(inTenant(fn () => DB::table('log_sheet_resources')->where('log_resource_id', $second->id)->count()))->toBe(4);

    // Packages make log sheets: logbook management, not asset keeping.
    test()->actingAsMember('acme', ['logbook.view', 'logbook.assets.manage'], user: $this->team['manager']);
    Cache::flush();
    $this->post(p("resources/{$first->id}/package"), ['logbook_id' => $book->id])->assertForbidden();
});
