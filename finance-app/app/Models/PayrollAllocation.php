<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One share of a person's pay and where it is charged, from a date (RFQ 5.9.10).
 *
 * @property string $id
 * @property string $employee_id
 * @property string|null $cost_centre_id
 * @property string|null $project_id
 * @property string|null $grant_id
 * @property int $percent_bp share in basis points: 10000 is the whole
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 */
class PayrollAllocation extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['effective_from' => 'immutable_date', 'effective_to' => 'immutable_date', 'percent_bp' => 'integer'];
    }
}
