<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see what of a booking. Meeting details can be confidential, so
 * three levels apply everywhere a booking is shown (pages, calendar feed,
 * search, reports, conflict messages):
 *  - full: organizer, creator, managers of any resource it books, people
 *    who see all bookings;
 *  - summary: title and department of a non-confidential meeting, when
 *    Settings lets staff see titles;
 *  - occupancy: only that the resources are reserved, and when.
 */
final class BookingVisibility
{
    public static function canSeeDetails(User $user, Booking $booking): bool
    {
        return $booking->organizer_id === $user->id
            || $booking->created_by === $user->id
            || $user->hasPermission('bookings.view_all')
            || $user->hasPermission('bookings.manage_all')
            || $user->hasPermission('approvals.manage_all')
            || self::managesAny($user, $booking);
    }

    public static function canSeeSummary(User $user, Booking $booking): bool
    {
        return self::canSeeDetails($user, $booking)
            || (! $booking->is_confidential && (bool) Settings::get('show_titles_to_staff'));
    }

    /**
     * Bookings a person may list in full ("All bookings", search, reports).
     *
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    public static function scopeDetailed(Builder $query, User $user): Builder
    {
        if (self::seesAll($user)) {
            return $query;
        }

        $resources = $user->managedResourceIds();

        return $query->where(function (Builder $q) use ($user, $resources) {
            $q->where('organizer_id', $user->id)->orWhere('created_by', $user->id);
            if ($resources !== []) {
                $q->orWhereHas('lines', fn (Builder $l) => $l->whereIn('resource_id', $resources));
            }
        });
    }

    /** Sees every booking of the workspace in full. */
    public static function seesAll(User $user): bool
    {
        return $user->hasPermission('bookings.view_all')
            || $user->hasPermission('bookings.manage_all')
            || $user->hasPermission('approvals.manage_all');
    }

    /**
     * Bookings a person may see on the calendar: every booking that holds
     * its resources (as occupancy at least), and the others only when they see
     * them in full. Done in SQL so a row limit never hides visible events.
     *
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    public static function scopeCalendar(Builder $query, User $user): Builder
    {
        if (self::seesAll($user)) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereIn('status', [BookingStatus::Approved->value, BookingStatus::Completed->value])
            ->orWhere(fn (Builder $d) => self::scopeDetailed($d, $user)));
    }

    /**
     * Whether "All bookings" is a page this person has: they see more than
     * their own.
     */
    public static function seesOthers(User $user): bool
    {
        return self::seesAll($user) || $user->managedResourceIds() !== [];
    }

    /** Runs at least one of the resources the booking takes. */
    public static function managesAny(User $user, Booking $booking): bool
    {
        $managed = $user->managedResourceIds();
        if ($managed === []) {
            return false;
        }

        $ids = $booking->relationLoaded('lines')
            ? $booking->lines->pluck('resource_id')->all()
            : $booking->lines()->pluck('resource_id')->all();

        return array_intersect(array_map('intval', $ids), $managed) !== [];
    }
}
