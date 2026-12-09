<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Miles\PlatformClient\Access\CurrentAccess;
use Miles\PlatformClient\Api\EffectiveAccess;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformRefused;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * The workspace's Booking people and what each may do, as the platform
 * keeps them. People sign in, get roles and lose access in the workspace
 * (Central); Booking only reads that:
 *  - the signed-in person's access comes with the request (platform.access);
 *  - anyone else's (an organizer, a resource's managers) is asked of the
 *    platform, which caches it for up to a minute;
 *  - the list of people to choose from (organizers, resource managers) is the
 *    application's members, mirrored into users so bookings can point at
 *    them.
 *
 * One instance per request (scoped binding): answers are kept for the
 * request only.
 */
final class People
{
    /** @var array<string, EffectiveAccess|null> by subject */
    private array $access = [];

    /** @var Collection<int, User>|null */
    private ?Collection $members = null;

    /** @var array<string, list<string>> role names, by subject */
    private array $roles = [];

    /**
     * Booking permissions (without "booking.") the person holds in the
     * current workspace; every one for the organization's owner, none for
     * someone the platform does not let in.
     *
     * @return list<string>
     */
    public static function permissionsOf(User $user): array
    {
        $access = app(self::class)->accessOf($user->id);

        if ($access === null || ! $access->allowed) {
            return [];
        }

        $known = array_keys(Permissions::all());
        if ($access->isOwner) {
            return $known;
        }

        $held = [];
        foreach ($access->roles as $role) {
            foreach ($role['permissions'] as $permission) {
                if (str_starts_with($permission, 'booking.')) {
                    $held[] = substr($permission, strlen('booking.'));
                }
            }
        }

        return array_values(array_intersect($known, array_unique($held)));
    }

    /** Whether the platform still lets the person into Booking here. */
    public static function canUseBooking(User $user): bool
    {
        return app(self::class)->accessOf($user->id)->allowed ?? false;
    }

    public static function forget(string $subject): void
    {
        unset(app(self::class)->access[$subject]);
    }

    public function accessOf(string $subject): ?EffectiveAccess
    {
        if (array_key_exists($subject, $this->access)) {
            return $this->access[$subject];
        }

        $current = app(CurrentAccess::class)->get();
        $tenant = app(CurrentTenant::class)->get();

        if ($current !== null && $current->subject === $subject && ($tenant === null || $current->organizationId === $tenant->id)) {
            return $this->access[$subject] = $current;
        }

        if ($tenant === null) {
            return $this->access[$subject] = null;
        }

        try {
            return $this->access[$subject] = app(PlatformApi::class)->effectiveAccess($tenant->id, $subject);
        } catch (NotVisible|PlatformRefused|PlatformUnavailable) {
            return $this->access[$subject] = null;
        }
    }

    /**
     * The people who may use Booking in this workspace (a live role here and
     * sign-in not disabled), as local users, by name. Rows are created or
     * refreshed from the platform's list, so anyone listed can be chosen as
     * an organizer or resource manager before their first sign-in. Empty when
     * the platform cannot be reached.
     *
     * @return Collection<int, User>
     */
    public static function all(): Collection
    {
        return app(self::class)->members ??= app(self::class)->load();
    }

    /**
     * The names of the Booking roles the person holds in the workspace.
     *
     * @return list<string>
     */
    public static function roleNames(string $subject): array
    {
        self::all();

        return app(self::class)->roles[$subject] ?? [];
    }

    /**
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_values(self::all()->pluck('id')->all());
    }

    /**
     * @return Collection<int, User>
     */
    private function load(): Collection
    {
        $tenant = app(CurrentTenant::class)->require();

        try {
            $rows = app(PlatformApi::class)->applicationMembers($tenant->id);
        } catch (NotVisible|PlatformRefused|PlatformUnavailable) {
            return new Collection;
        }

        $users = new Collection;
        foreach ($rows as $row) {
            if ($row['membership_status'] !== 'active' || $row['application_access'] !== 'active') {
                continue;
            }

            $user = User::query()->find($row['sub']) ?? (new User)->forceFill(['id' => $row['sub']]);
            $user->name = $row['name'];
            if ($user->email === null && str_contains($row['sign_in_name'], '@')) {
                $user->email = strtolower($row['sign_in_name']);
            }
            if ($user->isDirty() || ! $user->exists) {
                $user->save();
            }
            $users->push($user);
            $this->roles[$user->id] = array_values(array_unique(array_map(fn (array $role) => $role['name'], $row['roles'])));
        }

        return $users->sortBy(fn (User $user) => mb_strtolower($user->name))->values();
    }
}
