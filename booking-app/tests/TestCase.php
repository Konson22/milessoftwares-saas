<?php

namespace Tests;

use App\Models\User;
use App\Support\People;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Http\Middleware\RequirePlatformAccess;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Miles\PlatformClient\Testing\InteractsWithPlatform;

/**
 * Every test runs in the "acme" workspace of a fake platform: requests to
 * '/bookings' go to http://acme.milesoftwares.test/booking/bookings, setup
 * code runs inside the tenant, and people get Booking's catalog roles
 * (platform/catalog.json) through the platform's grants.
 */
abstract class TestCase extends BaseTestCase
{
    use InteractsWithPlatform;
    use RefreshDatabase;

    protected string $workspace = 'acme';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();

        $organization = $this->platform()->organization($this->workspace);
        app(CurrentTenant::class)->set(Organization::fromArray($organization));
        $this->withSession([RequirePlatformAccess::SESSION_TENANT => $organization['id']]);
    }

    /**
     * Someone with one of Booking's roles in the workspace: administrator,
     * resource_manager, staff or guest (catalog role booking_<role>).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $this->giveRole($user, $role);

        return $user;
    }

    /** Replaces the person's Booking role in the workspace. */
    protected function giveRole(User $user, string $role): void
    {
        $key = 'booking_'.$role;
        $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
        $definition = collect($catalog['roles'])->firstWhere('key', $key);
        expect($definition)->not->toBeNull("Unknown role {$role}");

        $this->platform()->grant($this->workspace, $user->id, [['role' => $key, 'permissions' => $definition['permissions'], 'scope' => ['scope_type' => 'organization']]]);
        $this->listMember($user, [['role' => $key, 'name' => $definition['name']]]);
        $this->accessChanged($user);
    }

    /**
     * Someone whose access in the workspace is these Booking permissions
     * (keys without "booking."), in a role of their own.
     *
     * @param  list<string>  $permissions
     */
    protected function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        $unknown = array_diff($permissions, array_keys(Permissions::all()));
        expect($unknown)->toBe([]);

        $this->platform()->grant($this->workspace, $user->id, [['role' => 'custom', 'permissions' => array_map(fn ($p) => 'booking.'.$p, $permissions), 'scope' => ['scope_type' => 'organization']]]);
        $this->listMember($user, [['role' => 'custom', 'name' => 'Custom']]);
        $this->accessChanged($user);

        return $user;
    }

    /** The platform stops letting the person into Booking. */
    protected function revokeAccess(User $user): void
    {
        $this->platform()->grant($this->workspace, $user->id, [], allowed: false);
        $this->platform()->applicationMembers[$this->workspace] = array_values(array_filter(
            $this->platform()->applicationMembers[$this->workspace] ?? [],
            fn (array $row) => $row['sub'] !== $user->id,
        ));
        $this->accessChanged($user);
    }

    /** The platform client caches access for up to a minute: start over. */
    private function accessChanged(User $user): void
    {
        Cache::flush();
        $user->forgetAccessCache();
        $this->app->forgetInstance(People::class);
    }

    /**
     * @param  list<array{role: string, name: string}>  $roles
     */
    private function listMember(User $user, array $roles): void
    {
        $members = array_values(array_filter(
            $this->platform()->applicationMembers[$this->workspace] ?? [],
            fn (array $row) => $row['sub'] !== $user->id,
        ));
        $members[] = [
            'membership_id' => (string) Str::uuid(),
            'sub' => $user->id,
            'name' => $user->name,
            'sign_in_name' => (string) $user->email,
            'membership_status' => 'active',
            'is_owner' => false,
            'application_access' => 'active',
            'roles' => array_map(fn (array $r) => $r + ['scope_type' => 'organization', 'branch_id' => null, 'expires_at' => null], $roles),
        ];
        $this->platform()->applicationMembers[$this->workspace] = $members;
    }

    /** Relative URLs are Booking's pages in the test workspace. */
    protected function prepareUrlForRequest($uri)
    {
        if (is_string($uri) && str_starts_with($uri, '/')) {
            return $this->workspaceUrl($this->workspace, $uri);
        }

        return parent::prepareUrlForRequest($uri);
    }

    /**
     * Each request starts with fresh access answers, as in production.
     *
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $cookies
     * @param  array<string, mixed>  $files
     * @param  array<string, mixed>  $server
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetInstance(People::class);

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }
}
