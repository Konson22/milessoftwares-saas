<?php

use App\Enums\CapacityMode;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Member;
use App\Models\Resource;
use App\Models\ResourceType;
use App\Support\Settings;

beforeEach(function () {
    $this->admin = $this->userWithRole('administrator');
});

it('creates a resource with opening hours and its type\'s details', function () {
    $type = ResourceType::factory()->create(['fields' => [['key' => 'floor', 'label' => 'Floor', 'type' => 'text']]]);
    $schedule = collect(range(1, 7))->map(fn ($d) => ['weekday' => $d, 'open' => $d <= 5, 'opens' => '08:00', 'closes' => '17:00'])->all();

    $this->actingAs($this->admin)->post('/resources', [
        'resource_type_id' => $type->id, 'name' => 'Training Room', 'code' => 'TRN', 'capacity_mode' => 'exclusive', 'seats' => 30,
        'hours_mode' => 'within_hours', 'status' => 'active', 'details' => ['floor' => 'Second'],
        'approval_policy' => 'manual', 'schedule' => $schedule, 'managers' => [],
    ])->assertSessionHasNoErrors();

    $room = Resource::query()->where('code', 'TRN')->sole();
    expect($room->schedules()->count())->toBe(5)
        ->and($room->details)->toBe(['floor' => 'Second']);
});

it('creates a pooled resource and refuses fewer units than are booked', function () {
    $type = ResourceType::factory()->asset(CapacityMode::Pooled)->create();
    $schedule = collect(range(1, 7))->map(fn ($d) => ['weekday' => $d, 'open' => true, 'opens' => '07:00', 'closes' => '20:00'])->all();
    $base = ['resource_type_id' => $type->id, 'name' => 'Projectors', 'code' => 'PRJ', 'capacity_mode' => 'pooled', 'quantity' => 4,
        'hours_mode' => 'pickup_return', 'status' => 'active', 'approval_policy' => 'automatic', 'schedule' => $schedule];

    $this->actingAs($this->admin)->post('/resources', $base)->assertSessionHasNoErrors();
    $pool = Resource::query()->where('code', 'PRJ')->sole();
    expect($pool->quantity)->toBe(4);

    $staff = $this->userWithRole('staff');
    $this->actingAs($staff)->post('/bookings', bookingPayload($pool, ['lines' => [['resource_id' => $pool->id, 'quantity' => 3]], 'participants' => null]))->assertSessionHasNoErrors();

    $this->actingAs($this->admin)->put("/resources/{$pool->id}", ['quantity' => 2] + $base)->assertSessionHasErrors('quantity');
    expect($pool->refresh()->quantity)->toBe(4);
});

it('creates resource types and keeps their kind fixed', function () {
    $this->actingAs($this->admin)->post('/resource-types', [
        'name' => 'Generator', 'code' => 'generator', 'kind' => 'asset', 'capacity_mode' => 'exclusive', 'hours_mode' => 'always',
        'rules' => ['max_duration_minutes' => 4320], 'fields' => [['label' => 'Fuel', 'type' => 'text']], 'is_active' => true,
    ])->assertSessionHasNoErrors();
    $type = ResourceType::query()->where('code', 'generator')->sole();
    expect($type->rules)->toBe(['max_duration_minutes' => 4320])->and($type->fields[0]['key'])->toBe('fuel');

    $this->actingAs($this->admin)->put("/resource-types/{$type->id}", [
        'name' => 'Generators', 'code' => 'generator', 'kind' => 'space', 'capacity_mode' => 'exclusive', 'hours_mode' => 'always', 'is_active' => true,
    ])->assertSessionHasNoErrors();
    expect($type->refresh()->name)->toBe('Generators')->and($type->kind->value)->toBe('asset');

    $this->actingAs($this->userWithRole('staff'))->get('/resource-types')->assertForbidden();
});

it('refuses closing times before opening times', function () {
    $schedule = collect(range(1, 7))->map(fn ($d) => ['weekday' => $d, 'open' => true, 'opens' => '17:00', 'closes' => '08:00'])->all();

    $type = ResourceType::factory()->create();
    $this->actingAs($this->admin)->post('/resources', ['resource_type_id' => $type->id, 'name' => 'Bad', 'code' => 'BAD', 'capacity_mode' => 'exclusive', 'seats' => 5, 'hours_mode' => 'within_hours', 'status' => 'active', 'approval_policy' => 'manual', 'schedule' => $schedule])
        ->assertSessionHasErrors('schedule.0.closes');
});

