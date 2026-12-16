<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Warning and critical bands for a sheet's number field (ADR-0037 A7),
 * for one asset, a type or category, or the whole sheet, with the
 * automatic actions a reading in them sets off.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $log_sheet_id
 * @property string $field
 * @property string|null $resource_id
 * @property string|null $resource_type
 * @property string|null $warn_min
 * @property string|null $warn_max
 * @property string|null $critical_min
 * @property string|null $critical_max
 * @property 'warning'|'critical' $act_on
 * @property list<string>|null $notify user ids
 * @property bool $maintenance
 * @property 'none'|'restricted'|'out_of_service' $restrict
 * @property bool $active
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read LogResource|null $resource
 */
class SheetThreshold extends Model
{
    use TenantModel;

    protected $table = 'log_sheet_thresholds';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['act_on' => 'critical', 'maintenance' => false, 'restrict' => 'none', 'active' => true];

    protected function casts(): array
    {
        return [
            'notify' => 'array',
            'maintenance' => 'boolean',
            'active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'resource_id');
    }
}
