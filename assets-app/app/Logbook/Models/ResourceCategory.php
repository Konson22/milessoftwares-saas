<?php

namespace App\Logbook\Models;

use App\Logbook\Classification;
use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An asset category (Vehicles, Generators…), kept per workspace. Never
 * deleted: switched off instead, so assets keep naming it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $key the default it started as (vehicles, generators…), null for the workspace's own
 * @property string $name
 * @property string|null $description
 * @property list<string>|null $types the types suggested in it (Car, Pickup…)
 * @property int $sort
 * @property bool $active
 * @property string|null $code ADR-0040 O2
 * @property string|null $icon
 * @property list<array<string, mixed>>|null $fields default specification fields every subcategory inherits
 */
class ResourceCategory extends Model
{
    use TenantModel;

    protected $table = 'log_resource_categories';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['active' => true, 'sort' => 0];

    /** ADR-0040 O2: the category's type names exist as subcategories. */
    protected static function booted(): void
    {
        static::saved(function (ResourceCategory $category) {
            if ($category->wasRecentlyCreated || $category->wasChanged('types')) {
                Classification::syncTypes($category);
            }
        });
    }

    protected function casts(): array
    {
        return ['active' => 'boolean', 'sort' => 'integer', 'types' => 'array', 'fields' => 'array'];
    }

    /** @return HasMany<LogResource, $this> */
    public function resources(): HasMany
    {
        return $this->hasMany(LogResource::class, 'category_id');
    }
}
