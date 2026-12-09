<?php

namespace App\Enums;

enum BlockReason: string
{
    case Maintenance = 'maintenance';
    case Cleaning = 'cleaning';
    case Repair = 'repair';
    case InternalUse = 'internal_use';
    case Closure = 'closure';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Maintenance => 'Maintenance',
            self::Cleaning => 'Cleaning',
            self::Repair => 'Repair',
            self::InternalUse => 'Internal use',
            self::Closure => 'Temporary closure',
            self::Other => 'Other',
        };
    }
}
