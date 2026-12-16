<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * One priced item of a framework agreement (ADR-0044 Phase 6).
 *
 * @property string $id
 * @property string $framework_agreement_id
 * @property int $line_no
 * @property string $kind goods or service
 * @property string $item_type product, accessory, consumable, installation, training or service
 * @property string $description
 * @property string|null $specification
 * @property string|null $unit
 * @property int $unit_price_minor
 * @property array<string, string>|null $attributes
 * @property string|null $parent_item_id
 * @property bool $recommended
 * @property bool $active
 */
class FrameworkItem extends Model
{
    use TenantModel;

    public const ITEM_TYPES = ['product', 'accessory', 'consumable', 'installation', 'training', 'service'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['line_no' => 'integer', 'unit_price_minor' => 'integer', 'attributes' => 'array', 'recommended' => 'boolean', 'active' => 'boolean'];
    }
}
