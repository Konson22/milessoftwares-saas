<?php

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Hall;
use App\Models\Member;
use App\Support\Settings;

beforeEach(function () {
    $this->admin = $this->userWithRole('administrator');
});

it('creates a hall with opening hours and equipment', function () {
    $schedule = collect(range(1, 7))->map(fn ($d) => ['weekday' => $d, 'open' => $d <= 5, 'opens' => '08:00', 'closes' => '17:00'])->all();

    $this->actingAs($this->admin)->post('/halls', [
        'name' => 'Training Room', 'code' => 'TRN', 'capacity' => 30, 'status' => 'active',
        'approval_policy' => 'manual', 'schedule' => $schedule, 'managers' => [], 'equipment' => [],
    ])->assertSessionHasNoErrors();

    $hall = Hall::query()->where('code', 'TRN')->sole();
    expect($hall->schedules()->count())->toBe(5);
});

it('refuses closing times before opening times', function () {
    $schedule = collect(range(1, 7))->map(fn ($d) => ['weekday' => $d, 'open' => true, 'opens' => '17:00', 'closes' => '08:00'])->all();

    $this->actingAs($this->admin)->post('/halls', ['name' => 'Bad', 'code' => 'BAD', 'capacity' => 5, 'status' => 'active', 'approval_policy' => 'manual', 'schedule' => $schedule])
        ->assertSessionHasErrors('schedule.0.closes');
});

it('lets a hall manager edit only their own hall and not its approval policy', function () {
    $manager = $this->userWithRole('hall_manager');
    $mine = hallManagedBy($manager);
    $other = Hall::factory()->create();

    $this->actingAs($manager)->get("/halls/{$other->id}/edit")->assertForbidden();

    $schedule = collect(range(1, 7))->map(fn ($d) => ['weekday' => $d, 'open' => true, 'opens' => '07:00', 'closes' => '20:00'])->all();
    $this->actingAs($manager)->put("/halls/{$mine->id}", [
        'name' => 'Renamed', 'code' => $mine->code, 'capacity' => 25, 'approval_policy' => 'automatic', 'status' => 'inactive', 'schedule' => $schedule,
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

it('records a person\'s department, phone, job title and managed halls', function () {
    $staff = $this->userWithRole('staff');
    $department = Department::query()->create(['name' => 'Finance', 'code' => 'FIN']);
    $hall = Hall::factory()->create();

    $this->actingAs($this->admin)->put("/people/{$staff->id}", [
        'department_id' => $department->id, 'phone' => '+211 900 000 000', 'job_title' => 'Accountant', 'halls' => [$hall->id],
    ])->assertSessionHasNoErrors();

    expect(Member::query()->where('user_id', $staff->id)->sole())
        ->department_id->toBe($department->id)
        ->job_title->toBe('Accountant')
        ->and($staff->managedHalls()->pluck('halls.id')->all())->toBe([$hall->id])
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
    $hall = Hall::factory()->create(['approval_policy' => 'automatic']);
    $alice = $this->userWithRole('staff');
    $this->actingAs($alice)->post('/bookings', bookingPayload($hall, ['title' => 'Secret strategy']));

    $bob = $this->userWithRole('staff');
    $json = $this->actingAs($bob)->getJson('/calendar/events?start='.futureDate().'T00:00:00Z&end='.futureDate().'T23:59:00Z')->assertOk()->getContent();

    expect($json)->not->toContain('Secret strategy');
});
