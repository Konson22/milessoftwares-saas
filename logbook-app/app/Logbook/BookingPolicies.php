<?php

namespace App\Logbook;

use App\Logbook\Models\BookingPolicy;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\ResourceCategory;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Booking rules (ADR-0036 A5): set per category, overridden per asset.
 * Assets with no rule are not in the booking workflow and behave as before.
 * Changes are audited on the category or the asset.
 */
final class BookingPolicies
{
    public const CONFIGURE = 'logbook.bookings.configure';

    public static function configures(): bool
    {
        return Gate::any([self::CONFIGURE, Access::MANAGE]);
    }

    /** The rule that applies to the asset: its own, else its category's. */
    public static function for(LogResource $resource): ?BookingPolicy
    {
        $own = BookingPolicy::query()->where('log_resource_id', $resource->id)->first();
        if ($own !== null || $resource->category_id === null) {
            return $own;
        }

        return BookingPolicy::query()->where('category_id', $resource->category_id)->first();
    }

    /**
     * @param  array<string, mixed>  $data  usage, approval_required, department_ids, roles, min_minutes, max_minutes,
     *                                      advance_days, checkout_sheet_id, return_sheet_id, accessories, licence_class,
     *                                      extensions_allowed, temporary_custody, manager_id, notes
     */
    public static function save(ResourceCategory|LogResource $owner, array $data, User $by): BookingPolicy
    {
        abort_unless(self::configures(), 403, 'Only people who set booking rules change them.');
        $errors = [];
        $usage = is_string($data['usage'] ?? null) ? $data['usage'] : '';
        if (! array_key_exists($usage, BookingPolicy::USAGES)) {
            $errors['usage'] = 'Choose how it is used.';
        }
        $ids = fn (string $key) => array_values(array_unique(array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], fn ($v) => is_string($v) && $v !== '')));
        $departments = $ids('department_ids');
        if (array_diff($departments, array_keys(Departments::names())) !== []) {
            $errors['department_ids'] = 'Choose departments of this workspace.';
        }
        $roles = $ids('roles');
        if (array_diff($roles, self::roleKeys()) !== []) {
            $errors['roles'] = 'Choose roles of this workspace.';
        }
        $int = function (string $key, int $max) use ($data, &$errors): ?int {
            $value = $data[$key] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            if (! is_numeric($value) || (int) $value < 0 || (int) $value > $max || (float) $value != (int) $value) {
                $errors[$key] = "Give a whole number from 0 to {$max}.";

                return null;
            }

            return (int) $value;
        };
        $min = $int('min_minutes', 525600);
        $max = $int('max_minutes', 525600);
        $advance = $int('advance_days', 730);
        if ($min !== null && $max !== null && $max < $min) {
            $errors['max_minutes'] = 'The longest booking is at least the shortest.';
        }
        foreach (['checkout_sheet_id', 'return_sheet_id'] as $key) {
            $id = $data[$key] ?? null;
            if (is_string($id) && $id !== '' && ! LogSheet::query()->whereKey($id)->exists()) {
                $errors[$key] = 'Choose a log sheet of this workspace.';
            }
        }
        $manager = is_string($data['manager_id'] ?? null) && $data['manager_id'] !== '' ? $data['manager_id'] : null;
        if ($manager !== null && ! WorkspaceMember::query()->ofUser($manager)->exists()) {
            $errors['manager_id'] = 'Choose a member of this workspace.';
        }
        $accessories = array_values(array_unique(array_filter(array_map(
            fn ($a) => is_string($a) ? mb_substr(trim($a), 0, 80) : '',
            is_array($data['accessories'] ?? null) ? $data['accessories'] : [],
        ))));
        if (count($accessories) > 40) {
            $errors['accessories'] = 'At most 40 accessories.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $text = fn (string $key, int $max) => is_string($data[$key] ?? null) && trim($data[$key]) !== '' ? mb_substr(trim($data[$key]), 0, $max) : null;
        $fields = [
            'usage' => $usage,
            'approval_required' => filter_var($data['approval_required'] ?? true, FILTER_VALIDATE_BOOL),
            'department_ids' => $departments === [] ? null : $departments,
            'roles' => $roles === [] ? null : $roles,
            'min_minutes' => $min, 'max_minutes' => $max, 'advance_days' => $advance,
            'checkout_sheet_id' => $text('checkout_sheet_id', 64), 'return_sheet_id' => $text('return_sheet_id', 64),
            'accessories' => $accessories === [] ? null : $accessories,
            'licence_class' => $text('licence_class', 16),
            'extensions_allowed' => filter_var($data['extensions_allowed'] ?? true, FILTER_VALIDATE_BOOL),
            'temporary_custody' => filter_var($data['temporary_custody'] ?? false, FILTER_VALIDATE_BOOL),
            // ADR-0037 A10: one session at a time on these assets.
            'exclusive_use' => filter_var($data['exclusive_use'] ?? false, FILTER_VALIDATE_BOOL),
            'manager_id' => $manager,
            'notes' => $text('notes', 2000),
            'updated_by' => $by->id,
        ];

        return DB::transaction(function () use ($owner, $fields, $by) {
            $key = $owner instanceof ResourceCategory ? ['category_id' => $owner->id] : ['log_resource_id' => $owner->id];
            $policy = BookingPolicy::query()->firstOrNew($key);
            $created = ! $policy->exists;
            $policy->fill($fields);
            $changed = array_values(array_diff(array_keys($policy->getDirty()), ['updated_by']));
            $policy->save();
            if ($created || $changed !== []) {
                AuditTrail::record($created ? 'booking_policy.set' : 'booking_policy.changed', $owner, $by, [
                    'usage' => BookingPolicy::USAGES[$policy->usage], 'fields' => $created ? null : $changed,
                ]);
            }

            return $policy;
        });
    }

    /** Removes a rule: an asset falls back to its category's, a category to none. */
    public static function remove(ResourceCategory|LogResource $owner, User $by): void
    {
        abort_unless(self::configures(), 403, 'Only people who set booking rules change them.');
        $column = $owner instanceof ResourceCategory ? 'category_id' : 'log_resource_id';
        DB::transaction(function () use ($owner, $column, $by) {
            if (BookingPolicy::query()->where($column, $owner->id)->delete() > 0) {
                AuditTrail::record('booking_policy.removed', $owner, $by);
            }
        });
    }

    /**
     * Whether holds under this rule need a physical check-out and return
     * (phase 3): custody moves, an inspection or an accessory check is
     * asked for. A meeting room needs none: its booking completes at its end.
     */
    public static function needsHandover(?BookingPolicy $policy): bool
    {
        return $policy !== null && ($policy->temporary_custody || $policy->checkout_sheet_id !== null || $policy->return_sheet_id !== null
            || ($policy->accessories ?? []) !== [] || in_array($policy->usage, ['temporary', 'restricted'], true));
    }

    /** @return array<string, mixed> */
    public static function present(BookingPolicy $p): array
    {
        return [
            'id' => $p->id, 'usage' => $p->usage, 'usageLabel' => BookingPolicy::USAGES[$p->usage] ?? $p->usage,
            'approvalRequired' => $p->approval_required, 'departmentIds' => $p->department_ids ?? [], 'roles' => $p->roles ?? [],
            'minMinutes' => $p->min_minutes, 'maxMinutes' => $p->max_minutes, 'advanceDays' => $p->advance_days,
            'checkoutSheetId' => $p->checkout_sheet_id, 'returnSheetId' => $p->return_sheet_id,
            'accessories' => $p->accessories ?? [], 'licenceClass' => $p->licence_class,
            'extensionsAllowed' => $p->extensions_allowed, 'temporaryCustody' => $p->temporary_custody,
            'exclusiveUse' => $p->exclusive_use,
            'managerId' => $p->manager_id, 'notes' => $p->notes,
        ];
    }

    /** @return list<string> */
    public static function roleKeys(): array
    {
        static $keys = null;
        if ($keys === null) {
            $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
            $keys = array_values(array_map(fn (array $r) => (string) $r['key'], $catalog['roles'] ?? []));
        }

        return $keys;
    }

    /** @return array<string, string> role key → name */
    public static function roleNames(): array
    {
        $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
        $names = [];
        foreach ($catalog['roles'] ?? [] as $role) {
            $names[(string) $role['key']] = (string) ($role['name'] ?? $role['key']);
        }

        return $names;
    }
}
