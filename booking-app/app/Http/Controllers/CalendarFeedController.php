<?php

namespace App\Http\Controllers;

use App\Models\CalendarFeed;
use App\Models\Resource;
use App\Models\User;
use App\Services\BookingCalendar;
use App\Support\Audit;
use App\Support\People;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Calendar subscriptions (ADR-0043). A person makes a secret link for their
 * own bookings, or for a resource they may see on the calendar, and pastes
 * it into Google Calendar ("From URL"), Outlook or Apple Calendar.
 *
 * The link opens without signing in (calendar apps cannot), so each fetch
 * checks again that its owner still uses Booking here, and shows every
 * event only as that person may see it.
 */
class CalendarFeedController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $v = $request->validate([
            'resource_id' => ['nullable', 'integer', Tenant::exists('resources')],
        ]);
        $resourceId = isset($v['resource_id']) ? (int) $v['resource_id'] : null;
        abort_if($resourceId !== null && ! $user->hasPermission('calendar.view'), 403);

        $feed = CalendarFeed::query()->where('user_id', $user->id)->where('resource_id', $resourceId)->first();
        if ($feed === null) {
            $feed = CalendarFeed::issue($user, $resourceId);
            Audit::record('calendar_feed.created', $feed, null, ['resource_id' => $resourceId], $this->describe($feed));
        }

        return back()->with('success', 'Calendar link ready: copy it into your calendar app.');
    }

    /** A new secret, for a link that was shared by mistake. */
    public function reset(Request $request, CalendarFeed $feed): RedirectResponse
    {
        abort_unless($feed->user_id === $this->user($request)->id, 403);
        $feed->rotate();
        Audit::record('calendar_feed.reset', $feed, null, null, $this->describe($feed));

        return back()->with('success', 'New link made. The old one no longer works: subscribe again with the new link.');
    }

    public function destroy(Request $request, CalendarFeed $feed): RedirectResponse
    {
        abort_unless($feed->user_id === $this->user($request)->id, 403);
        Audit::record('calendar_feed.removed', $feed, null, null, $this->describe($feed));
        $feed->delete();

        return back()->with('success', 'Calendar link removed. Calendars subscribed to it stop updating.');
    }

    /** The feed itself, fetched by calendar apps. */
    public function show(string $token, BookingCalendar $calendar): Response
    {
        $feed = CalendarFeed::query()->with('user', 'resource')->where('token_hash', CalendarFeed::hash($token))->first();
        // Nothing tells a stranger whether a link ever existed.
        abort_if($feed === null || ! People::canUseBooking($feed->user), 404);
        abort_if($feed->resource_id !== null && (! $feed->user->hasPermission('calendar.view') || $feed->resource === null), 404);

        if ($feed->last_used_at === null || $feed->last_used_at->lt(now()->subMinutes(15))) {
            $feed->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return response($calendar->feed($feed), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="booking.ics"',
            'Cache-Control' => 'private, max-age=300',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    private function describe(CalendarFeed $feed): string
    {
        return $feed->resource_id === null
            ? 'My bookings'
            : (string) (Resource::query()->whereKey($feed->resource_id)->value('name') ?? 'Resource');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
