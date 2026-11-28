<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A preventive maintenance plan (ADR-0034 decision 6): every so many
 * days and/or so much usage on the odometer or hour meter; the first to
 * come due opens one maintenance record for that cycle.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $resource_id
 * @property string $title
 * @property string|null $description
 * @property int|null $interval_days
 * @property string|null $interval_usage
 * @property string|null $usage_measure
 * @property int $lead_days
 * @property string|null $lead_usage
 * @property CarbonImmutable|null $last_done_on
 * @property string|null $last_done_reading
 * @property string $priority
 * @property bool $take_out_of_service
 * @property bool $active
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read LogResource $resource
 */
class MaintenancePlan extends Model
{
    use TenantModel;

    protected $table = 'log_maintenance_plans';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['lead_days' => 7, 'priority' => 'normal', 'take_out_of_service' => false, 'active' => true];

    protected function casts(): array
    {
        return [
            'interval_days' => 'integer',
            'lead_days' => 'integer',
            'interval_usage' => 'decimal:1',
            'lead_usage' => 'decimal:1',
            'last_done_reading' => 'decimal:1',
            'last_done_on' => 'immutable_date',
            'take_out_of_service' => 'boolean',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'resource_id');
    }
}
