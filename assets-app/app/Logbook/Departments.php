<?php

namespace App\Logbook;

use App\Logbook\Models\Branch;
use App\Logbook\Models\OrgDepartment;
use Miles\PlatformClient\Api\Department;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * The organization's departments, as Central keeps them (cached by the
 * platform client). Logbooks belong to one of them or to none.
 */
final class Departments
{
    /**
     * ADR-0040: the app's own departments once it has them (copied from
     * Central with the same ids, then kept here); Central's until then.
     *
     * @return list<Department>
     */
    public static function all(): array
    {
        $local = OrgDepartment::query()->orderBy('name')->get();
        if ($local->isNotEmpty()) {
            return array_values($local->map(fn (OrgDepartment $d) => new Department(
                id: $d->id, branchId: $d->branch_id, parentDepartmentId: $d->parent_id, name: $d->name, code: $d->code,
                status: $d->status === 'archived' ? 'archived' : 'active',
            ))->all());
        }
        try {
            return app(PlatformApi::class)->departments(app(CurrentTenant::class)->require()->id);
        } catch (PlatformUnavailable) {
            return [];
        }
    }

    /**
     * id => name of the organization's branches (ADR-0039), empty when the
     * platform cannot be reached or shows none.
     *
     * @return array<string, string>
     */
    public static function branchNames(): array
    {
        // ADR-0040: the app's own branches once it has them.
        $local = Branch::query()->orderByDesc('is_main')->orderBy('name')->pluck('name', 'id');
        if ($local->isNotEmpty()) {
            return $local->mapWithKeys(fn ($name, $id) => [(string) $id => (string) $name])->all();
        }
        try {
            $names = [];
            foreach (app(PlatformApi::class)->branches(app(CurrentTenant::class)->require()->id) as $branch) {
                $names[$branch->id] = $branch->name;
            }

            return $names;
        } catch (PlatformUnavailable|NotVisible) {
            return [];
        }
    }

    /**
     * id => name of every department, archived ones included (a logbook may
     * still point at one).
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        $names = [];
        foreach (self::all() as $department) {
            $names[$department->id] = $department->name;
        }

        return $names;
    }

    /**
     * Active departments a member may file a logbook under for the
     * permission: all of them, or those their role is limited to.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function options(string $permission, ?Member $member = null): array
    {
        $reach = ($member ?? Member::current())->reach($permission);

        $options = [];
        foreach (self::all() as $department) {
            if ($department->isActive() && ($reach === null || in_array($department->id, $reach, true))) {
                $options[] = ['id' => $department->id, 'name' => $department->name];
            }
        }
        usort($options, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $options;
    }
}
