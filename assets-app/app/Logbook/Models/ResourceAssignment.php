<?php

namespace App\Logbook\Models;

use App\Logbook\Departments;
use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person an asset is assigned to, for a run of days (ADR-0032 §3): a
 * vehicle's driver. Set by managers; ended, never deleted.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $log_resource_id
 * @property string|null $user_id the person signing in; null for a custodian without an account
 * @property string $role custodian (accountable, one at a time) or operator (may use it)
 * @property string|null $person_id a custodian without a login (ADR-0034)
 * @property string|null $department_id a custodian department (Central's)
 * @property string|null $location_id a custodian location
 * @property string|null $condition the asset's condition when handed over
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on inclusive; null: open
 * @property string|null $note
 * @property string|null $allocation_type individual, shared, temporary, replacement (custodian rows)
 * @property string|null $policy_exception_id the exception it was allocated under (ADR-0039)
 * @property CarbonImmutable|null $flagged_at set when that exception expired or was revoked
 * @property string|null $flag_reason
 * @property CarbonImmutable|null $expected_return_on when custody is due back (ADR-0039 A2)
 * @property string|null $assignment_type staff, office, store (unallocated), location (a site or other place) or department (ADR-0040 O3)
 * @property string|null $accountable_person_id who answers for office or store custody (not personal allocation)
 * @property string $created_by
 * @property CarbonImmutable|null $ended_at
 * @property string|null $ended_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read LogResource $resource
 * @property-read User|null $user
 * @property-read Person|null $person
 * @property-read Location|null $location
 * @property-read Person|null $accountable
 * @property-read User $creator
 */
class ResourceAssignment extends Model
{
    use TenantModel;

    protected $table = 'log_resource_assignments';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'ended_at' => 'immutable_datetime',
            'flagged_at' => 'immutable_datetime',
            'expected_return_on' => 'immutable_date',
        ];
    }

    /** Covers the day (Y-m-d, workspace time). */
    public function covers(string $day): bool
    {
        return $this->starts_on->toDateString() <= $day && ($this->ends_on === null || $this->ends_on->toDateString() >= $day);
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** Who or what holds it: a person's name, a department, a location. */
    public function holder(): string
    {
        return match (true) {
            $this->user_id !== null => $this->user->name ?? 'A former member',
            $this->person_id !== null => $this->person->name ?? 'A removed person',
            $this->department_id !== null => Departments::names()[$this->department_id] ?? 'A removed department',
            default => $this->location?->path() ?? 'A removed location',
        };
    }

    /** @return BelongsTo<Person, $this> */
    public function accountable(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'accountable_person_id');
    }

    public const ASSIGNMENT_TYPES = ['staff' => 'Staff', 'office' => 'Office', 'store' => 'In store (unallocated)', 'location' => 'At a place', 'department' => 'Department'];

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
