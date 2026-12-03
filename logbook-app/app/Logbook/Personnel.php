<?php

namespace App\Logbook;

use App\Logbook\Models\Person;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\Api\Position;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Personnel profiles (ADR-0033 D1).
 *
 * - Every person at work has at most one profile: a member's is made the
 *   first time someone opens it, a person without an account is added by
 *   a people manager. An account is linked once and never moved to another
 *   profile, so records stay with the person who wrote them.
 * - Departments and positions are Central's, chosen by id. A people
 *   manager for some departments sees and keeps the profiles in them.
 * - Profiles are never deleted: someone who leaves is marked so, and their
 *   history stays attributed to them.
 */
final class Personnel
{
    public const PERMISSION = 'logbook.people.manage';

    /** @return Builder<Person> */
    public static function visible(?Member $member = null): Builder
    {
        $member ??= Member::current();
        // ADR-0040: organization managers see the staff of the branches they reach.
        if (Organization::manages($member)) {
            $branches = MemberScopes::branches($member);

            return $branches === null ? Person::query() : Person::query()->where(fn (Builder $q) => $q->whereIn('branch_id', $branches)->orWhereNull('branch_id'));
        }
        $reach = $member->reach(self::PERMISSION);

        return $reach === null ? Person::query() : Person::query()->whereIn('department_id', $reach);
    }

