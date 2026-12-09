<?php

use App\Enums\ApprovalPolicy;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Resource;
use App\Notifications\BookingNotice;
use App\Support\Settings;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Fixes from the 2026-12-08 review: alternatives in the organization's
 * time zone and of the same type, series-wide changes checked
 * per occurrence, the live check matching the save, pending rivals hidden
 * from staff, and the calendar limit counting only visible events.
 */

beforeEach(function () {
    $this->room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);
    $this->staff = $this->userWithRole('staff');
    $this->actingAs($this->staff);
});

it('suggests the free slots nearest the time asked for, in local time', function () {
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '10:00', 'end_time' => '11:00']))->assertSessionHasNoErrors();

    $alternatives = $this->postJson('/bookings/check', bookingPayload($this->room, ['start_time' => '10:00', 'end_time' => '11:00']))
        ->assertOk()->json('alternatives');

    // 09:00 and 11:00 are an hour away; 08:00 (what a UTC reading of
    // Juba wall-clock times ranked first) is two.
    $sameResource = collect($alternatives)->where('resource_id', $this->room->id)->pluck('start')->take(2)->sort()->values()->all();
    expect($sameResource)->toBe(['09:00', '11:00']);
});

it('suggests only other resources of the same type', function () {
    $sameType = Resource::factory()->create(['resource_type_id' => $this->room->resource_type_id, 'approval_policy' => ApprovalPolicy::Automatic]);
    $otherType = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);

    $this->post('/bookings', bookingPayload($this->room))->assertSessionHasNoErrors();

    $suggested = collect($this->postJson('/bookings/check', bookingPayload($this->room))
        ->assertOk()->json('alternatives'))->pluck('resource_id');

    expect($suggested)->toContain($sameType->id)->not->toContain($otherType->id);
});

it('refuses a series-wide change that reaches an occurrence inside the notice window', function () {
    $start = futureDate();
    $weekday = CarbonImmutable::parse($start)->isoWeekday();
    $this->post('/bookings', bookingPayload($this->room, weekly($start, $weekday, 3)))->assertSessionHasNoErrors();
    $occurrences = Booking::query()->orderBy('starts_at')->get();

    // The first occurrence starts in 30 minutes: inside the 60-minute
    // modification notice, so the organizer may no longer change it.
    $this->travelTo($occurrences[0]->starts_at->subMinutes(30));

    $this->put("/bookings/{$occurrences[2]->id}", bookingPayload($this->room, [
        'start_date' => $occurrences[2]->starts_at->setTimezone('Africa/Juba')->toDateString(),
        'title' => 'Renamed', 'scope' => 'all',
    ]))->assertSessionHasErrors('booking');
    expect(Booking::query()->where('title', 'Renamed')->count())->toBe(0);

    // From a later occurrence onwards is still allowed.
    $this->put("/bookings/{$occurrences[1]->id}", bookingPayload($this->room, [
        'start_date' => $occurrences[1]->starts_at->setTimezone('Africa/Juba')->toDateString(),
        'title' => 'Renamed', 'scope' => 'future',
    ]))->assertSessionHasNoErrors();
    expect(Booking::query()->where('title', 'Renamed')->count())->toBe(2);
});

it('refuses a series-wide cancellation that reaches an occurrence inside the notice window', function () {
    Settings::put(['cancellation_notice_minutes' => 120]);
    $start = futureDate();
    $weekday = CarbonImmutable::parse($start)->isoWeekday();
    $this->post('/bookings', bookingPayload($this->room, weekly($start, $weekday, 3)))->assertSessionHasNoErrors();
    $occurrences = Booking::query()->orderBy('starts_at')->get();

    $this->travelTo($occurrences[0]->starts_at->subMinutes(60));

    $this->post("/bookings/{$occurrences[2]->id}/cancel", ['scope' => 'all'])->assertSessionHasErrors('booking');
    expect(Booking::query()->where('status', BookingStatus::Cancelled->value)->count())->toBe(0);

    $this->post("/bookings/{$occurrences[1]->id}/cancel", ['scope' => 'future'])->assertSessionHasNoErrors();
    expect(Booking::query()->where('status', BookingStatus::Cancelled->value)->count())->toBe(2);
});

