<?php

namespace App\Enums;

/** What a resource is (ADR-0042). Providers (people's time) arrive in B2. */
enum ResourceKind: string
{
    case Space = 'space';
    case Asset = 'asset';
    case Provider = 'provider';

    public function label(): string
    {
        return match ($this) {
            self::Space => 'Space',
            self::Asset => 'Asset or equipment',
            self::Provider => 'Service provider',
        };
    }

    /**
     * Kinds that can be created today.
     *
     * @return list<self>
     */
    public static function available(): array
    {
        return [self::Space, self::Asset];
    }
}
