<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many assets of a category one employee may hold at once (ADR-0039 D5, D6).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $category_id
 * @property string|null $subcategory_id ADR-0040 O2: one subcategory only
 * @property string $name
 * @property string $scope_type organization, branch or department
 * @property string|null $scope_id
 * @property string|null $position_id
 * @property int $max_active
 * @property bool $allow_exceptions
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to inclusive; null: open
 * @property int $version
 * @property string|null $replaces_id
 * @property string|null $notes
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property-read ResourceCategory $category
 */
class AllocationRule extends Model
{
    use TenantModel;

    public const SCOPES = ['organization' => 'Whole organization', 'branch' => 'Branch', 'department' => 'Department'];

    protected $table = 'log_allocation_rules';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'max_active' => 'integer',
            'allow_exceptions' => 'boolean',
            'effective_from' => 'immutable_date',
            'effective_to' => 'immutable_date',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<ResourceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ResourceCategory::class, 'category_id');
    }

    public function inForceOn(string $day): bool
    {
        return $this->effective_from->toDateString() <= $day
            && ($this->effective_to === null || $this->effective_to->toDateString() >= $day);
    }
}
