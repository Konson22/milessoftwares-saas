<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\WorkFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * ADR-0033 phase 1, assets: owning department and acquisition date on the
 * register, an operational status changed only through an audited
 * transition with a reason, and photos and documents kept privately.
 */

const ASSET_DEPARTMENT = '01a1f5aa-0000-7000-8000-0000000000d1';

beforeEach(function () {
    Storage::fake('local');
    $this->team = team();
    $this->platform()->departments['acme'] = [
        ['id' => ASSET_DEPARTMENT, 'branch_id' => null, 'parent_department_id' => null, 'name' => 'Transport', 'code' => 'TRN', 'status' => 'active'],
    ];
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), [
        'code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car',
        'department_id' => ASSET_DEPARTMENT, 'acquired_on' => '2024-03-01',
    ])->assertSessionHasNoErrors();
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
});

it('keeps the owning department and acquisition date, and starts available', function () {
    expect($this->car->department_id)->toBe(ASSET_DEPARTMENT)
        ->and($this->car->acquired_on->toDateString())->toBe('2024-03-01')
        ->and($this->car->operational_status)->toBe('available');

    $this->get(p("resources/{$this->car->id}"))->assertInertia(fn ($page) => $page
        ->where('resource.department', 'Transport')
        ->where('resource.operationalStatus', 'available'));

    // An older form sends neither field and keeps both.
    $this->put(p("resources/{$this->car->id}"), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car'])->assertSessionHasNoErrors();
    expect($this->car->fresh()->department_id)->toBe(ASSET_DEPARTMENT);

    $this->put(p("resources/{$this->car->id}"), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car', 'acquired_on' => now()->addDay()->toDateString()])
        ->assertSessionHasErrors('acquired_on');
});

it('changes the operational status with a reason, in the history', function () {
    $url = p("resources/{$this->car->id}/operational-status");

    $this->put($url, ['operational_status' => 'out_of_service'])->assertSessionHasErrors('operational_note');
    $this->put($url, ['operational_status' => 'parked'])->assertSessionHasErrors('operational_status');

    $this->put($url, ['operational_status' => 'out_of_service', 'operational_note' => 'Brakes failed inspection'])->assertSessionHasNoErrors();
    $car = $this->car->fresh();
    expect($car->operational_status)->toBe('out_of_service')
        ->and($car->operational_note)->toBe('Brakes failed inspection')
        ->and($car->operational_changed_at)->not->toBeNull();

    $this->put($url, ['operational_status' => 'available'])->assertSessionHasNoErrors();
    expect($this->car->fresh()->operational_note)->toBeNull();

    $events = inTenant(fn () => AuditEvent::query()->where('action', 'resource.operational_status')->oldest()->get());
    expect($events)->toHaveCount(2)
        ->and($events[0]->details)->toMatchArray(['from' => 'Available', 'to' => 'Out of service', 'note' => 'Brakes failed inspection']);
});

it('lets only asset managers change the status or the files', function () {
    as_($this->team['writer'], 'logbook_contributor');

    $this->put(p("resources/{$this->car->id}/operational-status"), ['operational_status' => 'restricted', 'operational_note' => 'x'])->assertForbidden();
    $this->post(p("resources/{$this->car->id}/files"), ['kind' => 'photo', 'file' => UploadedFile::fake()->image('car.jpg')])->assertForbidden();
    expect($this->car->fresh()->operational_status)->toBe('available');
});

it('keeps photos and documents, served only through the app', function () {
    $this->post(p("resources/{$this->car->id}/files"), ['kind' => 'photo', 'file' => UploadedFile::fake()->image('car.jpg')])->assertSessionHasNoErrors();
    $this->post(p("resources/{$this->car->id}/files"), ['kind' => 'document', 'file' => UploadedFile::fake()->create('insurance.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
    $this->post(p("resources/{$this->car->id}/files"), ['kind' => 'evidence', 'file' => UploadedFile::fake()->image('x.jpg')])->assertSessionHasErrors('kind');

    $files = inTenant(fn () => WorkFile::query()->where('resource_id', $this->car->id)->get());
    expect($files)->toHaveCount(2);
    Storage::disk('local')->assertExists($files[0]->path);

    $this->get(p("resources/{$this->car->id}"))->assertInertia(fn ($page) => $page->has('files', 2));
    $this->get(p("work-files/{$files[0]->id}"))->assertOk();

    $this->delete(p("resource-files/{$files[0]->id}"))->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($files[0]->path);
    expect(inTenant(fn () => AuditEvent::query()->whereIn('action', ['resource.file_added', 'resource.file_removed'])->count()))->toBe(3);
});
