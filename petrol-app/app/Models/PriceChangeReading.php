<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * The meter on a nozzle when its grade's price changed during an open shift.
 * Splits the attendant's interval into price periods.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $shift_id
 * @property string $nozzle_id
 * @property string $price_id
 * @property int $reading_milli
 * @property bool $estimated
 * @property string $recorded_by
 * @property CarbonImmutable $recorded_at
 */
class PriceChangeReading extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'reading_milli' => 'integer',
            'estimated' => 'boolean',
            'recorded_at' => 'datetime',
        ];
    }
}
