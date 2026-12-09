<?php

namespace App\Platform;

use App\Models\ResourceType;
use App\Support\Settings;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Provisioning\ProvisionsTenants;

/**
 * Runs when the platform provisions an organization for Booking (POST
 * /booking/platform/tenants: a trial or subscription starts), inside the
 * tenant and a transaction. Safe to run again: settings someone already
 * changed and resource types already there are kept.
 */
class SetUpWorkspace implements ProvisionsTenants
{
    /**
     * The resource types every workspace starts with (ADR-0042): code =>
     * [name, kind, capacity mode, hours mode, rules, detail fields].
     */
    public const TYPES = [
        'meeting-room' => ['Meeting room', 'space', 'exclusive', 'within_hours', null, [['key' => 'floor', 'label' => 'Floor', 'type' => 'text']]],
        'vehicle' => ['Vehicle', 'asset', 'exclusive', 'pickup_return', ['max_duration_minutes' => 60 * 24 * 14], [['key' => 'plate_number', 'label' => 'Plate number', 'type' => 'text'], ['key' => 'seats_available', 'label' => 'Passenger seats', 'type' => 'number']]],
        'equipment' => ['Equipment', 'asset', 'pooled', 'pickup_return', ['max_duration_minutes' => 60 * 24 * 7], [['key' => 'model', 'label' => 'Model', 'type' => 'text']]],
    ];

    public function provision(Organization $organization): void
    {
        $settings = Settings::all();
        $defaults = Settings::defaults();
        $first = [];
        if ($settings['organization_name'] === $defaults['organization_name']) {
            $first['organization_name'] = $organization->displayName;
        }
        if ($settings['timezone'] === $defaults['timezone'] && $organization->timezone !== null) {
            $first['timezone'] = $organization->timezone;
        }
        if ($first !== []) {
            Settings::put($first);
        }

        $order = 0;
        foreach (self::TYPES as $code => [$name, $kind, $capacity, $hours, $rules, $fields]) {
            ResourceType::query()->firstOrCreate(['code' => $code], [
                'name' => $name,
                'kind' => $kind,
                'capacity_mode' => $capacity,
                'hours_mode' => $hours,
                'rules' => $rules,
                'fields' => $fields,
                'is_active' => true,
                'sort_order' => $order++,
            ]);
        }
    }
}
