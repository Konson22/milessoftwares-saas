<?php

use App\Enums\ApprovalPolicy;
use App\Enums\BookingStatus;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingStatusHistory;
use App\Models\Resource;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->manager = $this->userWithRole('resource_manager');
    $this->room = resourceManagedBy($this->manager);
    $this->staff = $this->userWithRole('staff');
});

it('creates a pending request with a reference, history and audit record', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room))->assertRedirect();

    $booking = Booking::query()->sole();
    expect($booking->status)->toBe(BookingStatus::Pending)
        ->and($booking->reference)->toMatch('/^BK-\d{4}-\d{5}$/')
        ->and($booking->organizer_id)->toBe($this->staff->id)
        ->and(BookingStatusHistory::query()->where('booking_id', $booking->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'booking.created')->where('entity_id', $booking->id)->exists())->toBeTrue();
});

it('lets a resource manager approve a pending request', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();

    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/approve", ['note' => 'Fine'])->assertRedirect();

    $booking->refresh();
    expect($booking->status)->toBe(BookingStatus::Approved)
        ->and($booking->approval_method)->toBe('manual')
        ->and($booking->decided_by)->toBe($this->manager->id);
});

it('requires a reason to reject', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();

    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/reject", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/reject", ['reason' => 'Reserved for the board'])->assertRedirect();

    expect($booking->refresh()->status)->toBe(BookingStatus::Rejected)
        ->and($booking->decision_reason)->toBe('Reserved for the board');
});

it('refuses approval by staff and by managers of other resources', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    $otherManager = $this->userWithRole('resource_manager');
    resourceManagedBy($otherManager);

    $this->actingAs($this->staff)->post("/bookings/{$booking->id}/approve")->assertForbidden();
    $this->actingAs($otherManager)->post("/bookings/{$booking->id}/approve")->assertForbidden();
    expect($booking->refresh()->status)->toBe(BookingStatus::Pending);
});

it('approves automatically on an automatic resource', function () {
    $room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);

    $this->actingAs($this->staff)->post('/bookings', bookingPayload($room));

    $booking = Booking::query()->sole();
    expect($booking->status)->toBe(BookingStatus::Approved)->and($booking->approval_method)->toBe('automatic');
});

it('approves automatically only for authorized people on an authorized resource', function () {
    $room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Authorized]);
    $trusted = $this->userWithRole('staff');
    $room->autoApprovers()->attach($trusted->id);

    $this->actingAs($trusted)->post('/bookings', bookingPayload($room, ['start_time' => '09:00', 'end_time' => '10:00']));
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($room, ['start_time' => '11:00', 'end_time' => '12:00']));

    expect(Booking::query()->where('organizer_id', $trusted->id)->value('status'))->toBe(BookingStatus::Approved)
        ->and(Booking::query()->where('organizer_id', $this->staff->id)->value('status'))->toBe(BookingStatus::Pending);
});

it('sends a materially changed approved booking back for approval', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/approve");

    $this->actingAs($this->staff)->put("/bookings/{$booking->id}", bookingPayload($this->room, ['start_time' => '14:00', 'end_time' => '15:00']))->assertRedirect();

    expect($booking->refresh()->status)->toBe(BookingStatus::Pending);
    expect(AuditLog::query()->where('action', 'booking.updated')->where('entity_id', $booking->id)->exists())->toBeTrue();
});

it('keeps an approved booking approved when only the title changes', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/approve");

    $this->actingAs($this->staff)->put("/bookings/{$booking->id}", bookingPayload($this->room, ['title' => 'Renamed review']));

    expect($booking->refresh()->status)->toBe(BookingStatus::Approved)->and($booking->title)->toBe('Renamed review');
});

it('lets the organizer cancel and frees the resource', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/approve");

    $this->actingAs($this->staff)->post("/bookings/{$booking->id}/cancel", ['reason' => 'Postponed'])->assertRedirect();
    expect($booking->refresh()->status)->toBe(BookingStatus::Cancelled);

    // The same slot can now be booked and approved.
    $other = $this->userWithRole('staff');
    $this->actingAs($other)->post('/bookings', bookingPayload($this->room));
    $second = Booking::query()->where('organizer_id', $other->id)->sole();
    $this->actingAs($this->manager)->post("/bookings/{$second->id}/approve");
    expect($second->refresh()->status)->toBe(BookingStatus::Approved);
});

it('requires a reason when a manager cancels someone else\'s booking', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();

    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/cancel", ['reason' => ''])->assertSessionHasErrors('reason');
    expect($booking->refresh()->status)->toBe(BookingStatus::Pending);
});

it('refuses invalid status transitions', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    $this->actingAs($this->staff)->post("/bookings/{$booking->id}/cancel", ['reason' => 'Not needed']);

    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/approve");
    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/complete");

    expect($booking->refresh()->status)->toBe(BookingStatus::Cancelled);
});

it('stops other staff from seeing, changing or cancelling a booking', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    $intruder = $this->userWithRole('staff');

    $this->actingAs($intruder)->get("/bookings/{$booking->id}")->assertForbidden();
    $this->actingAs($intruder)->put("/bookings/{$booking->id}", bookingPayload($this->room, ['title' => 'Hijack']))->assertForbidden();
    $this->actingAs($intruder)->post("/bookings/{$booking->id}/cancel", ['reason' => 'x'])->assertForbidden();
});

it('completes past approved meetings on schedule', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/approve");
    // Move the meeting into the past directly (the form would refuse it).
    DB::table('bookings')->where('id', $booking->id)->update(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2)]);
    DB::table('booking_lines')->where('booking_id', $booking->id)->update([
        'starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2), 'blocked_until' => now()->subHours(2),
    ]);

    $this->artisan('booking:complete-past')->assertSuccessful();

    expect($booking->refresh()->status)->toBe(BookingStatus::Completed);
});

it('keeps status history append-only', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));

    expect(fn () => DB::table('booking_status_history')->update(['reason' => 'tampered']))
        ->toThrow(QueryException::class);
});