it('lets a resource manager edit only their own resource and not its approval policy', function () {
    $manager = $this->userWithRole('resource_manager');
    $mine = resourceManagedBy($manager);
    $other = Resource::factory()->create();

    $this->actingAs($manager)->get("/resources/{$other->id}/edit")->assertForbidden();

    $schedule = collect(range(1, 7))->map(fn ($d) => ['weekday' => $d, 'open' => true, 'opens' => '07:00', 'closes' => '20:00'])->all();
    $this->actingAs($manager)->put("/resources/{$mine->id}", [
        'resource_type_id' => $mine->resource_type_id, 'name' => 'Renamed', 'code' => $mine->code, 'seats' => 25, 'hours_mode' => 'within_hours',
        'approval_policy' => 'automatic', 'status' => 'inactive', 'schedule' => $schedule,
    ])->assertSessionHasNoErrors();

    $mine->refresh();
    expect($mine->name)->toBe('Renamed')->and($mine->approval_policy->value)->toBe('manual')->and($mine->status->value)->toBe('active');
});

it('lists the people Booking is open to, with their workspace roles', function () {
    $staff = $this->userWithRole('staff', ['name' => 'Akol Deng']);

    $this->actingAs($this->admin)->get('/people')->assertOk()
        ->assertInertia(fn ($page) => $page->component('people/index')
            ->where('people', fn ($people) => collect($people)->contains(fn ($p) => $p['id'] === $staff->id && $p['roles'] === ['Staff'])));
});

it('records a person\'s department, phone, job title and managed resources', function () {
    $staff = $this->userWithRole('staff');
    $department = Department::query()->create(['name' => 'Finance', 'code' => 'FIN']);
    $room = Resource::factory()->create();

    $this->actingAs($this->admin)->put("/people/{$staff->id}", [
        'department_id' => $department->id, 'phone' => '+211 900 000 000', 'job_title' => 'Accountant', 'resources' => [$room->id],
    ])->assertSessionHasNoErrors();

    expect(Member::query()->where('user_id', $staff->id)->sole())
        ->department_id->toBe($department->id)
        ->job_title->toBe('Accountant')
        ->and($staff->managedResources()->pluck('resources.id')->all())->toBe([$room->id])
        ->and(AuditLog::query()->where('action', 'person.updated')->exists())->toBeTrue();
});

it('refuses a department from another workspace', function () {
    $staff = $this->userWithRole('staff');
    $elsewhere = $this->asTenant('globex', fn () => Department::query()->create(['name' => 'Elsewhere', 'code' => 'ELS']));

    $this->actingAs($this->admin)->put("/people/{$staff->id}", ['department_id' => $elsewhere->id])
        ->assertSessionHasErrors('department_id');
});

it('applies role changes made on the platform at once', function () {
    $staff = $this->userWithRole('staff');
    $this->actingAs($staff)->get('/audit')->assertForbidden();

    $this->giveRole($staff, 'administrator');

    $this->actingAs($staff)->get('/audit')->assertOk();
});

it('shuts people out when the platform withdraws their access', function () {
    $staff = $this->userWithRole('staff');
    $this->actingAs($staff)->get('/calendar')->assertOk();

    $this->revokeAccess($staff);

    $this->actingAs($staff)->get('/calendar')->assertForbidden();
});

it('saves settings and audits the change', function () {
    $this->actingAs($this->admin)->put('/settings/booking', [
        'default_approval_policy' => 'manual', 'min_duration_minutes' => 30, 'max_duration_minutes' => 480, 'max_advance_days' => 90,
        'min_notice_minutes' => 60, 'cancellation_notice_minutes' => 0, 'modification_notice_minutes' => 60, 'buffer_minutes' => 10,
        'recurrence_max_occurrences' => 26, 'recurrence_max_months' => 6, 'reminder_minutes' => [60], 'auto_complete' => true,
        'show_titles_to_staff' => false,
    ])->assertSessionHasNoErrors();

    expect(Settings::get('buffer_minutes'))->toBe(10)
        ->and(AuditLog::query()->where('action', 'settings.updated')->exists())->toBeTrue();
});

it('hides other people\'s meeting details from staff when titles are not shared', function () {
    Settings::put(['show_titles_to_staff' => false]);
    $room = Resource::factory()->create(['approval_policy' => 'automatic']);
    $alice = $this->userWithRole('staff');
    $this->actingAs($alice)->post('/bookings', bookingPayload($room, ['title' => 'Secret strategy']));

    $bob = $this->userWithRole('staff');
    $json = $this->actingAs($bob)->getJson('/calendar/events?start='.futureDate().'T00:00:00Z&end='.futureDate().'T23:59:00Z')->assertOk()->getContent();

    expect($json)->not->toContain('Secret strategy');
});
