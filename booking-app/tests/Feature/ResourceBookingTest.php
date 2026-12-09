<?php

use App\Enums\ApprovalPolicy;
use App\Enums\BookingStatus;
use App\Enums\LineApproval;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Resource;
use Carbon\CarbonImmutable;

/*
 * ADR-0042 B1: resources of any type, pooled units counted per period,
 * several resources in one booking, each approved by its own managers.
 */

beforeEach(function () {
    $this->staff = $this->userWithRole('staff');
    $this->pool = Resource::factory()->pooled(5)->create(['approval_policy' => ApprovalPolicy::Automatic]);
});

/** One line of $units of the pool, no participants (an asset). */
function poolLine(Resource $pool, int $units, array $overrides = []): array
{
    return bookingPayload($pool, array_merge(['lines' => [['resource_id' => $pool->id, 'quantity' => $units]], 'participants' => null], $overrides));
}

it('lends pooled units until the stock for that period runs out', function () {
    $this->actingAs($this->staff);

    $this->post('/bookings', poolLine($this->pool, 3))->assertSessionHasNoErrors();
    $this->post('/bookings', poolLine($this->pool, 2, ['start_time' => '09:30', 'end_time' => '10:30']))->assertSessionHasNoErrors();
    $this->post('/bookings', poolLine($this->pool, 1, ['start_time' => '09:45', 'end_time' => '10:15']))->assertSessionHasErrors('booking');

    // Once the first loan is back, its units are free again.
    $this->post('/bookings', poolLine($this->pool, 3, ['start_time' => '10:30', 'end_time' => '11:30']))->assertSessionHasNoErrors();

    expect(Booking::query()->where('status', BookingStatus::Approved)->count())->toBe(3)
        ->and(BookingLine::query()->sum('quantity'))->toBe(8);
});

it('refuses more units than the resource has', function () {
    $this->actingAs($this->staff)->post('/bookings', poolLine($this->pool, 6))->assertSessionHasErrors('booking');

    $this->postJson('/bookings/check', poolLine($this->pool, 6))->assertOk()->assertJsonPath('ok', false);
});

it('takes blocked units out of the pool, and leaves the rest bookable', function () {
    $admin = $this->userWithRole('administrator');
    $date = futureDate();
    $this->actingAs($admin)->post("/resources/{$this->pool->id}/blocks", [
        'reason' => 'maintenance', 'title' => 'Two in repair', 'quantity' => 2,
        'start_date' => $date, 'start_time' => '08:00', 'end_date' => $date, 'end_time' => '12:00',
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->staff)->post('/bookings', poolLine($this->pool, 4, ['start_date' => $date]))->assertSessionHasErrors('booking');
    $this->post('/bookings', poolLine($this->pool, 3, ['start_date' => $date]))->assertSessionHasNoErrors();
});

it('refuses a units block that would take away units already lent', function () {
    $this->actingAs($this->staff)->post('/bookings', poolLine($this->pool, 4))->assertSessionHasNoErrors();
    $admin = $this->userWithRole('administrator');
    $date = futureDate();
    $block = ['reason' => 'maintenance', 'title' => 'Repair', 'start_date' => $date, 'start_time' => '08:00', 'end_date' => $date, 'end_time' => '12:00'];

    $this->actingAs($admin)->post("/resources/{$this->pool->id}/blocks", $block + ['quantity' => 2])->assertSessionHasErrors('booking');
    $this->actingAs($admin)->post("/resources/{$this->pool->id}/blocks", $block + ['quantity' => 1])->assertSessionHasNoErrors();
});

it('lends a vehicle over several days and keeps it out of overlapping trips', function () {
    $car = Resource::factory()->asset()->create([
        'approval_policy' => ApprovalPolicy::Automatic,
        'rules' => ['max_duration_minutes' => 7 * 1440],
    ]);
    $start = futureDate();
    $end = CarbonImmutable::parse($start)->addDays(2)->toDateString();
    $this->actingAs($this->staff);

    $this->post('/bookings', bookingPayload($car, ['start_date' => $start, 'start_time' => '08:00', 'end_date' => $end, 'end_time' => '17:00', 'participants' => null]))
        ->assertSessionHasNoErrors();
    $trip = Booking::query()->sole();
    expect($trip->status)->toBe(BookingStatus::Approved)
        ->and($trip->ends_at->diffInHours($trip->starts_at, true))->toBe(57.0);

    $middle = CarbonImmutable::parse($start)->addDay()->toDateString();
    $this->post('/bookings', bookingPayload($car, ['start_date' => $middle, 'start_time' => '09:00', 'end_time' => '10:00', 'participants' => null]))
        ->assertSessionHasErrors('booking');
});

it('waits for every resource\'s managers, each deciding only their own line', function () {
    $roomManager = $this->userWithRole('resource_manager');
    $fleetManager = $this->userWithRole('resource_manager');
    $room = resourceManagedBy($roomManager);
    $car = resourceManagedBy($fleetManager, [], Resource::factory()->asset()->create());

    $this->actingAs($this->staff)->post('/bookings', bookingPayload($room, [
        'lines' => [['resource_id' => $room->id, 'quantity' => 1], ['resource_id' => $car->id, 'quantity' => 1]],
    ]))->assertSessionHasNoErrors();
    $booking = Booking::query()->sole();
    expect($booking->status)->toBe(BookingStatus::Pending)
        ->and($booking->lines()->pluck('approval')->map->value->all())->toBe(['pending', 'pending']);

    // Each manager sees the request in their approvals.
    $this->actingAs($fleetManager)->get('/approvals')->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 1));

    $this->actingAs($roomManager)->post("/bookings/{$booking->id}/approve")->assertSessionHasNoErrors();
    expect($booking->refresh()->status)->toBe(BookingStatus::Pending)
        ->and($booking->lines()->where('resource_id', $room->id)->value('approval'))->toBe(LineApproval::Approved)
        ->and($booking->lines()->where('resource_id', $car->id)->value('approval'))->toBe(LineApproval::Pending);

    // The room manager has nothing left to decide on it.
    $this->actingAs($roomManager)->get('/approvals')->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 0));

    $this->actingAs($fleetManager)->post("/bookings/{$booking->id}/approve")->assertSessionHasNoErrors();
    expect($booking->refresh()->status)->toBe(BookingStatus::Approved);
});

