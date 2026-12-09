<?php

use App\Enums\ApprovalPolicy;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\CalendarFeed;
use App\Models\Resource;
use App\Notifications\BookingEmail;
use App\Support\Ics;
use App\Support\Settings;
use Illuminate\Support\Facades\Notification;

/*
 * ADR-0043: calendar invites in booking e-mails, and the subscription
 * links Google Calendar, Outlook and Apple Calendar fetch without signing in.
 */

beforeEach(function () {
    $this->manager = $this->userWithRole('resource_manager');
    $this->room = resourceManagedBy($this->manager, ['location' => 'Block A, ground floor']);
    $this->staff = $this->userWithRole('staff');
});

/** Fetches a feed the way a calendar app does: no session, no user. */
function fetchFeed(string $token)
{
    app('auth')->forgetGuards();

    return test()->get("/feeds/{$token}.ics");
}

it('makes one link per person and lists it on their profile', function () {
    $this->actingAs($this->staff)->post('/calendar-feeds')->assertSessionHasNoErrors();
    $this->post('/calendar-feeds')->assertSessionHasNoErrors();

    $feed = CalendarFeed::query()->sole();
    expect($feed->user_id)->toBe($this->staff->id)
        ->and($feed->resource_id)->toBeNull()
        ->and($feed->token_hash)->toBe(hash('sha256', $feed->token))
        ->and(AuditLog::query()->where('action', 'calendar_feed.created')->count())->toBe(1);

    $this->get('/profile')->assertOk()->assertInertia(fn ($page) => $page->has('feeds', 1)
        ->where('feeds.0.url', fn ($url) => str_ends_with($url, "/feeds/{$feed->token}.ics")));
});

it('serves the person\'s own bookings, pending ones as tentative', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room, ['title' => 'Budget review', 'start_time' => '09:00', 'end_time' => '10:00']));
    $this->post('/bookings', bookingPayload($this->room, ['title' => 'Team retreat', 'start_time' => '11:00', 'end_time' => '12:00']));
    $first = Booking::query()->where('title', 'Budget review')->sole();
    $this->actingAs($this->manager)->post("/bookings/{$first->id}/approve");
    $feed = CalendarFeed::issue($this->staff, null);

    $ics = fetchFeed($feed->token)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')->getContent();

    expect($ics)->toStartWith("BEGIN:VCALENDAR\r\n")
        ->toContain('SUMMARY:Budget review')
        ->toContain('SUMMARY:Pending: Team retreat')
        ->toContain('STATUS:TENTATIVE')
        ->toContain('LOCATION:Block A\, ground floor')
        ->toContain('UID:booking-'.$first->id.'-')
        ->and(substr_count($ics, 'BEGIN:VEVENT'))->toBe(2)
        ->and($feed->refresh()->last_used_at)->not->toBeNull();
});

it('shows a resource feed as its owner may see it: confirmed only, hidden titles, blocks', function () {
    Settings::put(['show_titles_to_staff' => false]);
    $auto = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);
    $other = $this->userWithRole('staff');
    $this->actingAs($other)->post('/bookings', bookingPayload($auto, ['title' => 'Secret strategy']))->assertSessionHasNoErrors();
    $admin = $this->userWithRole('administrator');
    $date = futureDate(8);
    $this->actingAs($admin)->post("/resources/{$auto->id}/blocks", [
        'reason' => 'maintenance', 'title' => 'Painting', 'start_date' => $date, 'start_time' => '08:00', 'end_date' => $date, 'end_time' => '12:00',
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->staff)->post('/calendar-feeds', ['resource_id' => $auto->id])->assertSessionHasNoErrors();
    $feed = CalendarFeed::query()->where('resource_id', $auto->id)->sole();
    $ics = fetchFeed($feed->token)->assertOk()->getContent();

    expect($ics)->not->toContain('Secret strategy')
        ->toContain('SUMMARY:Reserved')
        ->toContain('SUMMARY:Unavailable: Maintenance – Painting')
        ->not->toContain('Reference:');
});

it('refuses unknown links, and links of people who lost access', function () {
    $feed = CalendarFeed::issue($this->staff, null);

    fetchFeed(str_repeat('a', 48))->assertNotFound();
    fetchFeed($feed->token)->assertOk();

    $this->revokeAccess($this->staff);
    fetchFeed($feed->token)->assertNotFound();
});

it('stops the old link when a new one is made, and lets only the owner manage it', function () {
    $feed = CalendarFeed::issue($this->staff, null);
    $old = $feed->token;

    $this->actingAs($this->userWithRole('staff'))->post("/calendar-feeds/{$feed->id}/reset")->assertForbidden();
    $this->actingAs($this->staff)->post("/calendar-feeds/{$feed->id}/reset")->assertSessionHasNoErrors();
    $new = $feed->refresh()->token;

    expect($new)->not->toBe($old);
    fetchFeed($old)->assertNotFound();
    fetchFeed($new)->assertOk();

    $this->actingAs($this->staff)->delete("/calendar-feeds/{$feed->id}")->assertSessionHasNoErrors();
    expect(CalendarFeed::query()->count())->toBe(0);
});

it('keeps resource feeds from people who may not see the calendar', function () {
    $guest = $this->userWithPermissions(['bookings.create']);

    $this->actingAs($guest)->post('/calendar-feeds', ['resource_id' => $this->room->id])->assertForbidden();
});

it('attaches a calendar invite to the organizer\'s e-mail, and withdraws it on cancellation', function () {
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room));
    $booking = Booking::query()->sole();

    Notification::fake();
    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/approve");
    Notification::assertSentTo($this->staff, BookingEmail::class, fn (BookingEmail $n) => str_contains((string) ($n->payload['ics'] ?? ''), 'METHOD:PUBLISH')
        && str_contains($n->payload['ics'], 'UID:booking-'.$booking->id.'-'));
    $published = (new BookingEmail(Notification::sent($this->staff, BookingEmail::class)->first()->payload))->toMail($this->staff);
    expect($published->rawAttachments)->toHaveCount(1)
        ->and($published->rawAttachments[0]['options']['mime'])->toContain('method=PUBLISH');

    // Cancelled by the manager: the organizer's calendar loses the event.
    Notification::fake();
    $this->actingAs($this->manager)->post("/bookings/{$booking->id}/cancel", ['reason' => 'Room needed for the board'])->assertSessionHasNoErrors();
    Notification::assertSentTo($this->staff, BookingEmail::class, fn (BookingEmail $n) => str_contains((string) ($n->payload['ics'] ?? ''), 'METHOD:CANCEL')
        && str_contains($n->payload['ics'], 'STATUS:CANCELLED'));
});

it('writes valid iCalendar text: escaped and folded at 75 octets', function () {
    $ics = Ics::calendar('Test', [[
        'uid' => 'x@test', 'start' => now(), 'end' => now()->addHour(),
        'summary' => 'Café; planning, review '.str_repeat('é', 60),
    ]]);

    foreach (explode("\r\n", $ics) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75);
    }
    expect($ics)->toContain('SUMMARY:Café\; planning\, review')
        ->and(mb_check_encoding($ics, 'UTF-8'))->toBeTrue();
});
