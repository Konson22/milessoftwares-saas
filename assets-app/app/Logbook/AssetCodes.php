<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;

/**
 * Automatic asset codes (ADR-0034 §6): a prefix from the category (or the
 * type) and the next free number, such as VEH-0001 or GEN-0003. A code
 * typed by hand is kept as it is; codes stay unique in the workspace.
 */
final class AssetCodes
{
    /** Short prefixes for the default categories; others take their first letters. */
    private const PREFIXES = [
        'vehicles' => 'VEH', 'generators' => 'GEN', 'power' => 'PWR', 'cooling' => 'COL', 'water' => 'WTR',
        'it' => 'IT', 'medical' => 'MED', 'buildings' => 'BLD', 'machinery' => 'MCH', 'office' => 'OFF',
        'warehouse' => 'WHS', 'other' => 'AST',
    ];

    public static function next(mixed $categoryId, string $type): string
    {
        $prefix = self::prefix(is_string($categoryId) && $categoryId !== '' ? ResourceCategory::query()->find($categoryId) : null, $type);
        $taken = LogResource::query()->where('code', 'like', $prefix.'-%')->pluck('code')->all();
        $highest = 0;
        foreach ($taken as $code) {
            if (preg_match('/^'.preg_quote($prefix, '/').'-(\d+)$/', (string) $code, $m) === 1) {
                $highest = max($highest, (int) $m[1]);
            }
        }

        return sprintf('%s-%04d', $prefix, $highest + 1);
    }

    private static function prefix(?ResourceCategory $category, string $type): string
    {
        $category ??= ResourceCategories::guess($type);
        if ($category !== null && $category->key !== null && isset(self::PREFIXES[$category->key])) {
            return self::PREFIXES[$category->key];
        }
        $letters = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $category->name ?? $type));

        return substr($letters !== '' ? $letters : 'AST', 0, 3);
    }
}
