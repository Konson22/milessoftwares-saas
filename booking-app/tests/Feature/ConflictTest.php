<?php

use App\Enums\ApprovalPolicy;
use App\Enums\BookingStatus;
use App\Enums\ResourceStatus;
use App\Models\Booking;
use App\Models\Resource;
use App\Support\Clock;
use App\Support\Settings;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic, 'seats' => 20]);
    $this->staff = $this->userWithRole('staff');
    $this->actingAs($this->staff);
});

it('refuses a booking that overlaps an approved one', function () {
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:00', 'end_time' => '10:00']));

    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:30', 'end_time' => '10:30']))
        ->assertSessionHasErrors('booking')
        ->assertSessionHas('conflict', fn ($c) => count($c['alternatives']) > 0);

    expect(Booking::query()->count())->toBe(1);
});

it('allows back-to-back bookings (half-open intervals)', function () {
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:00', 'end_time' => '10:00']));
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '10:00', 'end_time' => '11:00']))->assertSessionHasNoErrors();

    expect(Booking::query()->where('status', 'approved')->count())->toBe(2);
});

it('counts the preparation buffer as occupied', function () {
    Settings::put(['buffer_minutes' => 15]);
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:00', 'end_time' => '10:00']));

    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '10:00', 'end_time' => '11:00']))->assertSessionHasErrors('booking');
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '10:15', 'end_time' => '11:00']))->assertSessionHasNoErrors();
});

it('refuses more participants than the room seats', function () {
    $this->post('/bookings', bookingPayload($this->room, ['participants' => 21]))->assertSessionHasErrors('booking');
    expect(Booking::query()->count())->toBe(0);
});

it('refuses bookings outside opening hours', function () {
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '06:00', 'end_time' => '08:00']))->assertSessionHasErrors('booking');
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '19:30', 'end_time' => '20:30']))->assertSessionHasErrors('booking');
});

it('refuses bookings in the past and beyond the advance limit', function () {
    $yesterday = Clock::today()->subDay()->toDateString();
    $this->post('/bookings', bookingPayload($this->room, ['start_date' => $yesterday]))->assertSessionHasErrors('booking');
    $this->post('/bookings', bookingPayload($this->room, ['start_date' => futureDate(400)]))->assertSessionHasErrors('booking');
});

it('refuses bookings that are too long or end before they start', function () {
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '10:00', 'end_time' => '09:00']))->assertSessionHasErrors('end_time');
    Settings::put(['max_duration_minutes' => 60]);
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:00', 'end_time' => '11:00']))->assertSessionHasErrors('booking');
});

it('refuses bookings of resources under maintenance', function () {
    $this->room->update(['status' => ResourceStatus::Maintenance]);
    $this->post('/bookings', bookingPayload($this->room))->assertSessionHasErrors('booking');
});

it('refuses bookings during a maintenance block', function () {
    $admin = $this->userWithRole('administrator');
    $date = futureDate();
    $this->actingAs($admin)->post("/resources/{$this->room->id}/blocks", [
        'reason' => 'maintenance', 'title' => 'Projector repair',
        'start_date' => $date, 'start_time' => '08:00', 'end_date' => $date, 'end_time' => '12:00',
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room, ['start_date' => $date]))->assertSessionHasErrors('booking');
});

it('refuses a block over approved bookings unless they are cancelled with it', function () {
    $this->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    $admin = $this->userWithRole('administrator');
    $block = ['reason' => 'closure', 'title' => 'Office closed', 'start_date' => futureDate(), 'start_time' => '07:00', 'end_date' => futureDate(), 'end_time' => '20:00'];

    $this->actingAs($admin)->post("/resources/{$this->room->id}/blocks", $block)->assertSessionHasErrors('booking');
    expect($booking->refresh()->status)->toBe(BookingStatus::Approved);

    $this->actingAs($admin)->post("/resources/{$this->room->id}/blocks", $block + ['resolve' => [$booking->id]])->assertSessionHasNoErrors();
    expect($booking->refresh()->status)->toBe(BookingStatus::Cancelled);
});

it('lets pending requests overlap but approves only one of them', function () {
    $manual = Resource::factory()->create();
    $manager = $this->userWithRole('resource_manager');
    $manual->managers()->attach($manager->id);
    $other = $this->userWithRole('staff');

    $this->actingAs($this->staff)->post('/bookings', bookingPayload($manual))->assertSessionHasNoErrors();
    $this->actingAs($other)->post('/bookings', bookingPayload($manual))->assertSessionHasNoErrors();
    [$first, $second] = Booking::query()->orderBy('id')->get()->all();

    $this->actingAs($manager)->post("/bookings/{$first->id}/approve")->assertSessionHasNoErrors();
    $this->actingAs($manager)->post("/bookings/{$second->id}/approve")->assertSessionHasErrors('booking');

    expect($first->refresh()->status)->toBe(BookingStatus::Approved)
        ->and($second->refresh()->status)->toBe(BookingStatus::Pending);
});

it('returns problems and alternatives from the live check', function () {
    $this->post('/bookings', bookingPayload($this->room));

    $this->postJson('/bookings/check', bookingPayload($this->room))
        ->assertOk()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('problems.0.code', 'conflict')
        ->assertJsonStructure(['alternatives' => [['resource_id', 'date', 'start', 'end', 'label']]]);

    $this->postJson('/bookings/check', bookingPayload($this->room, ['start_time' => '13:00', 'end_time' => '14:00']))
        ->assertOk()->assertJsonPath('ok', true);
});

it('enforces no double booking in the database itself', function () {
    $this->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();

    // Bypass the application completely: an overlapping approved booking.
    $sneaky = DB::table('bookings')->insertGetId([
        'organization_id' => Tenant::id(),
        'reference' => 'BK-TEST-99999',
        'organizer_id' => $this->staff->id,
        'created_by' => $this->staff->id,
        'title' => 'Sneaky',
        'starts_at' => $booking->starts_at->addMinutes(30),
        'ends_at' => $booking->ends_at->addMinutes(30),
        'participants' => 2,
        'status' => 'approved',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(fn () => DB::table('booking_lines')->insert([
        'organization_id' => Tenant::id(),
        'booking_id' => $sneaky,
        'resource_id' => $this->room->id,
        'quantity' => 1,
        'exclusive' => true,
        'starts_at' => $booking->starts_at->addMinutes(30),
        'ends_at' => $booking->ends_at->addMinutes(30),
        'blocked_until' => $booking->ends_at->addMinutes(30),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('refuses a block over approved bookings in the database itself', function () {
    $this->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();

    expect(fn () => DB::table('resource_blocks')->insert([
        'organization_id' => Tenant::id(),
        'resource_id' => $this->room->id,
        'reason' => 'maintenance',
        'title' => 'Direct insert',
        'starts_at' => $booking->starts_at,
        'ends_at' => $booking->ends_at,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});
