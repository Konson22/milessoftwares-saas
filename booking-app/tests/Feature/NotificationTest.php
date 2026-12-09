<?php

use App\Enums\ApprovalPolicy;
use App\Models\Booking;
use App\Models\Resource;
use App\Notifications\BookingEmail;
use App\Notifications\BookingNotice;
use App\Services\Notifier;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->manager = $this->userWithRole('resource_manager');
    $this->room = resourceManagedBy($this->manager);
    $this->staff = $this->userWithRole('staff');
});

it('tells the organizer and the resource managers about a new request', function () {
    Notification::fake();

    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));

    Notification::assertSentTo($this->staff, BookingNotice::class, fn ($n) => $n->payload['event'] === 'submitted');
    Notification::assertSentTo($this->manager, BookingNotice::class, fn ($n) => $n->payload['event'] === 'approval_request');
    Notification::assertSentTo($this->manager, BookingEmail::class);
});

it('tells the organizer once when their booking is approved', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();
    Notification::fake();

    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/approve");

    Notification::assertSentToTimes($this->staff, BookingNotice::class, 1);
    Notification::assertSentToTimes($this->staff, BookingEmail::class, 1);
    Notification::assertNotSentTo($this->manager, BookingNotice::class);
});

it('queues booking e-mails to run after the transaction commits', function () {
    $email = new BookingEmail(['event' => 'approved', 'title' => 't', 'message' => 'm', 'booking_id' => 1, 'reference' => 'BK', 'url' => null, 'lines' => []]);

    expect($email)->toBeInstanceOf(ShouldQueue::class)
        ->and($email->afterCommit)->toBeTrue();
});

it('notifies nobody when the booking transaction rolls back', function () {
    Notification::fake();

    try {
        DB::transaction(function () {
            app(Notifier::class)->booking('approved', Booking::query()->make([
                'id' => 999, 'title' => 'Ghost', 'organizer_id' => $this->staff->id,
                'created_by' => $this->staff->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
            ]));
            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    Notification::assertNothingSent();
});

it('sends no e-mail when e-mail notifications are switched off', function () {
    Settings::put(['email_notifications' => false]);
    Notification::fake();
    $room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);

    $this->actingAs($this->staff)->post('/bookings', bookingPayload($room));

    Notification::assertSentTo($this->staff, BookingNotice::class);
    Notification::assertNotSentTo($this->staff, BookingEmail::class);
});

it('sends each reminder only once', function () {
    $room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($room));
    $booking = Booking::query()->sole();
    DB::table('bookings')->where('id', $booking->id)->update([
        'starts_at' => now()->addMinutes(50), 'ends_at' => now()->addMinutes(110), 'created_at' => now()->subDays(3),
    ]);
    DB::table('booking_lines')->where('booking_id', $booking->id)->update([
        'starts_at' => now()->addMinutes(50), 'ends_at' => now()->addMinutes(110), 'blocked_until' => now()->addMinutes(110),
    ]);
    Notification::fake();

    $this->artisan('booking:send-reminders')->assertSuccessful();
    $this->artisan('booking:send-reminders')->assertSuccessful();

    Notification::assertSentToTimes($this->staff, BookingNotice::class, 1);
});

it('lists, reads and clears in-app notifications', function () {
    $room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($room));
    $notification = $this->staff->notifications()->first();

    $this->get('/notifications')->assertOk()->assertInertia(fn ($page) => $page->has('notifications.data', $this->staff->notifications()->count()));
    $this->post("/notifications/{$notification->id}/read")->assertRedirect();
    expect($notification->fresh()->read_at)->not->toBeNull();

    $this->post('/notifications/read-all')->assertRedirect();
    expect($this->staff->unreadNotifications()->count())->toBe(0);
});