    /** Who adds and changes staff records: people managers and organization managers. */
    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::PERMISSION) || Organization::manages($member);
    }

    /** The member's profile, made on first use (in their department, when one is known). */
    public static function forMember(string $userId, string $name, ?string $email, ?string $departmentId, User $by): Person
    {
        return DB::transaction(function () use ($userId, $name, $email, $departmentId, $by) {
            $existing = Person::query()->where('user_id', $userId)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }
            $person = Person::query()->create([
                'user_id' => $userId, 'name' => mb_substr($name, 0, 160), 'email' => $email, 'department_id' => $departmentId,
                'created_by' => $by->id, 'updated_by' => $by->id,
            ]);
            AuditTrail::record('person.created', $person, $by, ['account' => true]);

            return $person;
        });
    }

    /**
     * A person without an account.
     *
     * @param  array<string, mixed>  $data  validated by rules()
     */
    public static function add(array $data, User $by): Person
    {
        self::checkDepartment($data['department_id'] ?? null);

        return DB::transaction(function () use ($data, $by) {
            $person = Person::query()->create([...self::fields($data), 'created_by' => $by->id, 'updated_by' => $by->id]);
            AuditTrail::record('person.created', $person, $by, ['account' => false]);

            return $person;
        });
    }

    /** @param  array<string, mixed>  $data  validated by rules() */
    public static function update(Person $person, array $data, User $by): Person
    {
        self::checkDepartment($data['department_id'] ?? null);
        if (($data['supervisor_id'] ?? null) === $person->id) {
            throw ValidationException::withMessages(['supervisor_id' => 'A person cannot be their own supervisor.']);
        }
        if (($data['supervisor_id'] ?? null) !== null && self::supervises($person->id, (string) $data['supervisor_id'])) {
            throw ValidationException::withMessages(['supervisor_id' => 'This would make a loop: the chosen supervisor reports to this person.']);
        }

        return DB::transaction(function () use ($person, $data, $by) {
            $before = $person->only(['name', 'employee_id', 'email', 'phone', 'department_id', 'position_id', 'supervisor_id', 'employment_status', 'branch_id', 'office_id', 'job_title']);
            $person->fill([...self::fields($data), 'updated_by' => $by->id]);
            $changed = array_keys(array_diff_assoc(array_map('strval', $person->only(array_keys($before))), array_map('strval', $before)));
            $licence = $person->isDirty(['licence_classes', 'licence_expires_on']);
            $person->save();
            if ($changed !== []) {
                AuditTrail::record('person.updated', $person, $by, ['fields' => $changed]);
            }
            if ($licence) {
                AuditTrail::record('person.licence_changed', $person, $by, [
                    'classes' => implode(', ', $person->licence_classes ?? []) ?: null, 'expires' => $person->licence_expires_on?->toDateString(),
                ]);
            }
            if (in_array('department_id', $changed, true)) {
                $names = Departments::names();
                AuditTrail::record('person.department_changed', $person, $by, [
                    'from' => $names[$before['department_id'] ?? ''] ?? null, 'to' => $names[$person->department_id ?? ''] ?? null,
                ]);
            }
            if (in_array('employment_status', $changed, true)) {
                AuditTrail::record('person.status_changed', $person, $by, ['from' => $before['employment_status'], 'to' => $person->employment_status]);
            }

            return $person;
        });
    }

    /**
     * Gives a person added without an account the account they now have.
     * Refused when the account already has a profile: two profiles are
     * never merged silently.
     */
    public static function linkAccount(Person $person, string $userId, User $by): Person
    {
        if ($person->user_id !== null) {
            throw ValidationException::withMessages(['user_id' => 'This profile already has an account.']);
        }
        if (Person::query()->where('user_id', $userId)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'This account already has its own profile.']);
        }
        $person->forceFill(['user_id' => $userId, 'updated_by' => $by->id])->save();
        AuditTrail::record('person.account_linked', $person, $by);

        return $person;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(?Person $person = null): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'employee_id' => ['nullable', 'string', 'max:40', Rule::unique('log_people', 'employee_id')
                ->where('organization_id', app(CurrentTenant::class)->require()->id)->ignore($person?->id)],
            'email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'],
            'department_id' => ['nullable', 'uuid', Rule::in(array_keys(Departments::names()))],
            'position_id' => ['nullable', 'uuid', Rule::in(array_map(fn (Position $p) => $p->id, self::positions()))],
            'supervisor_id' => ['nullable', 'uuid', Rule::exists('log_people', 'id')->where('organization_id', app(CurrentTenant::class)->require()->id)],
            'employment_status' => ['required', Rule::in(Person::STATUSES)],
            'notes' => ['nullable', 'string', 'max:2000'],
            // ADR-0036 D3: driving licence classes, comma separated, and when the licence expires.
            'licence_classes' => ['nullable', 'string', 'max:120'],
            'licence_expires_on' => ['nullable', 'date'],
            // ADR-0040 O1: where they work. Moving them never moves their assets (brief §8).
            'branch_id' => ['nullable', 'uuid', Rule::exists('log_branches', 'id')->where('organization_id', app(CurrentTenant::class)->require()->id)],
            'office_id' => ['nullable', 'uuid', Rule::exists('log_locations', 'id')->where('organization_id', app(CurrentTenant::class)->require()->id)],
            'job_title' => ['nullable', 'string', 'max:120'],
            'started_on' => ['nullable', 'date_format:Y-m-d'],
            'ended_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:started_on'],
        ];
    }

    /** @return list<Position> Central's positions (job titles); none when Central cannot be reached. */
    public static function positions(): array
    {
        try {
            return app(PlatformApi::class)->positions(app(CurrentTenant::class)->require()->id);
        } catch (NotVisible|PlatformUnavailable) {
            return [];
        }
    }

    /** @return array<string, string> position id => title */
    public static function positionNames(): array
    {
        $out = [];
        foreach (self::positions() as $position) {
            $out[$position->id] = $position->title;
        }

        return $out;
    }

    /** A people manager for some departments keeps only the profiles in them. */
    private static function checkDepartment(?string $departmentId): void
    {
        // ADR-0040: organization managers are limited by branch, checked by the caller.
        if (Organization::manages()) {
            return;
        }
        $reach = Member::current()->reach(self::PERMISSION);
        if ($reach !== null && ! in_array($departmentId, $reach, true)) {
            throw ValidationException::withMessages(['department_id' => 'Choose one of the departments you look after.']);
        }
    }

    /** Whether $personId is above $candidateId in the reporting line. */
    private static function supervises(string $personId, string $candidateId): bool
    {
        $seen = [];
        $current = $candidateId;
        while ($current !== null && ! isset($seen[$current])) {
            if ($current === $personId) {
                return true;
            }
            $seen[$current] = true;
            $current = Person::query()->whereKey($current)->value('supervisor_id');
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function fields(array $data): array
    {
        $text = fn (string $key) => isset($data[$key]) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;

        return [
            'name' => trim((string) $data['name']),
            'employee_id' => $text('employee_id'),
            'email' => $text('email'),
            'phone' => $text('phone'),
            'department_id' => $text('department_id'),
            'position_id' => $text('position_id'),
            'supervisor_id' => $text('supervisor_id'),
            'employment_status' => $data['employment_status'] ?? 'active',
            'notes' => $text('notes'),
            // Only when sent, so other callers never wipe a licence.
            ...(array_key_exists('licence_classes', $data) ? ['licence_classes' => self::classes($data['licence_classes'])] : []),
            ...(array_key_exists('licence_expires_on', $data) ? ['licence_expires_on' => $text('licence_expires_on')] : []),
            // ADR-0040 O1: only when sent, so older forms keep what is there.
            ...array_intersect_key([
                'branch_id' => $text('branch_id'), 'office_id' => $text('office_id'), 'job_title' => $text('job_title'),
                'started_on' => $text('started_on'), 'ended_on' => $text('ended_on'),
            ], array_flip(array_keys(array_intersect_key($data, array_flip(['branch_id', 'office_id', 'job_title', 'started_on', 'ended_on']))))),
        ];
    }

    /** @return list<string>|null "b, C1" as ["B", "C1"]. */
    private static function classes(mixed $value): ?array
    {
        $parts = is_array($value) ? $value : explode(',', (string) $value);
        $classes = array_values(array_unique(array_filter(array_map(fn ($c) => mb_substr(strtoupper(str_replace(' ', '', (string) $c)), 0, 16), $parts))));

        return $classes === [] ? null : $classes;
    }
}