it('applies the notice limits in the live check when only the resource changes', function () {
    $other = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);
    $this->post('/bookings', bookingPayload($this->room, ['start_date' => futureDate(10)]))->assertSessionHasNoErrors();
    $booking = Booking::query()->sole();
    Settings::put(['max_advance_days' => 3]);

    // Same time, new resource: the save refuses it, so the preview must too.
    $this->postJson('/bookings/check', bookingPayload($other, ['start_date' => futureDate(10), 'booking_id' => $booking->id]))
        ->assertOk()->assertJsonPath('ok', false)->assertJsonPath('problems.0.code', 'advance');
    $this->put("/bookings/{$booking->id}", bookingPayload($other, ['start_date' => futureDate(10)]))->assertSessionHasErrors('booking');

    // Same time, same resource (a title change) is not held to the limits.
    $this->postJson('/bookings/check', bookingPayload($this->room, ['start_date' => futureDate(10), 'title' => 'New title', 'booking_id' => $booking->id]))
        ->assertOk()->assertJsonPath('ok', true);
});

it('shows competing pending requests only to those who decide between them', function () {
    $manager = $this->userWithRole('resource_manager');
    $manual = resourceManagedBy($manager);
    $rival = $this->userWithRole('staff');

    $this->post('/bookings', bookingPayload($manual))->assertSessionHasNoErrors();
    $this->actingAs($rival)->post('/bookings', bookingPayload($manual))->assertSessionHasNoErrors();
    $mine = Booking::query()->where('organizer_id', $this->staff->id)->sole();

    $this->actingAs($this->staff)->get("/bookings/{$mine->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->has('competing', 0));
    $this->actingAs($manager)->get("/bookings/{$mine->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->has('competing', 1));
});

it('never lets hidden bookings push visible ones out of the calendar feed', function () {
    $other = $this->userWithRole('staff');
    $date = futureDate();
    $at = CarbonImmutable::parse($date.' 08:00', 'Africa/Juba')->utc();

    // 1,500 pending requests by someone else: not shown to this viewer.
    $rows = [];
    for ($i = 0; $i < 1500; $i++) {
        $rows[] = [
            'organization_id' => Tenant::id(), 'reference' => 'BK-HIDDEN-'.$i,
            'organizer_id' => $other->id, 'created_by' => $other->id, 'title' => 'Hidden '.$i,
            'starts_at' => $at, 'ends_at' => $at->addHour(),
            'participants' => 2, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('bookings')->insert($chunk);
    }
    DB::statement(<<<'SQL'
        INSERT INTO booking_lines (organization_id, booking_id, resource_id, quantity, exclusive, starts_at, ends_at, blocked_until, approval, created_at, updated_at)
        SELECT organization_id, id, ?, 1, true, starts_at, ends_at, ends_at, 'pending', now(), now() FROM bookings WHERE reference LIKE 'BK-HIDDEN-%'
    SQL, [$this->room->id]);

    $this->post('/bookings', bookingPayload($this->room, ['start_date' => $date, 'start_time' => '15:00', 'end_time' => '16:00', 'title' => 'Visible']))
        ->assertSessionHasNoErrors();

    $titles = collect($this->getJson('/calendar/events?start='.$date.'T00:00:00Z&end='.futureDate(14).'T00:00:00Z')->assertOk()->json())
        ->pluck('title');

    expect($titles)->toContain('Visible')->and($titles->filter(fn ($t) => str_starts_with($t, 'Hidden'))->count())->toBe(0);
});

/*
 * Lower-priority points from the same review: expiry of undecided
 * requests, per-workspace references, the buffer setting applied to
 * existing bookings, notice to displaced requests, literal search.
 */

it('expires pending requests nobody decided before their start time', function () {
    $manager = $this->userWithRole('resource_manager');
    $manual = resourceManagedBy($manager);
    $this->post('/bookings', bookingPayload($manual))->assertSessionHasNoErrors();
    $booking = Booking::query()->sole();

    $this->artisan('booking:expire-pending')->assertSuccessful();
    expect($booking->refresh()->status)->toBe(BookingStatus::Pending);

    Notification::fake();
    $this->travelTo($booking->starts_at->addMinute());
    $this->artisan('booking:expire-pending')->assertSuccessful();

    expect($booking->refresh()->status)->toBe(BookingStatus::Expired)
        ->and($booking->history()->get()->last()->to_status)->toBe(BookingStatus::Expired);
    Notification::assertSentTo($this->staff, BookingNotice::class, fn ($n) => $n->payload['event'] === 'expired');

    $this->get('/my-bookings?tab=expired')->assertOk()->assertInertia(fn ($page) => $page->where('counts.expired', 1)->has('bookings.data', 1));
    $this->actingAs($manager)->get('/approvals')->assertOk()->assertInertia(fn ($page) => $page->where('counts.expired', 1));
});

it('numbers references per workspace and per year, without gaps', function () {
    $year = CarbonImmutable::parse(futureDate())->format('Y');
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:00', 'end_time' => '10:00']))->assertSessionHasNoErrors();
    // Refused: does not use up a number.
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:30', 'end_time' => '10:30']))->assertSessionHasErrors('booking');
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '11:00', 'end_time' => '12:00']))->assertSessionHasNoErrors();

    expect(Booking::query()->orderBy('id')->pluck('reference')->all())->toBe(["BK-{$year}-00001", "BK-{$year}-00002"]);

    // Another workspace starts at 1 too.
    $otherOrg = (string) Str::uuid();
    DB::table('reference_counters')->insert(['organization_id' => $otherOrg, 'kind' => 'BK', 'year' => (int) $year, 'last' => 41]);
    expect(DB::table('reference_counters')->where('organization_id', Tenant::id())->value('last'))->toBe(2);
});

