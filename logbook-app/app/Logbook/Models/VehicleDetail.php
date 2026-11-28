<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the system checks about a vehicle (ADR-0034 §13): a vehicle is an
 * asset in the register; this one row holds its registration number
 * (unique in the workspace), VIN, engine and fuel. Descriptive details
 * stay the asset's template fields.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $log_resource_id
 * @property string|null $registration_number
 * @property string|null $vin
 * @property string|null $engine_number
 * @property int|null $year
 * @property string|null $fuel_type diesel, petrol, electric, hybrid or other
 * @property string|null $tank_capacity_l decimal
 * @property string|null $transmission manual or automatic
 * @property int|null $odometer_at_registration
 * @property string|null $licence_class the driving licence class a driver needs
 * @property-read LogResource $resource
 */
class VehicleDetail extends Model
{
    use TenantModel;

    public const FUELS = ['diesel' => 'Diesel', 'petrol' => 'Petrol', 'electric' => 'Electric', 'hybrid' => 'Hybrid', 'other' => 'Other'];

    public const TRANSMISSIONS = ['manual' => 'Manual', 'automatic' => 'Automatic'];

    public const FIELDS = ['registration_number', 'vin', 'engine_number', 'year', 'fuel_type', 'tank_capacity_l', 'transmission', 'odometer_at_registration', 'licence_class'];

    protected $table = 'log_vehicle_details';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['year' => 'integer', 'odometer_at_registration' => 'integer', 'tank_capacity_l' => 'decimal:1'];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }
}
