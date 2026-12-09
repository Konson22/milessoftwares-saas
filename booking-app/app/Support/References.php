<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Booking (BK-2026-00001) and series (SR-2026-0001) references, numbered
 * per workspace and per year. The counter row is incremented inside the
 * caller's transaction, so concurrent writers wait for each other and a
 * rolled-back booking gives its number back: references have no gaps and
 * say nothing about other workspaces.
 */
final class References
{
    public static function booking(int|string $year): string
    {
        return 'BK-'.$year.'-'.str_pad((string) self::next('BK', (int) $year), 5, '0', STR_PAD_LEFT);
    }

    public static function series(int|string $year): string
    {
        return 'SR-'.$year.'-'.str_pad((string) self::next('SR', (int) $year), 4, '0', STR_PAD_LEFT);
    }

    private static function next(string $kind, int $year): int
    {
        $row = DB::selectOne(
            'INSERT INTO reference_counters (organization_id, kind, year, last) VALUES (?, ?, ?, 1)
             ON CONFLICT (organization_id, kind, year) DO UPDATE SET last = reference_counters.last + 1
             RETURNING last',
            [Tenant::id(), $kind, $year],
        );

        return (int) $row->last;
    }
}
