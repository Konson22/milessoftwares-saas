<?php

use App\Logbook\Models\LogResource;
use Illuminate\Support\Facades\Cache;

/*
 * ADR-0033 catalog 1.5.0: asset managers keep assets without managing
 * logbooks; exports need their own permission; the new field roles
 * (driver, technician, inspector, supervisor) get only what they need.
 */

beforeEach(function () {
    $this->team = team();
});

it('lets an asset manager register assets, and keeps logbook managers able to', function () {
    as_($this->team['manager'], 'assets_viewer');
    $this->post(p('resources'), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car'])->assertForbidden();

    test()->actingAsMember('acme', ['assets.view', 'assets.assets.manage'], user: $this->team['manager']);
    Cache::flush();
    $this->post(p('resources'), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car'])->assertSessionHasNoErrors();
    $car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->get(p("resources/{$car->id}"))->assertInertia(fn ($page) => $page->where('canManage', true));
    // Making log sheets from a starter is still logbook management.
    $this->post(p("resources/{$car->id}/starter"), ['template' => 'VEH'])->assertForbidden();

    // A custom role from before 1.5.0, holding only assets.manage, still keeps assets.
    test()->actingAsMember('acme', ['assets.manage'], user: $this->team['manager']);
    Cache::flush();
    $this->put(p("resources/{$car->id}"), ['code' => 'VEH-01', 'name' => 'Land Cruiser 2', 'type' => 'Car'])->assertSessionHasNoErrors();
});

it('needs Export reports to download, while Read reports still shows the page', function () {
    test()->actingAsMember('acme', ['assets.view', 'assets.reports.view'], user: $this->team['manager']);
    Cache::flush();
    $this->get(p('reports'))->assertOk();
    $this->get(p('reports/entries.csv'))->assertForbidden();
    $this->get(p('reports/compliance.pdf'))->assertForbidden();

    as_($this->team['manager'], 'assets_viewer');
    $this->get(p('reports/entries.csv'))->assertOk();
});

it('gives the new field roles only what they need', function () {
    expect(rolePermissions('assets_driver'))->toContain('assets.vehicles.operate', 'assets.entries.create')
        ->not->toContain('assets.assets.manage', 'assets.maintenance.approve', 'assets.reports.view')
        ->and(rolePermissions('assets_technician'))->toContain('assets.issues.resolve')->not->toContain('assets.maintenance.approve')
        ->and(rolePermissions('assets_inspector'))->toContain('assets.entries.create', 'assets.view')
        ->and(rolePermissions('assets_supervisor'))->toContain('assets.maintenance.approve', 'assets.entries.review')->not->toContain('assets.manage')
        ->and(rolePermissions('assets_manager'))->toContain('assets.assets.manage', 'assets.reports.export');

    as_($this->team['writer'], 'assets_driver');
    $this->post(p('resources'), ['code' => 'X-1', 'name' => 'X', 'type' => 'Car'])->assertForbidden();
    $this->get(p('reports'))->assertForbidden();
});
