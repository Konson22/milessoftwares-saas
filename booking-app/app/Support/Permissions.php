<?php

namespace App\Support;

use Miles\PlatformClient\Api\EffectiveAccess;

/**
 * Booking's permissions, by key without the "booking." prefix, with what
 * each allows (config/booking.php). The platform catalog
 * (platform/catalog.json) publishes the same keys as booking.<key> and the
 * roles that bundle them; roles are given in the workspace, never here.
 */
final class Permissions
{
    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        /** @var array<string, array<string, string>> $groups */
        $groups = config('booking.permissions');

        return array_merge(...array_values($groups));
    }

    /**
     * Role names by key, from the catalog Booking publishes.
     *
     * @return array<string, string>
     */
    public static function roles(): array
    {
        static $roles = null;

        if ($roles === null) {
            $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
            $roles = [];
            foreach (is_array($catalog['roles'] ?? null) ? $catalog['roles'] : [] as $role) {
                $roles[(string) $role['key']] = (string) $role['name'];
            }
        }

        return $roles;
    }

    /** What the person is in Booking, in words: their roles, or owner. */
    public static function roleLabel(?EffectiveAccess $access): ?string
    {
        if ($access === null) {
            return null;
        }

        $names = array_values(array_filter(array_map(fn (string $key) => self::roles()[$key] ?? null, $access->roleKeys())));
        if ($names !== []) {
            return implode(', ', $names);
        }

        return $access->isOwner ? 'Workspace owner' : null;
    }
}
