<?php

namespace App\Enums;

/**
 * Each line of a booking is decided by the people who run its resource.
 * The booking is approved once no line is pending; rejecting any line
 * rejects the booking.
 */
enum LineApproval: string
{
    case NotRequired = 'not_required';
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::NotRequired => 'Approved automatically',
            self::Pending => 'Waiting for approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}
