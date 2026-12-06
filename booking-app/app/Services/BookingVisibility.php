<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see what of a booking. Meeting details can be confidential, so
 * three levels apply everywhere a booking is shown (pages, calendar feed,
 * search, reports, conflict messages):
 *  - full: organizer, creator, hall managers, people who see all bookings;
 *  - summary: title and department of a non-confidential meeting, when
 *    Settings lets staff see titles;
 *  - occupancy: only that the hall is reserved, and when.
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
            || $user->manages($booking->hall_id);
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
        if ($user->hasPermission('bookings.view_all') || $user->hasPermission('bookings.manage_all') || $user->hasPermission('approvals.manage_all')) {
            return $query;
        }

        $halls = $user->managedHallIds();

        return $query->where(function (Builder $q) use ($user, $halls) {
            $q->where('organizer_id', $user->id)->orWhere('created_by', $user->id);
            if ($halls !== []) {
                $q->orWhereIn('hall_id', $halls);
            }
        });
    }

    /**
     * Whether "All bookings" is a page this person has: they see more than
     * their own.
     */
    public static function seesOthers(User $user): bool
    {
        return $user->hasPermission('bookings.view_all')
            || $user->hasPermission('bookings.manage_all')
            || $user->hasPermission('approvals.manage_all')
            || $user->managedHallIds() !== [];
    }
}