it('rejects the whole booking when one resource is refused', function () {
    $roomManager = $this->userWithRole('resource_manager');
    $fleetManager = $this->userWithRole('resource_manager');
    $room = resourceManagedBy($roomManager);
    $car = resourceManagedBy($fleetManager, [], Resource::factory()->asset()->create());

    $this->actingAs($this->staff)->post('/bookings', bookingPayload($room, [
        'lines' => [['resource_id' => $room->id, 'quantity' => 1], ['resource_id' => $car->id, 'quantity' => 1]],
    ]));
    $booking = Booking::query()->sole();
    $this->actingAs($roomManager)->post("/bookings/{$booking->id}/approve");

    $this->actingAs($fleetManager)->post("/bookings/{$booking->id}/reject", ['reason' => 'Car in service'])->assertSessionHasNoErrors();

    expect($booking->refresh()->status)->toBe(BookingStatus::Rejected)
        ->and($booking->lines()->where('resource_id', $car->id)->value('approval'))->toBe(LineApproval::Rejected);
});

it('asks approval only for the lines that need it', function () {
    $manager = $this->userWithRole('resource_manager');
    $room = resourceManagedBy($manager);

    $this->actingAs($this->staff)->post('/bookings', bookingPayload($room, [
        'lines' => [['resource_id' => $room->id, 'quantity' => 1], ['resource_id' => $this->pool->id, 'quantity' => 2]],
    ]))->assertSessionHasNoErrors();
    $booking = Booking::query()->sole();

    expect($booking->status)->toBe(BookingStatus::Pending)
        ->and($booking->lines()->where('resource_id', $this->pool->id)->value('approval'))->toBe(LineApproval::NotRequired);

    $this->actingAs($manager)->post("/bookings/{$booking->id}/approve")->assertSessionHasNoErrors();
    expect($booking->refresh()->status)->toBe(BookingStatus::Approved);
});

it('refuses the same resource twice in one booking', function () {
    $this->actingAs($this->staff)->post('/bookings', poolLine($this->pool, 1, [
        'lines' => [['resource_id' => $this->pool->id, 'quantity' => 1], ['resource_id' => $this->pool->id, 'quantity' => 1]],
    ]))->assertSessionHasErrors('lines.0.resource_id');
});
