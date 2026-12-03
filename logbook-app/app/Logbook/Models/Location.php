<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A place (Main office, Generator room), optionally inside another.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $parent_id
 * @property string $name
 * @property bool $active
 * @property string $kind site, building, office, store, room, other (ADR-0040 O1)
 * @property string|null $branch_id
 * @property string|null $department_id
 * @property string|null $code
 * @property string|null $office_type see OFFICE_TYPES
 * @property string|null $building
 * @property string|null $floor
 * @property string|null $room
 * @property string|null $responsible_person_id the responsible officer or storekeeper
 * @property string|null $description
 * @property-read Location|null $parent
 */
class Location extends Model
{
    use TenantModel;

    protected $table = 'log_locations';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['active' => true];

    public const KINDS = ['site' => 'Site', 'building' => 'Building', 'office' => 'Office', 'store' => 'Store', 'room' => 'Room', 'other' => 'Other place'];

    public const OFFICE_TYPES = [
        'administrative' => 'Administrative office', 'management' => 'Management office', 'finance' => 'Finance office', 'ict' => 'ICT office',
        'shared' => 'Shared office', 'meeting' => 'Meeting room', 'conference' => 'Conference room', 'training' => 'Training room',
        'server' => 'Server room', 'reception' => 'Reception', 'technical' => 'Technical room', 'other' => 'Other',
    ];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** @return BelongsTo<Person, $this> the responsible officer or storekeeper (ADR-0040) */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'responsible_person_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'parent_id');
    }

    /** "Main office › Generator room". */
    public function path(): string
    {
        $names = [$this->name];
        $at = $this->parent;
        $guard = 0;
        while ($at !== null && $guard++ < 8) {
            array_unshift($names, $at->name);
            $at = $at->parent;
        }

        return implode(' › ', $names);
    }
}
