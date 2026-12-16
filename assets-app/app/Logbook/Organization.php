<?php

namespace App\Logbook;

use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\MemberScope;
use App\Logbook\Models\OrgDepartment;
use App\Logbook\Models\Person;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * The organization, kept by the Asset app (ADR-0040 O1, brief §3–§8).
 *
 * - Identity stays on Central; branches, departments, offices, stores,
 *   staff and where members reach are this app's own records.
 * - The first time, Central's branches and departments are copied with
 *   their ids (records and role scopes already point at them); from then
 *   on they are edited only here.
 * - Exactly one branch is the main branch: created as "Main branch" when
 *   there is none, swapped in one transaction when another is made main.
 * - Managing the structure needs organization.manage at organization
 *   level (branches, departments, main branch); offices, stores and staff
 *   also within a branch the member reaches.
 */
final class Organization
{
    public const MANAGE = 'assets.organization.manage';

    /** Who opens the organization area: its keepers, people managers, report readers and auditors. */
    public static function reachesArea(?Member $member = null): bool
    {
        $member ??= Member::current();

        return Personnel::manages($member) || $member->can('assets.reports.view') || $member->can('assets.audit.view');
    }

    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::MANAGE) || $member->can('assets.manage');
    }

    /** Whole-organization management: branches, departments, the main branch, member access. */
    public static function managesAll(?Member $member = null): bool
    {
        $member ??= Member::current();

        return self::manages($member) && MemberScopes::branches($member) === null;
    }

    /** Copies Central's structure the first time and makes sure there is one main branch. */
    public static function ensure(?User $by = null): Branch
    {
        return DB::transaction(function () use ($by) {
            if (! Branch::query()->exists() && ! OrgDepartment::query()->exists()) {
                self::importFromCentral();
            }
            $main = Branch::query()->where('is_main', true)->first();
            if ($main === null) {
                $main = Branch::query()->orderBy('created_at')->first();
                if ($main !== null) {
                    $main->forceFill(['is_main' => true])->save();
                } else {
                    $main = Branch::query()->create(['name' => 'Main branch', 'code' => 'MAIN', 'is_main' => true, 'status' => 'active']);
                }
                if ($by !== null) {
                    AuditTrail::record('branch.made_main', $main, $by, ['name' => $main->name]);
                }
            }
            self::backfill($main);

            return $main;
        });
    }

    /** Central's branches and departments, with their ids. Safe to run again. */
    public static function importFromCentral(): int
    {
        $organization = app(CurrentTenant::class)->require()->id;
        $api = app(PlatformApi::class);
        $count = 0;
        try {
            // The id is guarded from mass assignment: set it explicitly, so it is Central's.
            foreach ($api->branches($organization) as $b) {
                if (! Branch::query()->whereKey($b->id)->exists()) {
                    (new Branch)->forceFill([
                        'id' => $b->id, 'name' => mb_substr($b->name, 0, 160), 'code' => self::code($b->code ?: $b->name, Branch::class),
                        'city' => $b->city, 'status' => $b->isActive() ? 'active' : 'inactive', 'is_main' => false,
                    ])->save();
                    $count++;
                }
            }
            foreach ($api->departments($organization) as $d) {
                if (! OrgDepartment::query()->whereKey($d->id)->exists()) {
                    (new OrgDepartment)->forceFill([
                        'id' => $d->id, 'name' => mb_substr($d->name, 0, 160), 'code' => self::code($d->code ?: $d->name, OrgDepartment::class),
                        'branch_id' => $d->branchId !== null && Branch::query()->whereKey($d->branchId)->exists() ? $d->branchId : null,
                        'parent_id' => $d->parentDepartmentId, 'status' => $d->isActive() ? 'active' : 'archived',
                    ])->save();
                    $count++;
                }
            }
        } catch (PlatformUnavailable|NotVisible) {
            // Nothing to copy: the app starts with its own main branch.
        }

        return $count;
    }

    /** Assets and staff without a branch take their department's, or the main branch. Never moves anything. */
    public static function backfill(Branch $main): void
    {
        $byDepartment = OrgDepartment::query()->whereNotNull('branch_id')->pluck('branch_id', 'id');
        foreach ([LogResource::query()->where('kind', 'asset'), Person::query()] as $query) {
            foreach ((clone $query)->whereNull('branch_id')->get(['id', 'department_id']) as $row) {
                $row->forceFill(['branch_id' => $byDepartment[(string) $row->department_id] ?? $main->id])->saveQuietly();
            }
        }
    }

    /** @param  array<string, mixed>  $data */
    public static function saveBranch(?Branch $branch, array $data, User $by): Branch
    {
        abort_unless(self::managesAll(), 403, 'Only organization administrators manage branches.');
        self::ensure($by);
        $name = self::required($data, 'name', 160, 'Name the branch.');
        $code = self::uniqueCode($data['code'] ?? null, $name, Branch::class, $branch?->id);
        $email = self::text($data['email'] ?? null, 190);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['email' => 'Give a valid email address.']);
        }
        $manager = self::text($data['manager_id'] ?? null, 36);
        if ($manager !== null && ! Person::query()->whereKey($manager)->exists()) {
            throw ValidationException::withMessages(['manager_id' => 'Choose a staff member.']);
        }
        $status = is_string($data['status'] ?? null) && array_key_exists($data['status'], Branch::STATUSES) ? $data['status'] : 'active';
        $fields = [
            'name' => $name, 'code' => $code, 'manager_id' => $manager,
            'country' => self::text($data['country'] ?? null, 80), 'region' => self::text($data['region'] ?? null, 120),
            'city' => self::text($data['city'] ?? null, 120), 'address' => self::text($data['address'] ?? null, 300),
            'phone' => self::text($data['phone'] ?? null, 40), 'email' => $email,
            'opened_on' => self::day($data['opened_on'] ?? null), 'description' => self::text($data['description'] ?? null, 5000), 'status' => $status,
        ];
        if ($branch?->is_main && $status !== 'active') {
            throw ValidationException::withMessages(['status' => 'The main branch stays active. Make another branch main first.']);
        }

        return DB::transaction(function () use ($branch, $fields, $by) {
            $before = $branch?->only(array_keys($fields));
            if ($branch === null) {
                $branch = Branch::query()->create([...$fields, 'is_main' => false]);
            } else {
                $branch->forceFill($fields)->save();
            }
            AuditTrail::record($before === null ? 'branch.created' : 'branch.updated', $branch, $by, ['before' => $before, 'after' => $fields]);

            return $branch;
        });
    }

    /** The main branch moves to this one; the previous one becomes a regular branch. */
    public static function makeMain(Branch $branch, User $by): Branch
    {
        abort_unless(self::managesAll(), 403, 'Only organization administrators choose the main branch.');
        if ($branch->status !== 'active') {
            throw ValidationException::withMessages(['branch' => 'Only an active branch can be the main branch.']);
        }

        return DB::transaction(function () use ($branch, $by) {
            $previous = Branch::query()->where('is_main', true)->lockForUpdate()->first();
            $previous?->forceFill(['is_main' => false])->save();
            $branch->forceFill(['is_main' => true])->save();
            AuditTrail::record('branch.made_main', $branch, $by, ['previous' => $previous?->name]);

            return $branch;
        });
    }

    /** @param  array<string, mixed>  $data */
    public static function saveDepartment(?OrgDepartment $department, array $data, User $by): OrgDepartment
    {
        abort_unless(self::managesAll(), 403, 'Only organization administrators manage departments.');
        self::ensure($by);
        $name = self::required($data, 'name', 160, 'Name the department.');
        $branch = self::text($data['branch_id'] ?? null, 36);
        if ($branch !== null && ! Branch::query()->whereKey($branch)->exists()) {
            throw ValidationException::withMessages(['branch_id' => 'Choose one of the branches.']);
        }
        $fields = [
            'name' => $name, 'code' => self::uniqueCode($data['code'] ?? null, $name, OrgDepartment::class, $department?->id),
            'branch_id' => $branch, 'description' => self::text($data['description'] ?? null, 5000),
            'status' => ($data['status'] ?? 'active') === 'archived' ? 'archived' : 'active',
        ];
        $before = $department?->only(array_keys($fields));
        $department ??= new OrgDepartment;
        $department->forceFill($fields)->save();
        AuditTrail::record($before === null ? 'department.created' : 'department.updated', $department, $by, ['before' => $before, 'after' => $fields]);

        return $department;
    }

    /**
     * An office or a store: a place of the branch (one place model).
     *
     * @param  array<string, mixed>  $data
     */
    public static function savePlace(?Location $place, string $kind, array $data, User $by): Location
    {
        abort_unless(self::manages(), 403, 'Only organization managers manage offices and stores.');
        self::ensure($by);
        $name = self::required($data, 'name', 120, $kind === 'store' ? 'Name the store.' : 'Name the office.');
        $branch = self::text($data['branch_id'] ?? null, 36);
        if ($branch === null || ! Branch::query()->whereKey($branch)->exists()) {
            throw ValidationException::withMessages(['branch_id' => 'Choose the branch.']);
        }
        if (! MemberScopes::reachesBranch($branch)) {
            abort(403, 'That branch is outside your reach.');
        }
        $department = self::text($data['department_id'] ?? null, 36);
        if ($department !== null && ! array_key_exists($department, Departments::names())) {
            throw ValidationException::withMessages(['department_id' => 'Choose one of the departments.']);
        }
        $officeType = $kind === 'office' && is_string($data['office_type'] ?? null) && array_key_exists($data['office_type'], Location::OFFICE_TYPES) ? $data['office_type'] : null;
        $responsible = self::text($data['responsible_person_id'] ?? null, 36);
        if ($responsible !== null && ! Person::query()->whereKey($responsible)->whereNotIn('employment_status', Person::INACTIVE)->exists()) {
            throw ValidationException::withMessages(['responsible_person_id' => 'Choose an active staff member.']);
        }
        $parent = self::text($data['parent_id'] ?? null, 36);
        if ($parent !== null && ($parent === $place?->id || ! Location::query()->whereKey($parent)->exists())) {
            throw ValidationException::withMessages(['parent_id' => 'Choose another place.']);
        }
        $code = self::text($data['code'] ?? null, 20);
        if ($code !== null && Location::query()->where('code', $code)->when($place !== null, fn ($q) => $q->whereKeyNot($place->id))->exists()) {
            throw ValidationException::withMessages(['code' => 'Another place has this code.']);
        }
        $fields = [
            'name' => $name, 'kind' => $kind, 'branch_id' => $branch, 'department_id' => $department, 'code' => $code,
            'office_type' => $officeType, 'building' => self::text($data['building'] ?? null, 120), 'floor' => self::text($data['floor'] ?? null, 40),
            'room' => self::text($data['room'] ?? null, 40), 'responsible_person_id' => $responsible, 'parent_id' => $parent,
            'description' => self::text($data['description'] ?? null, 5000), 'active' => filter_var($data['active'] ?? true, FILTER_VALIDATE_BOOL),
        ];
        $before = $place?->only(array_keys($fields));
        $place ??= new Location;
        $place->forceFill($fields)->save();
        AuditTrail::record($before === null ? 'location.created' : 'location.updated', $place, $by, ['kind' => $kind, 'before' => $before, 'after' => $fields]);

        return $place;
    }

    /**
     * Where a member reaches, set here (ADR-0040 decision 5). An empty list
     * removes the app's rows: their Central roles decide again.
     *
     * @param  list<array{type: string, id?: string|null}>  $scopes
     */
    public static function setScopes(string $userId, array $scopes, User $by): void
    {
        abort_unless(self::managesAll(), 403, 'Only organization administrators decide where members reach.');
        if (! WorkspaceMember::query()->ofUser($userId)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'Choose a member of this workspace.']);
        }
        $rows = [];
        foreach ($scopes as $scope) {
            $type = $scope['type'];
            $id = $scope['id'] ?? null;
            $valid = match ($type) {
                'organization' => true,
                'branch' => is_string($id) && Branch::query()->whereKey($id)->exists(),
                'office' => is_string($id) && Location::query()->whereKey($id)->whereIn('kind', ['office', 'store'])->exists(),
                default => false,
            };
            if (! $valid) {
                throw ValidationException::withMessages(['scopes' => 'Choose the whole organization, branches, or offices and stores.']);
            }
            $rows[] = ['scope_type' => $type, 'scope_id' => $type === 'organization' ? null : $id];
        }
        DB::transaction(function () use ($userId, $rows, $by) {
            $before = MemberScope::query()->where('user_id', $userId)->get(['scope_type', 'scope_id'])->toArray();
            MemberScope::query()->where('user_id', $userId)->delete();
            foreach (collect($rows)->unique(fn ($r) => $r['scope_type'].':'.$r['scope_id']) as $row) {
                MemberScope::query()->create([...$row, 'user_id' => $userId, 'created_by' => $by->id]);
            }
            $person = Person::query()->where('user_id', $userId)->first();
            AuditTrail::record('member.scopes_changed', $person ?? Branch::query()->where('is_main', true)->firstOrFail(), $by, [
                'member' => Tasks::name($userId), 'before' => $before, 'after' => $rows,
            ]);
        });
        MemberScopes::forget($userId);
    }

    /** @param  class-string<Model>  $model */
    private static function uniqueCode(mixed $value, string $name, string $model, ?string $except): string
    {
        $code = self::text($value, 20);
        $code = $code !== null ? strtoupper($code) : self::code($name, $model, $except);
        if (preg_match('/^[A-Z0-9][A-Z0-9-]*$/', $code) !== 1) {
            throw ValidationException::withMessages(['code' => 'Letters, digits and dashes, such as JUB or HQ-1.']);
        }
        if ($model::query()->where('code', $code)->when($except !== null, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['code' => 'Another one has this code.']);
        }

        return $code;
    }

    /** @param  class-string<Model>  $model */
    private static function code(string $from, string $model, ?string $except = null): string
    {
        $base = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($from)) ?: 'X', 0, 12);
        $code = $base;
        $n = 1;
        while ($model::query()->where('code', $code)->when($except !== null, fn ($q) => $q->whereKeyNot($except))->exists()) {
            $code = $base.'-'.(++$n);
        }

        return $code;
    }

    /** @param  array<string, mixed>  $data */
    private static function required(array $data, string $key, int $max, string $message): string
    {
        return self::text($data[$key] ?? null, $max) ?? throw ValidationException::withMessages([$key => $message]);
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? mb_substr($value, 0, $max) : null;
    }

    private static function day(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
