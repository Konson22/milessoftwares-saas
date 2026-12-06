<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A station's tanker or truck that carries fuel to customers.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $name
 * @property string $plate
 * @property int|null $capacity_milli
 * @property string|null $driver_id
 * @property bool $active
 * @property string|null $notes
 */
class DeliveryVehicle extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'capacity_milli' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Attendant, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Attendant::class, 'driver_id');
    }
}
