<?php

namespace App\Logbook;

use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Models\User;

/**
 * What open issues and maintenance do to an asset's availability (ADR-0034
 * §14, §15). An issue with a safety restriction makes the asset restricted
 * or out of service until someone clears it; maintenance that takes the
 * asset out of service makes it "under maintenance" while it is worked.
 * The strongest reason wins. When the last reason goes, the asset becomes
 * available again, but only if it was one of these reasons that held it:
 * an asset a manager made inactive stays inactive.
 */
final class AssetCondition
{
    private const RANK = ['available' => 0, 'restricted' => 1, 'under_maintenance' => 2, 'out_of_service' => 3];

    /**
     * The availability the open issues and running maintenance call for,
     * with the record that calls for it.
     *
     * @return array{0: string, 1: string|null}
     */
    public static function required(LogResource $resource): array
    {
        $status = 'available';
        $why = null;
        $issues = LogException::query()->where('resource_id', $resource->id)->where('restriction', '!=', 'none')
            ->whereNull('cleared_at')->where('status', '!=', 'duplicate')->orderBy('created_at')->get(['id', 'reference', 'title', 'restriction']);
        foreach ($issues as $issue) {
            if (self::RANK[$issue->restriction] > self::RANK[$status]) {
                [$status, $why] = [$issue->restriction, "{$issue->reference}: {$issue->title}"];
            }
        }
        $work = Maintenance::query()->where('resource_id', $resource->id)->where('status', 'in_progress')->where('take_out_of_service', true)
            ->orderBy('started_at')->first(['reference', 'title']);
        if ($work !== null && self::RANK['under_maintenance'] > self::RANK[$status]) {
            [$status, $why] = ['under_maintenance', "{$work->reference}: {$work->title}"];
        }

        return [$status, $why];
    }

    /**
     * Brings the asset's availability in line: up to what is required, or
     * back down when nothing requires it any more.
     */
    public static function settle(LogResource $resource, User $by): void
    {
        self::apply($resource, $by);
        // ADR-0036 phase 4: bookings the change now falls on are flagged (or cleared).
        AssetAvailability::recheck($resource->id, $by->id);
    }

    private static function apply(LogResource $resource, User $by): void
    {
        $resource = LogResource::query()->whereKey($resource->id)->lockForUpdate()->firstOrFail();
        $current = $resource->operational_status;
        if (! array_key_exists($current, self::RANK)) {
            // Inactive: a manager's decision, not ours to undo or override.
            return;
        }
        [$required, $why] = self::required($resource);
        if ($required === $current) {
            return;
        }
        if (self::RANK[$required] > self::RANK[$current]) {
            Availability::change($resource, $required, mb_substr((string) $why, 0, 500), $by);

            return;
        }
        // Lower: only take back what an issue or maintenance put there
        // (its reference leads the note); a manager's own reason stays.
        if (preg_match('/^(EXC|MR)-/', (string) $resource->operational_note) !== 1) {
            return;
        }
        Availability::change($resource, $required, $required === 'available' ? null : mb_substr((string) $why, 0, 500), $by);
    }
}
