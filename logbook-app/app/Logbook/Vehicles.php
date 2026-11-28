<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\VehicleDetail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Vehicle details (ADR-0034 §13): a vehicle is an asset in the one
 * register; this keeps what the system checks about it. Sent by the asset
 * form as `vehicle[...]`; an asset outside the Vehicles category keeps no
 * vehicle row.
 */
final class Vehicles
{
    /**
     * The validated `vehicle` input, or null when the form sent none.
     *
     * @return array<string, mixed>|null
     */
    public static function input(Request $request, ?LogResource $resource = null): ?array
    {
        if (! is_array($request->input('vehicle'))) {
            return null;
        }
        $vehicle = $request->input('vehicle');
        foreach (['registration_number', 'vin'] as $key) {
            if (is_string($vehicle[$key] ?? null)) {
                $vehicle[$key] = strtoupper(preg_replace('/\s+/', ' ', trim($vehicle[$key])) ?? '');
            }
        }
        $request->merge(['vehicle' => $vehicle]);
        $organizationId = app(CurrentTenant::class)->require()->id;
        $ignore = $resource?->vehicle?->id;
        $data = $request->validate([
            'vehicle.registration_number' => ['nullable', 'string', 'max:24',
                Rule::unique('log_vehicle_details', 'registration_number')->where('organization_id', $organizationId)->ignore($ignore)],
            'vehicle.vin' => ['nullable', 'string', 'max:32',
                Rule::unique('log_vehicle_details', 'vin')->where('organization_id', $organizationId)->ignore($ignore)],
            'vehicle.engine_number' => ['nullable', 'string', 'max:40'],
            'vehicle.year' => ['nullable', 'integer', 'min:1900', 'max:'.((int) date('Y') + 1)],
            'vehicle.fuel_type' => ['nullable', Rule::in(array_keys(VehicleDetail::FUELS))],
            'vehicle.tank_capacity_l' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'vehicle.transmission' => ['nullable', Rule::in(array_keys(VehicleDetail::TRANSMISSIONS))],
            'vehicle.odometer_at_registration' => ['nullable', 'integer', 'min:0', 'max:99999999'],
            'vehicle.licence_class' => ['nullable', 'string', 'max:16'],
        ], [
            'vehicle.registration_number.unique' => 'Another vehicle has this registration number.',
            'vehicle.vin.unique' => 'Another vehicle has this VIN.',
        ]);

        $out = [];
        foreach (VehicleDetail::FIELDS as $key) {
            $value = $data['vehicle'][$key] ?? null;
            $out[$key] = $value === '' ? null : $value;
        }

        return $out;
    }

    /** @param  array<string, mixed>|null  $data */
    public static function save(LogResource $resource, ?array $data, User $by): void
    {
        if ($data === null || ! self::isVehicle($resource)) {
            return;
        }
        $row = $resource->vehicle()->firstOrNew();
        $before = $row->exists ? $row->only(VehicleDetail::FIELDS) : [];
        $row->fill($data);
        if (! $row->isDirty() && $row->exists) {
            return;
        }
        $row->log_resource_id = $resource->id;
        $row->save();
        $changed = array_keys(array_diff_assoc(array_map('strval', $row->only(VehicleDetail::FIELDS)), array_map('strval', $before + array_fill_keys(VehicleDetail::FIELDS, null))));
        AuditTrail::record('resource.vehicle_details', $resource, $by, ['fields' => $changed]);
        $resource->unsetRelation('vehicle');
    }

    public static function isVehicle(LogResource $resource): bool
    {
        return $resource->category_id !== null
            && ResourceCategory::query()->whereKey($resource->category_id)->value('key') === 'vehicles';
    }

    /** @return array<string, mixed>|null for the asset form */
    public static function formRow(LogResource $resource): ?array
    {
        $vehicle = $resource->vehicle;

        return $vehicle === null ? null : [
            'registrationNumber' => $vehicle->registration_number, 'vin' => $vehicle->vin, 'engineNumber' => $vehicle->engine_number,
            'year' => $vehicle->year, 'fuelType' => $vehicle->fuel_type, 'tankCapacityL' => $vehicle->tank_capacity_l,
            'transmission' => $vehicle->transmission, 'odometerAtRegistration' => $vehicle->odometer_at_registration,
            'licenceClass' => $vehicle->licence_class,
        ];
    }

    /**
     * The registration and acquisition details for the asset page.
     *
     * @return array<string, mixed>
     */
    public static function assetRow(LogResource $resource): array
    {
        return [
            'barcode' => $resource->barcode,
            'ownership' => LogResource::OWNERSHIP[$resource->ownership_type ?? ''] ?? null,
            'purchaseCost' => $resource->purchase_cost, 'purchaseCurrency' => $resource->purchase_currency,
            'supplier' => $resource->supplier, 'purchaseReference' => $resource->purchase_reference,
            'warrantyExpiresOn' => $resource->warranty_expires_on?->toDateString(),
            'usefulLifeMonths' => $resource->useful_life_months,
            'commissionedOn' => $resource->commissioned_on?->toDateString(),
            'condition' => $resource->condition,
            'lifecycleStage' => $resource->lifecycle_stage,
            'isVehicle' => self::isVehicle($resource),
            'vehicle' => self::formRow($resource),
        ];
    }
}