it('applies a new buffer to upcoming bookings', function () {
    $admin = $this->userWithRole('administrator');
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:00', 'end_time' => '10:00']))->assertSessionHasNoErrors();
    $booking = Booking::query()->sole();

    $this->actingAs($admin)->put('/settings/booking', array_merge(Settings::all(), ['buffer_minutes' => 30]))->assertSessionHasNoErrors();

    expect($booking->lines()->sole()->blocked_until->equalTo($booking->ends_at->addMinutes(30)))->toBeTrue();
    // The longer buffer now holds the room: 10:15 is taken.
    $this->actingAs($this->staff)->post('/bookings', bookingPayload($this->room, ['start_time' => '10:15', 'end_time' => '11:00']))->assertSessionHasErrors('booking');
});

it('refuses a longer buffer that would make approved bookings collide', function () {
    $admin = $this->userWithRole('administrator');
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '09:00', 'end_time' => '10:00']))->assertSessionHasNoErrors();
    $this->post('/bookings', bookingPayload($this->room, ['start_time' => '10:00', 'end_time' => '11:00']))->assertSessionHasNoErrors();

    $this->actingAs($admin)->put('/settings/booking', array_merge(Settings::all(), ['buffer_minutes' => 15]))->assertSessionHasErrors('buffer_minutes');

    expect(Settings::get('buffer_minutes'))->toBe(0)
        ->and(BookingLine::query()->get()->every(fn (BookingLine $l) => $l->blocked_until->equalTo($l->ends_at)))->toBeTrue();
});

it('tells competing requesters when their slot is given to another booking', function () {
    $manager = $this->userWithRole('resource_manager');
    $manual = resourceManagedBy($manager);
    $rival = $this->userWithRole('staff');
    $this->post('/bookings', bookingPayload($manual))->assertSessionHasNoErrors();
    $this->actingAs($rival)->post('/bookings', bookingPayload($manual, ['title' => 'Secret board meeting']))->assertSessionHasNoErrors();
    $mine = Booking::query()->where('organizer_id', $this->staff->id)->sole();

    Notification::fake();
    $this->actingAs($manager)->post("/bookings/{$mine->id}/approve")->assertSessionHasNoErrors();

    Notification::assertSentTo($rival, BookingNotice::class, fn ($n) => $n->payload['event'] === 'slot_taken'
        && ! str_contains($n->payload['message'], 'Programme review'));
    Notification::assertNotSentTo($this->staff, BookingNotice::class, fn ($n) => $n->payload['event'] === 'slot_taken');
});

it('matches search terms literally', function () {
    $this->post('/bookings', bookingPayload($this->room, ['title' => 'Budget review']))->assertSessionHasNoErrors();

    $this->get('/my-bookings?tab=upcoming&q='.urlencode('%'))->assertOk()->assertInertia(fn ($page) => $page->has('bookings.data', 0));
    $this->get('/my-bookings?tab=upcoming&q=Budget')->assertOk()->assertInertia(fn ($page) => $page->has('bookings.data', 1));
});

it('switches on notification events added after settings were saved', function () {
    Settings::put(['notification_events' => ['approved' => false]]);

    expect(Settings::eventEnabled('approved'))->toBeFalse()
        ->and(Settings::get('notification_events')['slot_taken'])->toBeTrue();
});
