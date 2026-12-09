<?php

namespace App\Enums;

/**
 * How opening hours apply to a booking of the resource.
 *  - within_hours: the whole booking inside one day's opening hours (rooms);
 *  - pickup_return: the start and the end each fall within opening hours,
 *    possibly days apart (vehicles, equipment on loan);
 *  - always: available around the clock, hours are ignored.
 */
enum HoursMode: string
{
    case WithinHours = 'within_hours';
    case PickupReturn = 'pickup_return';
    case Always = 'always';

    public function label(): string
    {
        return match ($this) {
            self::WithinHours => 'Within opening hours, same day',
            self::PickupReturn => 'Pick up and return during opening hours',
            self::Always => 'Any time (no opening hours)',
        };
    }
}
