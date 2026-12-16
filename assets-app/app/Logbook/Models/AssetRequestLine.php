<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a request asks for: one asset, or a number from a category.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $request_id
 * @property string|null $log_resource_id
 * @property string|null $category_id
 * @property int $quantity
 * @property string|null $note
 * @property int $sort
 * @property-read LogResource|null $resource
 * @property-read ResourceCategory|null $category
 */
class AssetRequestLine extends Model
{
    use TenantModel;

    protected $table = 'log_asset_request_lines';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'sort' => 'integer'];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }

    /** @return BelongsTo<ResourceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ResourceCategory::class, 'category_id');
    }
}
