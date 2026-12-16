<?php

namespace App\Logbook;

use App\Logbook\Models\Location;
use App\Logbook\Models\MemberScope;
use App\Logbook\Models\OrgDepartment;

/**
 * Where a member reaches, as the Asset app records it (ADR-0040 decision 5).
 *
 * - Rows in log_member_scopes win: the whole organization, some branches,
 *   or some offices and stores (with the places in them).
 * - Without rows, the member's Central roles decide, as before: a
 *   workspace-wide role reaches everything; a branch or department role
 *   the branches of those departments (and Assets keeps its department
 *   rule for them exactly).
 */
final class MemberScopes
{
    /** Whether the app has its own rows for the member. */
    public static function set(?Member $member = null): bool
    {
        $member ??= Member::current();

        return MemberScope::query()->where('user_id', $member->id)->exists();
    }

    /**
     * Branch ids the member reaches; null = the whole organization.
     *
     * @return list<string>|null
     */
    public static function branches(?Member $member = null): ?array
    {
        $member ??= Member::current();
        $rows = MemberScope::query()->where('user_id', $member->id)->get();
        if ($rows->isNotEmpty()) {
            return $rows->contains('scope_type', 'organization')
                ? null
                : array_values($rows->where('scope_type', 'branch')->pluck('scope_id')->map(fn ($id) => (string) $id)->all());
        }
        $departments = Assets::centralDepartments($member);
        if ($departments === null) {
            return null;
        }
        $branches = OrgDepartment::query()->whereIn('id', $departments)->whereNotNull('branch_id')->pluck('branch_id')->map(fn ($id) => (string) $id)->all();
        foreach (Departments::all() as $d) {
            if ($d->branchId !== null && in_array($d->id, $departments, true)) {
                $branches[] = $d->branchId;
            }
        }

        return array_values(array_unique($branches));
    }

    /**
     * Offices and stores reached on their own, with the places in them.
     *
     * @return list<string>
     */
    public static function offices(?Member $member = null): array
    {
        $member ??= Member::current();
        $places = [];
        foreach (MemberScope::query()->where('user_id', $member->id)->where('scope_type', 'office')->pluck('scope_id') as $office) {
            $places = [...$places, ...Verifications::under((string) $office)];
        }

        return array_values(array_unique($places));
    }

    public static function reachesBranch(string $branchId, ?Member $member = null): bool
    {
        $branches = self::branches($member);

        return $branches === null || in_array($branchId, $branches, true);
    }

    /** Whether a place belongs to the branches or offices the member reaches. */
    public static function reachesPlace(Location $place, ?Member $member = null): bool
    {
        $branches = self::branches($member);

        return $branches === null || in_array((string) $place->branch_id, $branches, true) || in_array($place->id, self::offices($member), true);
    }

    /** Kept for callers that clear state between requests; nothing is cached. */
    public static function forget(?string $userId = null): void {}
}
