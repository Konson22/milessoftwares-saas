<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceAssignment;
use Illuminate\Database\Eloquent\Builder;

/**
 * Branch-level access to the asset register (ADR-0039 phase B3, brief §4).
 *
 * - A member reaches the departments their asset-related permissions cover
 *   in Central: a workspace-wide role reaches every asset; a branch role
 *   the departments of that branch (Member::reach); a department role that
 *   department. The widest scope of any role they hold here counts.
 * - They see the assets of those departments, and any asset they hold
 *   themselves. Assets filed under no department belong to the whole
 *   organization: only workspace-wide roles see them.
 * - This is checked on the server for every route naming an asset
 *   (EnsureAssetReach), the register, reports, exports, files, QR scans and
 *   the movement history; hiding something in the page is never the check.
 * - Allocation limits ignore it on purpose: they count across every branch.
 */
final class Assets
{
    /**
     * Every permission of this application (the catalog): the widest scope
     * of any role the member holds here decides where they see assets.
     *
     * @return list<string>
     */
    public static function permissions(): array
    {
        static $keys = null;
        if ($keys === null) {
            $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
            $keys = array_values(array_map(fn (array $p) => (string) $p['key'], is_array($catalog['permissions'] ?? null) ? $catalog['permissions'] : []));
        }

        return $keys;
    }

    /**
     * Department ids the member's Central roles reach; null = the whole
     * workspace. Used only while the app has no scope rows for the member.
     *
     * @return list<string>|null
     */
    public static function centralDepartments(?Member $member = null): ?array
    {
        $member ??= Member::current();
        $departments = [];
        foreach (self::permissions() as $permission) {
            if (! $member->can($permission)) {
                continue;
            }
            $reach = $member->reach($permission);
            if ($reach === null) {
                return null;
            }
            $departments = [...$departments, ...$reach];
        }

        return array_values(array_unique($departments));
    }

    /**
     * Kept for callers (approval rules, transfers to departments): the
     * departments reached; null = everywhere.
     *
     * @return list<string>|null
     */
    public static function departments(?Member $member = null): ?array
    {
        $member ??= Member::current();
        if (! MemberScopes::set($member)) {
            return self::centralDepartments($member);
        }
        $branches = MemberScopes::branches($member);

        if ($branches === null) {
            return null;
        }
        $out = [];
        foreach (Departments::all() as $d) {
            if ($d->branchId !== null && in_array($d->branchId, $branches, true)) {
                $out[] = $d->id;
            }
        }

        return $out;
    }

    /** @return Builder<LogResource> */
    public static function visible(?Member $member = null): Builder
    {
        $member ??= Member::current();
        $query = LogResource::query();
        $today = Assignments::today();
        $mine = ResourceAssignment::query()->select('log_resource_id')->where('user_id', $member->id)
            ->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));

        // ADR-0040: the app's own scope rows decide by accountable branch and office.
        if (MemberScopes::set($member)) {
            $branches = MemberScopes::branches($member);
            if ($branches === null) {
                return $query;
            }
            $offices = MemberScopes::offices($member);

            return $query->where(fn (Builder $q) => $q->where('kind', '!=', 'asset')
                ->when($branches !== [], fn (Builder $b) => $b->orWhereIn('branch_id', $branches))
                ->when($offices !== [], fn (Builder $o) => $o->orWhereIn('location_id', $offices)
                    ->orWhereIn('id', ResourceAssignment::query()->select('log_resource_id')->whereIn('location_id', $offices)
                        ->whereNull('ended_at')->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))))
                ->orWhereIn('id', $mine));
        }

        // Otherwise the member's Central roles, as before (ADR-0039 B3).
        $departments = self::centralDepartments($member);
        if ($departments === null) {
            return $query;
        }

        // Monitored places are not assets: logbook access governs them.
        return $query->where(fn (Builder $q) => $q->where('kind', '!=', 'asset')
            ->when($departments !== [], fn (Builder $d) => $d->orWhereIn('department_id', $departments))
            ->orWhereIn('id', $mine));
    }

    public static function reaches(string $resourceId, ?Member $member = null): bool
    {
        return self::visible($member)->whereKey($resourceId)->exists();
    }

    /** The asset, or 404 when it is outside the member's reach (never 403: its existence is not disclosed). */
    public static function find(string $resourceId): LogResource
    {
        return self::visible()->findOrFail($resourceId);
    }
}
