<?php

namespace App\Enums;

enum ApprovalPolicy: string
{
    /** A resource manager approves every request. */
    case Manual = 'manual';
    /** Every valid request is approved at once. */
    case Automatic = 'automatic';
    /** Approved at once for authorized users (permission, resource list, managers); others wait. */
    case Authorized = 'authorized';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual approval',
            self::Automatic => 'Automatic approval',
            self::Authorized => 'Automatic for authorized users',
        };
    }
}
