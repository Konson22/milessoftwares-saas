<?php

namespace App\Enums;

/**
 * Administrative status set by managers. Whether a hall is free or occupied
 * right now is derived from bookings, hours and blocks (HallAvailability).
 */
enum HallStatus: string
{
    case Active = 'active';
    case Maintenance = 'maintenance';
    case Inactive = 'inactive';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Maintenance => 'Under maintenance',
            self::Inactive => 'Inactive',
        };
    }
}
