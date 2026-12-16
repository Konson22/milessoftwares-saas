<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The second level of classification (ADR-0040 O2): category → subcategory
 * → individual assets. Its specification fields add to (or override, by
 * name) the category's.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $category_id
 * @property string $name
 * @property string|null $code
 * @property string|null $description
 * @property list<array<string, mixed>>|null $fields
 * @property int|null $maintenance_interval_days
 * @property bool $active
 * @property int $sort
 * @property-read ResourceCategory $category
 */
class ResourceSubcategory extends Model
{
    use TenantModel;

    protected $table = 'log_resource_subcategories';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['fields' => 'array', 'active' => 'boolean', 'sort' => 'integer', 'maintenance_interval_days' => 'integer'];
    }

    /** @return BelongsTo<ResourceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ResourceCategory::class, 'category_id');
    }
}
