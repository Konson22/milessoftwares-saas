<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\CalendarFeed;
use App\Models\ResourceBlock;
use App\Models\User;
use App\Support\Ics;
use App\Support\Present;
use App\Support\Settings;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Bookings as calendar events (ADR-0043): the invite attached to an
 * e-mail, and the feeds calendar apps subscribe to. Every event is shown
 * as its reader may see it (BookingVisibility, through Present::booking).
 */
final class BookingCalendar
{
    /** How far back and ahead a feed reaches. */
    public const PAST_DAYS = 30;

    public const AHEAD_DAYS = 365;

    /** A feed never lists more than this many events. */
    public const LIMIT = 2000;

    /**
     * The invite for one booking, as its organizer sees it: published while
     * it holds, cancelled once it no longer does.
     */
    public function invite(Booking $booking, User $reader, bool $cancel): string
    {
        $event = $this->event($booking, $reader);
        if ($cancel) {
            $event['status'] = 'CANCELLED';
        }

        return Ics::calendar($this->organization().' bookings', [$event], $cancel ? 'CANCEL' : 'PUBLISH');
    }

    /** The calendar a feed serves, for its owner. */
    public function feed(CalendarFeed $feed): string
    {
        $user = $feed->user;
        $from = now()->subDays(self::PAST_DAYS);
        $to = now()->addDays(self::AHEAD_DAYS);

        if ($feed->resource_id === null) {
            $bookings = Booking::query()->with('lines.resource.type', 'organizer', 'department')
                ->where(fn (Builder $q) => $q->where('organizer_id', $user->id)->orWhere('created_by', $user->id))
                ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Approved->value, BookingStatus::Completed->value])
                ->where('ends_at', '>', $from)->where('starts_at', '<', $to)
                ->orderBy('starts_at')->limit(self::LIMIT)->get();
            $events = $bookings->map(fn (Booking $b) => $this->event($b, $user))->all();

            return Ics::calendar('My bookings · '.$this->organization(), array_values($events));
        }

        $resource = $feed->resource;
        abort_if($resource === null, 404);
        // Confirmed occupancy only: pending requests are not reservations.
        $bookings = Booking::query()->with('lines.resource.type', 'organizer', 'department')
            ->forResources([$resource->id])
            ->whereIn('status', [BookingStatus::Approved->value, BookingStatus::Completed->value])
            ->where('ends_at', '>', $from)->where('starts_at', '<', $to)
            ->orderBy('starts_at')->limit(self::LIMIT)->get();
        $events = $bookings->map(fn (Booking $b) => $this->event($b, $user, $resource->isPooled() ? $resource->id : null))->all();

        $blocks = ResourceBlock::query()->active()->where('resource_id', $resource->id)
            ->where('ends_at', '>', $from)->where('starts_at', '<', $to)->orderBy('starts_at')->get();
        foreach ($blocks as $block) {
            $units = $resource->isPooled() ? $block->unitsOf($resource) : null;
            $events[] = [
                'uid' => $this->uid('block', $block->id),
                'start' => $block->starts_at,
                'end' => $block->ends_at,
                'summary' => 'Unavailable: '.$block->reason->label().' – '.$block->title.($units !== null && $units < $resource->quantity ? " ({$units} of {$resource->quantity})" : ''),
                'description' => $block->notes,
                'url' => route('resources.show', $resource),
                'sequence' => $this->sequence($block->created_at, $block->updated_at),
            ];
        }

        return Ics::calendar($resource->name.' · '.$this->organization(), array_values($events));
    }

    /**
     * @return array{uid: string, start: \DateTimeInterface, end: \DateTimeInterface, summary: string, description: string|null, location: string|null, url: string|null, status: string, sequence: int}
     */
    private function event(Booking $booking, User $reader, ?int $unitsOf = null): array
    {
        $shown = Present::booking($booking, $reader);
        $full = $shown['visibility'] === 'full';
        $pending = $booking->status === BookingStatus::Pending;

        $summary = ($pending ? 'Pending: ' : '').$shown['title'];
        if ($unitsOf !== null) {
            $line = $booking->lines->firstWhere('resource_id', $unitsOf);
            $summary .= $line instanceof BookingLine ? " ({$line->quantity}×)" : '';
        }

        $description = array_filter([
            $full ? 'Reference: '.$booking->reference : null,
            'Booked: '.$booking->describeResources(),
            $full ? 'Organizer: '.$booking->organizer->name : null,
            $full && $booking->purpose ? $booking->purpose : null,
            $pending ? 'Waiting for approval: nothing is reserved yet.' : null,
        ]);
        $locations = $booking->lines->map(fn (BookingLine $l) => $l->resource->location)->filter()->unique()->implode('; ');

        return [
            'uid' => $this->uid('booking', $booking->id),
            'start' => $booking->starts_at,
            'end' => $booking->ends_at,
            'summary' => $summary,
            'description' => implode("\n", $description),
            'location' => $locations !== '' ? $locations : null,
            'url' => $full ? route('bookings.show', $booking) : null,
            'status' => $pending ? 'TENTATIVE' : 'CONFIRMED',
            'sequence' => $this->sequence($booking->created_at, $booking->updated_at),
        ];
    }

    /** Stable across invites and feeds, so calendar apps update one event. */
    private function uid(string $kind, int $id): string
    {
        return $kind.'-'.$id.'-'.Tenant::id().'@booking.milessoftwares.com';
    }

    /** Grows with every change, so a later invite replaces an earlier one. */
    private function sequence(?\DateTimeInterface $created, ?\DateTimeInterface $updated): int
    {
        if ($created === null || $updated === null) {
            return 0;
        }

        return max(0, $updated->getTimestamp() - $created->getTimestamp());
    }

    private function organization(): string
    {
        return (string) Settings::get('organization_name');
    }
}
