<?php

use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Track;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * GPS routes belong to a car or to the logbook only. On a sheet that
 * names a main asset (a vehicle sheet) the route needs one of its cars,
 * assigned to the driver where the sheet says so; an entry linked to a
 * route names the route's car; the car's page lists its routes.
 */

function carApi(string $path): string
{
    return test()->workspaceUrl('acme', 'api/v1/'.ltrim($path, '/'));
}

function carPhone($user): void
{
    test()->actingAsAppMember('acme', rolePermissions('logbook_contributor'), user: $user);
    Cache::flush();
}

function routeSheet($logbook, string $code, bool $vehicle, bool $assignedOnly = false): LogSheet
{
    test()->post(p("logbooks/{$logbook->id}/sheets"), ['name' => "{$code} log", 'code' => $code, 'review_required' => false])->assertSessionHasNoErrors();
    $sheet = inTenant(fn () => LogSheet::query()->where('code', $code)->sole());
    $fields = $vehicle
        ? [['name' => 'vehicle', 'label' => 'Vehicle', 'type' => 'resource', 'required' => true, 'resource_type' => 'Vehicles'], ['name' => 'purpose', 'label' => 'Purpose', 'type' => 'text', 'required' => true]]
        : [['name' => 'purpose', 'label' => 'Purpose', 'type' => 'text', 'required' => true]];
    test()->post(p("sheets/{$sheet->id}/publish"), [
        'fields' => $fields,
        'location' => ['mode' => 'route', 'required' => false, 'resource_required' => false],
        'recording' => $vehicle ? ['mode' => 'on_demand', 'subject' => 'vehicle', 'assigned_only' => $assignedOnly] : ['mode' => 'on_demand'],
    ])->assertSessionHasNoErrors();

    return inTenant(fn () => $sheet->fresh(['publishedVersion']));
}

function routeStart(LogSheet $sheet, ?string $carId): TestResponse
{
    return test()->postJson(carApi('tracks'), ['id' => (string) Str::uuid7(), 'sheet_id' => $sheet->id, 'resource_id' => $carId, 'status' => 'recording', 'started_at' => '2026-11-20T07:00:00Z']);
}

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'GEN-01', 'name' => 'Generator', 'type' => 'Generator'])->assertSessionHasNoErrors();
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->generator = inTenant(fn () => LogResource::query()->where('code', 'GEN-01')->sole());
    $this->logbook = logbook('Transport');
});

it('lets a route on a plain sheet belong to the logbook only, or to any car', function () {
    $sheet = routeSheet($this->logbook, 'PAT', vehicle: false);
    carPhone($this->team['writer']);

    routeStart($sheet, null)->assertOk();
    routeStart($sheet, $this->car->id)->assertOk()->assertJsonPath('resource.label', 'VEH-01 · Land Cruiser');
    expect(inTenant(fn () => Track::query()->pluck('logbook_id')->unique()->all()))->toBe([$this->logbook->id]);
});

it('needs one of the sheet\'s cars for a route on a vehicle sheet', function () {
    $sheet = routeSheet($this->logbook, 'VM', vehicle: true);
    carPhone($this->team['writer']);

    routeStart($sheet, null)->assertStatus(409)->assertJsonPath('code', 'resource_required');
    routeStart($sheet, $this->generator->id)->assertStatus(409)->assertJsonPath('code', 'resource_unknown');
    routeStart($sheet, $this->car->id)->assertOk();
});

it('takes only a car assigned to the driver that day on an "assigned only" sheet', function () {
    $sheet = routeSheet($this->logbook, 'VM', vehicle: true, assignedOnly: true);
    carPhone($this->team['writer']);
    routeStart($sheet, $this->car->id)->assertStatus(409)->assertJsonPath('code', 'resource_unassigned');

    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("resources/{$this->car->id}/assignments"), ['user_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
    carPhone($this->team['writer']);
    routeStart($sheet, $this->car->id)->assertOk();
});

it('refuses to submit an entry about another car than its route\'s', function () {
    $this->post(p('resources'), ['code' => 'VEH-02', 'name' => 'Hilux', 'type' => 'Car'])->assertSessionHasNoErrors();
    $hilux = inTenant(fn () => LogResource::query()->where('code', 'VEH-02')->sole());
    $sheet = routeSheet($this->logbook, 'VM', vehicle: true);
    carPhone($this->team['writer']);
    $trackId = routeStart($sheet, $this->car->id)->assertOk()->json('id');

    $entry = fn (string $carId) => [
        'id' => (string) Str::uuid7(), 'sheet_id' => $sheet->id, 'version_id' => $sheet->published_version_id, 'occurred_at' => '2026-11-20T08:00:00Z',
        'values' => ['vehicle' => $carId, 'purpose' => 'Field visit'], 'submit' => true, 'track_id' => $trackId,
    ];
    $this->postJson(carApi('entries'), $entry($hilux->id))->assertStatus(422)->assertJsonValidationErrors('location');
    $this->postJson(carApi('entries'), $entry($this->car->id))->assertCreated();
});

it('lists a car\'s routes on its page', function () {
    $sheet = routeSheet($this->logbook, 'PAT', vehicle: false);
    carPhone($this->team['writer']);
    routeStart($sheet, $this->car->id)->assertOk();
    routeStart($sheet, null)->assertOk();

    as_($this->team['manager'], 'logbook_manager');
    $this->get(p("resources/{$this->car->id}"))->assertInertia(fn ($page) => $page
        ->has('routes', 1)
        ->where('routesTotal', 1)
        ->where('routes.0.logbook', 'Transport'));
    $this->get(p("resources/{$this->generator->id}"))->assertInertia(fn ($page) => $page->has('routes', 0));
});
