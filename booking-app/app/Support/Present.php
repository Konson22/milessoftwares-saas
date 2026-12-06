<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\Hall;
use App\Models\User;
use App\Services\BookingVisibility;

/**
 * The shapes pages receive. Booking details are filtered here by
 * BookingVisibility, so a page can never show what its viewer may not see.
 */
final class Present
{
    /**
     * @return array<string, mixed>
     */
    public static function booking(Booking $booking, User $viewer): array
    {
        $full = BookingVisibility::canSeeDetails($viewer, $booking);
        $summary = $full || BookingVisibility::canSeeSummary($viewer, $booking);
        $local = Clock::local($booking->starts_at);

        return [
            'id' => $booking->id,
            'reference' => $full ? $booking->reference : null,
            'visibility' => $full ? 'full' : ($summary ? 'summary' : 'occupancy'),
            'title' => $summary ? $booking->title : ($booking->is_confidential ? 'Private meeting' : 'Reserved'),
            'purpose' => $full ? $booking->purpose : null,
            'status' => $booking->status->value,
            'hall' => ['id' => $booking->hall_id, 'name' => $booking->hall->name, 'code' => $booking->hall->code],
            'organizer' => $full ? ['id' => $booking->organizer_id, 'name' => $booking->organizer->name] : null,
            'department' => $summary && $booking->department ? ['id' => $booking->department->id, 'name' => $booking->department->name, 'code' => $booking->department->code] : null,
            'date' => $local?->toDateString(),
            'dateLabel' => Clock::date($booking->starts_at),
            'start' => Clock::time($booking->starts_at),
            'end' => Clock::time($booking->ends_at),
            'startsAt' => Clock::iso($booking->starts_at),
            'endsAt' => Clock::iso($booking->ends_at),
            'participants' => $full ? $booking->participants : null,
            'isConfidential' => $booking->is_confidential,
            'isRecurring' => $booking->series_id !== null,
            'approvalMethod' => $full ? $booking->approval_method : null,
            'createdAt' => $full ? Clock::dateTime($booking->created_at) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function hall(Hall $hall): array
    {
        return [
            'id' => $hall->id,
            'name' => $hall->name,
            'code' => $hall->code,
            'location' => $hall->location,
            'capacity' => $hall->capacity,
            'status' => $hall->status->value,
            'statusLabel' => $hall->status->label(),
            'approvalPolicy' => $hall->approval_policy->value,
            'approvalLabel' => $hall->approval_policy->label(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function user(User $user): array
    {
        $member = $user->member;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $member?->phone,
            'jobTitle' => $member?->job_title,
            'department' => $member?->department ? ['id' => $member->department->id, 'name' => $member->department->name] : null,
        ];
    }
}
