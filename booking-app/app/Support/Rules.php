<?php

namespace App\Support;

use App\Models\Resource;
use App\Models\ResourceType;

/**
 * The booking rules in force for a resource: its own value, else its
 * type's, else the workspace setting of the same name (ADR-0042 §3.1).
 */
final class Rules
{
    public const KEYS = [
        'min_duration_minutes' => 'Shortest booking (minutes)',
        'max_duration_minutes' => 'Longest booking (minutes)',
        'min_notice_minutes' => 'Notice needed (minutes)',
        'max_advance_days' => 'Days ahead it can be booked',
        'buffer_minutes' => 'Buffer after each booking (minutes)',
    ];

    /** Upper bounds a type or resource may set. */
    public const MAX = [
        'min_duration_minutes' => 10080,
        'max_duration_minutes' => 60 * 24 * 90,
        'min_notice_minutes' => 60 * 24 * 30,
        'max_advance_days' => 730,
        'buffer_minutes' => 1440,
    ];

    /**
     * @return array<string, int>
     */
    public static function for(Resource $resource): array
    {
        $rules = [];
        foreach (array_keys(self::KEYS) as $key) {
            $rules[$key] = self::get($resource, $key);
        }

        return $rules;
    }

    public static function get(Resource $resource, string $key): int
    {
        $own = $resource->rules[$key] ?? null;
        if ($own !== null) {
            return (int) $own;
        }

        return self::forType($resource->type, $key);
    }

    public static function forType(ResourceType $type, string $key): int
    {
        $typed = $type->rules[$key] ?? null;

        return $typed !== null ? (int) $typed : (int) Settings::get($key);
    }

    /**
     * Only the known keys, as integers; empty values dropped (fall back).
     *
     * @param  array<string, mixed>|null  $input
     * @return array<string, int>|null
     */
    public static function clean(?array $input): ?array
    {
        $clean = [];
        foreach (array_keys(self::KEYS) as $key) {
            $value = $input[$key] ?? null;
            if ($value !== null && $value !== '') {
                $clean[$key] = max(0, min((int) $value, self::MAX[$key]));
            }
        }

        return $clean === [] ? null : $clean;
    }
}
