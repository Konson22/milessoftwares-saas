<?php

namespace App\Logbook;

use App\Logbook\Models\AllocationRule;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Allocation limits (ADR-0039 D5–D7, brief §13).
 *
 * - A rule caps how many assets of a category one employee holds at once.
 *   The count is organization-wide: custody in every branch counts, even
 *   ones the officer issuing cannot see.
 * - Precedence when several rules match (D6): department scope, then
 *   branch, then organization; a rule for the holder's position before one
 *   for everyone; then the lowest limit; then the newest version.
 * - Shared-use custody does not count against a personal limit;
 *   individual, temporary and replacement custody do.
 * - Over the limit, an approved exception in force, for that holder and
 *   category (and asset, if it names one), not yet used by an open
 *   allocation, authorizes exactly one more.
 * - check() is called at approval (transfers) and again at execution
 *   (Assignments::makeCustodian, under locks): the second one decides.
 */
final class AllocationPolicy
{
    public const MANAGE = 'logbook.allocation_rules.manage';

    /** Custody kinds that count against personal limits. */
    public const COUNTED = ['individual', 'temporary', 'replacement'];

    public const TYPES = [
        'individual' => 'Individual assignment', 'shared' => 'Shared-use assignment',
        'temporary' => 'Temporary assignment', 'replacement' => 'Replacement assignment',
    ];

    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::MANAGE) || $member->can('logbook.manage');
    }

    public static function views(?Member $member = null): bool
    {
        $member ??= Member::current();

        return self::manages($member) || PolicyExceptions::requests($member) || PolicyExceptions::approves($member)
            || $member->can('logbook.reports.view') || $member->can('logbook.audit.view');
    }

    /**
     * @param  array<string, mixed>  $data  category_id, name, scope_type, scope_id, position_id, max_active, allow_exceptions, effective_from, notes
     */
    public static function create(array $data, User $by, ?AllocationRule $replaces = null): AllocationRule
    {
        abort_unless(self::manages(), 403, 'Only allocation rule managers change allocation rules.');
        $fields = self::validate($data);

        return DB::transaction(function () use ($fields, $by, $replaces) {
            if ($replaces !== null) {
                $replaces = AllocationRule::query()->whereKey($replaces->id)->lockForUpdate()->firstOrFail();
                if ($replaces->effective_to !== null) {
                    throw ValidationException::withMessages(['rule' => 'Only the version in force can be changed.']);
                }
                if ($fields['effective_from'] <= $replaces->effective_from->toDateString()) {
                    throw ValidationException::withMessages(['effective_from' => 'The new version must start after '.$replaces->effective_from->toDateString().'.']);
                }
                $replaces->forceFill(['effective_to' => CarbonImmutable::parse($fields['effective_from'])->subDay()->toDateString()])->save();
            }
            $rule = AllocationRule::query()->create([
                ...$fields,
                'version' => $replaces !== null ? $replaces->version + 1 : 1,
                'replaces_id' => $replaces?->id,
                'created_by' => $by->id,
            ]);
            AuditTrail::record($replaces !== null ? 'allocation_rule.revised' : 'allocation_rule.created', $rule, $by, [
                'name' => $rule->name, 'version' => $rule->version, 'max_active' => $rule->max_active,
                'previous_max_active' => $replaces?->max_active, 'scope' => $rule->scope_type, 'from' => $fields['effective_from'],
            ]);

            return $rule;
        });
    }

    /** Ends the version in force from a day on; history stays. */
    public static function end(AllocationRule $rule, ?string $lastDay, User $by): AllocationRule
    {
        abort_unless(self::manages(), 403, 'Only allocation rule managers change allocation rules.');
        $last = self::day($lastDay) ?? Assignments::today();
        if ($rule->effective_to !== null) {
            throw ValidationException::withMessages(['rule' => 'This version has already ended.']);
        }
        if ($last < CarbonImmutable::parse($rule->effective_from)->subDay()->toDateString()) {
            throw ValidationException::withMessages(['effective_to' => 'It cannot end before it starts.']);
        }
        $rule->forceFill(['effective_to' => $last])->save();
        AuditTrail::record('allocation_rule.ended', $rule, $by, ['name' => $rule->name, 'version' => $rule->version, 'to' => $last]);

        return $rule;
    }

    /**
     * Whether the holder may take this asset on that day, and why.
     *
     * @return array{allowed: bool, rule: AllocationRule|null, held: int, exception: PolicyException|null, message: string|null}
     */
    public static function check(LogResource $resource, string $holderType, string $holderId, ?string $day = null, ?string $type = 'individual'): array
    {
        $day ??= Assignments::today();
        $none = ['allowed' => true, 'rule' => null, 'held' => 0, 'exception' => null, 'message' => null];
        if (! in_array($holderType, ['user', 'person'], true) || $resource->category_id === null || ! in_array($type ?? 'individual', self::COUNTED, true)) {
            return $none;
        }
        $rule = self::governing($resource->category_id, $holderType, $holderId, $day, $resource->subcategory_id);
        if ($rule === null) {
            return $none;
        }
        $held = self::held($holderType, $holderId, $rule->category_id, $day, $resource->id, $rule->subcategory_id);
        if ($held < $rule->max_active) {
            return ['allowed' => true, 'rule' => $rule, 'held' => $held, 'exception' => null, 'message' => null];
        }
        $exception = $rule->allow_exceptions ? self::usableException($holderType, $holderId, $rule->category_id, $resource->id, $day) : null;
        if ($exception !== null) {
            return ['allowed' => true, 'rule' => $rule, 'held' => $held, 'exception' => $exception, 'message' => null];
        }
        $category = $rule->category->name ?? 'this category';
        $message = sprintf(
            '%s already holds %d in %s, counting every branch; rule "%s" v%d allows %d. %s',
            self::holderName($holderType, $holderId), $held, $category, $rule->name, $rule->version, $rule->max_active,
            $rule->allow_exceptions ? 'Ask for a policy exception if this one is justified.' : 'This rule allows no exceptions.',
        );

        return ['allowed' => false, 'rule' => $rule, 'held' => $held, 'exception' => null, 'message' => $message];
    }

    /** check() that refuses. */
    public static function assertAllowed(LogResource $resource, string $holderType, string $holderId, ?string $day = null, ?string $type = 'individual', string $field = 'target_id'): ?PolicyException
    {
        $result = self::check($resource, $holderType, $holderId, $day, $type);
        if (! $result['allowed']) {
            throw ValidationException::withMessages([$field => $result['message']]);
        }

        return $result['exception'];
    }

    /** The one rule that decides for this holder and category on a day (D6), if any. */
    public static function governing(string $categoryId, string $holderType, string $holderId, string $day, ?string $subcategoryId = null): ?AllocationRule
    {
        $profile = self::profile($holderType, $holderId);
        $department = $profile?->department_id;
        // ADR-0040: the staff member's own branch, else their department's.
        $branch = $profile?->branch_id;
        if ($branch === null && $department !== null) {
            foreach (Departments::all() as $d) {
                if ($d->id === $department) {
                    $branch = $d->branchId;
                }
            }
        }
        $position = $profile?->position_id;

        /** @var Collection<int, AllocationRule> $rules */
        $rules = AllocationRule::query()->with('category:id,name')->where('category_id', $categoryId)
            ->whereDate('effective_from', '<=', $day)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day))
            ->get()
            ->filter(fn (AllocationRule $r) => match ($r->scope_type) {
                'organization' => true,
                'branch' => $branch !== null && $r->scope_id === $branch,
                'department' => $department !== null && $r->scope_id === $department,
                default => false,
            })
            ->filter(fn (AllocationRule $r) => $r->position_id === null || $r->position_id === $position)
            // ADR-0040 O2: a rule for one subcategory applies to that subcategory only.
            ->filter(fn (AllocationRule $r) => $r->subcategory_id === null || $r->subcategory_id === $subcategoryId);

        return $rules->sort(function (AllocationRule $a, AllocationRule $b) {
            $rank = fn (AllocationRule $r) => ['organization' => 0, 'branch' => 1, 'department' => 2][$r->scope_type] ?? 0;

            return [$b->subcategory_id !== null, $rank($b), $b->position_id !== null, $a->max_active, $b->version, (string) $b->created_at]
                <=> [$a->subcategory_id !== null, $rank($a), $a->position_id !== null, $b->max_active, $a->version, (string) $a->created_at];
        })->first();
    }

    /** Assets of the category the holder is custodian of on the day, in every branch, this asset aside. */
    public static function held(string $holderType, string $holderId, string $categoryId, string $day, ?string $exceptResourceId = null, ?string $subcategoryId = null): int
    {
        return ResourceAssignment::query()->where('role', 'custodian')
            ->where($holderType === 'user' ? 'user_id' : 'person_id', $holderId)
            ->where(fn ($q) => $q->whereNull('allocation_type')->orWhereIn('allocation_type', self::COUNTED))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))
            ->whereRaw("starts_on <= COALESCE(ends_on, '9999-12-31')")
            ->when($exceptResourceId !== null, fn ($q) => $q->where('log_resource_id', '!=', $exceptResourceId))
            ->whereHas('resource', fn ($q) => $q->where('category_id', $categoryId)->when($subcategoryId !== null, fn ($s) => $s->where('subcategory_id', $subcategoryId)))
            ->count();
    }

    public static function usableException(string $holderType, string $holderId, string $categoryId, string $resourceId, string $day): ?PolicyException
    {
        return PolicyException::query()->where('status', 'approved')
            ->where('holder_type', $holderType)->where('holder_id', $holderId)->where('category_id', $categoryId)
            ->where(fn ($q) => $q->whereNull('log_resource_id')->orWhere('log_resource_id', $resourceId))
            ->whereDate('effective_from', '<=', $day)->whereDate('expires_on', '>=', $day)
            // One allocation per exception: one in use authorizes nothing more.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('log_resource_assignments as a')
                ->whereColumn('a.policy_exception_id', 'log_policy_exceptions.id')
                ->where(fn ($w) => $w->whereNull('a.ends_on')->orWhereDate('a.ends_on', '>=', $day))
                ->whereRaw("a.starts_on <= COALESCE(a.ends_on, '9999-12-31')"))
            // The one naming this asset first, then the one expiring first.
            ->orderByRaw('CASE WHEN log_resource_id IS NULL THEN 1 ELSE 0 END')->orderBy('expires_on')
            ->first();
    }

    /** Serializes allocations to one holder (pgsql), so two officers cannot both use the last slot. */
    public static function lockHolder(string $holderType, string $holderId): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["allocation:{$holderType}:{$holderId}"]);
        }
    }

    public static function profile(string $holderType, string $holderId): ?Person
    {
        return $holderType === 'person'
            ? Person::query()->find($holderId)
            : Person::query()->where('user_id', $holderId)->first();
    }

    public static function holderName(string $holderType, string $holderId): string
    {
        if ($holderType === 'user') {
            return User::query()->find($holderId)->name ?? self::profile('user', $holderId)->name ?? 'This member';
        }

        return Person::query()->find($holderId)->name ?? 'This person';
    }

    /**
     * Daily: approved exceptions past their expiry become expired, revoked
     * or expired ones flag the allocations made under them (never ended),
     * and approvers hear of exceptions expiring within 7 days.
     */
    public static function sweep(CarbonInterface $now): int
    {
        $today = CarbonImmutable::parse($now)->setTimezone(Assignments::timezone())->toDateString();
        $changed = 0;
        foreach (PolicyException::query()->where('status', 'approved')->whereDate('expires_on', '<', $today)->get() as $exception) {
            DB::transaction(function () use ($exception, &$changed) {
                $exception->forceFill(['status' => 'expired'])->save();
                AuditTrail::record('policy_exception.expired', $exception, null, ['reference' => $exception->reference]);
                $changed += 1 + self::flagAllocations($exception, "Policy exception {$exception->reference} expired: return or regularize the asset.");
                Notifications::later(PolicyExceptions::class, 'notify', [$exception->id, null, 'exception.expired']);
            });
        }
        $soon = CarbonImmutable::parse($today)->addDays(7)->toDateString();
        foreach (PolicyException::query()->where('status', 'approved')->whereDate('expires_on', '>=', $today)->whereDate('expires_on', '<=', $soon)->pluck('id') as $id) {
            Notifications::later(PolicyExceptions::class, 'notify', [(string) $id, null, 'exception.expiring']);
        }

        return $changed;
    }

    /** Marks open allocations made under the exception for resolution. */
    public static function flagAllocations(PolicyException $exception, string $reason): int
    {
        return ResourceAssignment::query()->where('policy_exception_id', $exception->id)->whereNull('flagged_at')
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', Assignments::today()))
            ->update(['flagged_at' => now(), 'flag_reason' => mb_substr($reason, 0, 300)]);
    }

    /** @return array<string, mixed> */
    public static function present(AllocationRule $rule): array
    {
        $departments = Departments::names();

        return [
            'id' => $rule->id, 'name' => $rule->name, 'categoryId' => $rule->category_id, 'category' => $rule->category->name ?? null,
            'subcategoryId' => $rule->subcategory_id,
            'subcategory' => $rule->subcategory_id !== null ? ResourceSubcategory::query()->whereKey($rule->subcategory_id)->value('name') : null,
            'scopeType' => $rule->scope_type, 'scopeId' => $rule->scope_id,
            'scope' => match ($rule->scope_type) {
                'department' => 'Department: '.($departments[(string) $rule->scope_id] ?? 'unknown'),
                'branch' => 'Branch: '.(Departments::branchNames()[(string) $rule->scope_id] ?? 'unknown'),
                default => 'Whole organization',
            },
            'positionId' => $rule->position_id, 'maxActive' => $rule->max_active, 'allowExceptions' => $rule->allow_exceptions,
            'effectiveFrom' => $rule->effective_from->toDateString(), 'effectiveTo' => $rule->effective_to?->toDateString(),
            'version' => $rule->version, 'notes' => $rule->notes,
            'inForce' => $rule->inForceOn(Assignments::today()),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function validate(array $data): array
    {
        $errors = [];
        $category = is_string($data['category_id'] ?? null) ? ResourceCategory::query()->find($data['category_id']) : null;
        if ($category === null) {
            $errors['category_id'] = 'Choose a category.';
        }
        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        if ($name === '') {
            $name = $category !== null ? "{$category->name} limit" : '';
        }
        $scope = is_string($data['scope_type'] ?? null) ? $data['scope_type'] : 'organization';
        $scopeId = is_string($data['scope_id'] ?? null) && $data['scope_id'] !== '' ? $data['scope_id'] : null;
        if (! array_key_exists($scope, AllocationRule::SCOPES)) {
            $errors['scope_type'] = 'Choose one of the scopes offered.';
        } elseif ($scope === 'organization') {
            $scopeId = null;
        } elseif ($scopeId === null) {
            $errors['scope_id'] = $scope === 'branch' ? 'Choose the branch.' : 'Choose the department.';
        } elseif ($scope === 'department' && ! array_key_exists($scopeId, Departments::names())) {
            $errors['scope_id'] = 'Choose one of the workspace departments.';
        } elseif ($scope === 'branch' && ! array_key_exists($scopeId, Departments::branchNames())
            && ! in_array($scopeId, array_map(fn ($d) => $d->branchId, Departments::all()), true)) {
            $errors['scope_id'] = 'Choose one of the organization\'s branches.';
        }
        $max = filter_var($data['max_active'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000]]);
        if ($max === false) {
            $errors['max_active'] = 'Give a whole number from 0.';
        }
        $from = self::day($data['effective_from'] ?? null) ?? Assignments::today();
        // ADR-0040 O2: optionally one subcategory of the category.
        $subcategory = is_string($data['subcategory_id'] ?? null) && $data['subcategory_id'] !== '' ? $data['subcategory_id'] : null;
        if ($subcategory !== null && ($category === null || ResourceSubcategory::query()->whereKey($subcategory)->value('category_id') !== $category->id)) {
            $errors['subcategory_id'] = 'Choose a subcategory of the category.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'category_id' => $category->id, 'subcategory_id' => $subcategory, 'name' => mb_substr($name, 0, 160), 'scope_type' => $scope, 'scope_id' => $scopeId,
            'position_id' => is_string($data['position_id'] ?? null) && $data['position_id'] !== '' ? $data['position_id'] : null,
            'max_active' => (int) $max, 'allow_exceptions' => filter_var($data['allow_exceptions'] ?? true, FILTER_VALIDATE_BOOL),
            'effective_from' => $from,
            'notes' => is_string($data['notes'] ?? null) && trim($data['notes']) !== '' ? mb_substr(trim($data['notes']), 0, 2000) : null,
        ];
    }

    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value)?->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
