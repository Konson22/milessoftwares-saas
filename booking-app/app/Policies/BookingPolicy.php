<?php

namespace App\Policies;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingVisibility;
use App\Support\Settings;
use Illuminate\Auth\Access\Response;

/**
 * Who may do what with a booking. Checked on every route (and again in
 * the service for status rules), so hidden buttons are never the only
 * guard.
 */
class BookingPolicy
{
    public function view(User $user, Booking $booking): bool
    {
        return BookingVisibility::canSeeDetails($user, $booking);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('bookings.create');
    }

    /** Runs the bookings of this hall: approvals or full booking control. */
    private function runs(User $user, Booking $booking): bool
    {
        return $user->hasPermission('bookings.manage_all')
            || $user->hasPermission('approvals.manage_all')
            || ($user->hasPermission('approvals.manage') && $user->manages($booking->hall_id));
    }

    private function owns(User $user, Booking $booking): bool
    {
        return $booking->organizer_id === $user->id || $booking->created_by === $user->id;
    }

    public function update(User $user, Booking $booking): Response
    {
        if (! $booking->status->isOpen()) {
            return Response::deny('Only pending or approved bookings can be modified.');
        }
        if ($booking->starts_at->isPast()) {
            return Response::deny('A meeting that has started can no longer be modified.');
        }
        if ($this->runs($user, $booking)) {
            return Response::allow();
        }
        if (! $this->owns($user, $booking) || ! $user->hasPermission('bookings.create')) {
            return Response::deny('You can only modify your own bookings.');
        }

        $notice = (int) Settings::get('modification_notice_minutes');
        if ($booking->starts_at->lessThan(now()->addMinutes($notice))) {
            return Response::deny("Bookings can be modified until {$notice} minutes before they start.");
        }

        return Response::allow();
    }

    public function cancel(User $user, Booking $booking): Response
    {
        if (! $booking->status->canBecome(BookingStatus::Cancelled)) {
            return Response::deny('This booking can no longer be cancelled.');
        }
        if ($booking->ends_at->isPast()) {
            return Response::deny('This meeting is over; mark it completed instead.');
        }
        if ($this->runs($user, $booking)) {
            return Response::allow();
        }
        if (! $this->owns($user, $booking)) {
            return Response::deny('You can only cancel your own bookings.');
        }

        $notice = (int) Settings::get('cancellation_notice_minutes');
        if ($notice > 0 && $booking->starts_at->lessThan(now()->addMinutes($notice))) {
            return Response::deny("Bookings can be cancelled until {$notice} minutes before they start. Ask a hall manager.");
        }

        return Response::allow();
    }

    /** Cancelling someone else's booking needs a reason. */
    public function cancelsForOthers(User $user, Booking $booking): bool
    {
        return ! $this->owns($user, $booking);
    }

    public function decide(User $user, Booking $booking): Response
    {
        if ($booking->status !== BookingStatus::Pending) {
            return Response::deny('Only pending requests can be approved or rejected.');
        }

        return $user->hasPermission('approvals.manage_all')
            || ($user->hasPermission('approvals.manage') && $user->manages($booking->hall_id))
            ? Response::allow()
            : Response::deny('You do not approve requests for this hall.');
    }

    public function complete(User $user, Booking $booking): Response
    {
        if ($booking->status !== BookingStatus::Approved) {
            return Response::deny('Only approved meetings can be marked completed.');
        }
        if ($booking->starts_at->isFuture()) {
            return Response::deny('The meeting has not started yet.');
        }

        return $this->runs($user, $booking) || $this->owns($user, $booking)
            ? Response::allow()
            : Response::deny('You cannot complete this booking.');
    }
}
