<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A personnel profile (ADR-0033 D1): a person at work in the workspace,
 * with a Miles Softwares account (`user_id`) or without one. Central keeps
 * identity, membership, departments and positions; this keeps the rest.
 *
 * @property string|null $branch_id ADR-0040 O1
 * @property string|null $office_id
 * @property string|null $job_title
 * @property string|null $photo_path
 * @property CarbonImmutable|null $started_on
 * @property CarbonImmutable|null $ended_on
 * @property string $id
 * @property string $organization_id
 * @property string|null $user_id
 * @property string $name
 * @property string|null $employee_id
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $department_id
 * @property string|null $position_id
 * @property string|null $supervisor_id
 * @property string $employment_status
 * @property string|null $notes
 * @property list<string>|null $licence_classes driving licence classes held (ADR-0036 D3)
 * @property CarbonImmutable|null $licence_expires_on
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property-read Person|null $supervisor
 * @property-read Location|null $office
 */
class Person extends Model
{
    use TenantModel;

    /** ADR-0040 O1: the brief's employment statuses ("left" kept for older records). */
    public const STATUSES = ['active', 'inactive', 'on_leave', 'suspended', 'resigned', 'terminated', 'retired', 'left'];

    public const LABELS = [
        'active' => 'Active', 'inactive' => 'Inactive', 'on_leave' => 'On leave', 'suspended' => 'Suspended',
        'resigned' => 'Resigned', 'terminated' => 'Terminated', 'retired' => 'Retired', 'left' => 'Left',
    ];

    /** Not issued anything new, not offered as a custodian (brief §5, §8). */
    public const INACTIVE = ['inactive', 'suspended', 'resigned', 'terminated', 'retired', 'left'];

    /** Gone from the organization: their assets are to be returned. */
    public const GONE = ['resigned', 'terminated', 'retired', 'left'];

    protected $table = 'log_people';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['licence_classes' => 'array', 'licence_expires_on' => 'immutable_date', 'started_on' => 'immutable_date', 'ended_on' => 'immutable_date'];
    }

    /**
     * Holds a valid licence of this class on the day (ADR-0036 D3). Classes
     * are compared as written, ignoring case and spaces.
     */
    public function licensedFor(string $class, string $day): bool
    {
        $norm = fn (string $c) => strtoupper(str_replace(' ', '', $c));
        $held = array_map($norm, $this->licence_classes ?? []);

        return in_array($norm($class), $held, true) && ($this->licence_expires_on === null || $this->licence_expires_on->toDateString() >= $day);
    }

    /** @return BelongsTo<Person, $this> */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'supervisor_id');
    }

    /** Whether the person signs in: only then can they submit, review or approve. */
    /** @return BelongsTo<Location, $this> */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'office_id');
    }

    public function hasAccount(): bool
    {
        return $this->user_id !== null;
    }
}
