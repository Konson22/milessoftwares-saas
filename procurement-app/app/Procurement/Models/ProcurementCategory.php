<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A procurement category or subcategory of one organization (ADR-0041 D7).
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $parent_id
 * @property string $name
 * @property string $name_key
 * @property string $parent_key
 * @property string|null $code
 * @property string $kind goods, services, works or mixed
 * @property string|null $description
 * @property bool $active
 * @property bool $needs_review created from a supplier's free-text category; check it
 * @property int $sort
 * @property-read ProcurementCategory|null $parent
 */
class ProcurementCategory extends Model
{
    use TenantModel;

    public const KINDS = ['goods' => 'Goods', 'services' => 'Services', 'works' => 'Works', 'mixed' => 'Goods and services'];

    protected $table = 'procurement_categories';

    protected $guarded = ['id', 'organization_id'];

    /** @return BelongsTo<ProcurementCategory, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** "ICT equipment › Laptops". */
    public function path(): string
    {
        return $this->parent !== null ? $this->parent->name.' › '.$this->name : $this->name;
    }

    protected function casts(): array
    {
        return ['active' => 'boolean', 'needs_review' => 'boolean'];
    }
}
