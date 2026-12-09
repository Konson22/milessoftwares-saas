<?php

namespace App\Enums;

/**
 * How many bookings a resource takes at once. Exclusive: one (the database
 * refuses overlaps). Pooled: `quantity` identical units, counted under the
 * resource row lock.
 */
enum CapacityMode: string
{
    case Exclusive = 'exclusive';
    case Pooled = 'pooled';

    public function label(): string
    {
        return match ($this) {
            self::Exclusive => 'One booking at a time',
            self::Pooled => 'Several identical units',
        };
    }
}
