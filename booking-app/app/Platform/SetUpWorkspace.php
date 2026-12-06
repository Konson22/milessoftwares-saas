<?php

namespace App\Platform;

use App\Models\Equipment;
use App\Support\Settings;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Provisioning\ProvisionsTenants;

/**
 * Runs when the platform provisions an organization for Booking (POST
 * /booking/platform/tenants: a trial or subscription starts), inside the
 * tenant and a transaction. Safe to run again: settings someone already
 * changed and equipment already there are kept.
 */
class SetUpWorkspace implements ProvisionsTenants
{
    /** The standard equipment catalog every workspace starts with: code => [name, countable]. */
    public const EQUIPMENT = [
        'projector' => ['Projector', false],
        'sound-system' => ['Sound system', false],
        'microphone' => ['Microphones', true],
        'video-conference' => ['Video conferencing equipment', false],
        'display-screen' => ['Television / display screen', false],
        'whiteboard' => ['Whiteboard', false],
        'internet' => ['Internet connectivity', false],
        'air-conditioning' => ['Air conditioning', false],
        'conference-furniture' => ['Conference furniture', false],
        'flip-chart' => ['Flip chart', true],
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

        foreach (self::EQUIPMENT as $code => [$name, $countable]) {
            Equipment::query()->firstOrCreate(['code' => $code], ['name' => $name, 'countable' => $countable, 'is_active' => true]);
        }
    }
}
