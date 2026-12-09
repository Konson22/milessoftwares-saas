<?php

namespace App\Platform;

use App\Models\Member;
use App\Models\Resource;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\PlatformConfig;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Throwable;

/**
 * Scheduled work outside a request (reminders, completing past meetings)
 * runs once per workspace Booking knows: inside the tenant, with links
 * built for that workspace's host. A workspace that fails is reported and
 * the others go on.
 */
final class Workspaces
{
    /**
     * @param  Closure(Organization): mixed  $work
     * @return array{done: int, failed: int}
     */
    public static function each(Closure $work, ?string $only = null): array
    {
        $ids = DB::query()->fromSub(
            Resource::acrossTenants()->select('organization_id')
                ->union(Member::acrossTenants()->select('organization_id'))
                ->union(DB::table('settings')->select('organization_id')),
            'known',
        )->distinct()->pluck('organization_id')
            ->filter(fn ($id) => $only === null || $id === $only)
            ->values();

        $done = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $organization = app(PlatformApi::class)->organization((string) $id);
            } catch (NotVisible) {
                continue;
            } catch (PlatformUnavailable $e) {
                report($e);
                $failed++;

                continue;
            }

            try {
                self::run($organization, fn () => $work($organization));
                $done++;
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return ['done' => $done, 'failed' => $failed];
    }

    /**
     * Runs the callback inside the workspace, with route() building links on
     * its host ({slug}.{root domain}).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(Organization $organization, callable $callback): mixed
    {
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https';
        URL::forceRootUrl($scheme.'://'.$organization->slug.'.'.app(PlatformConfig::class)->rootDomain());

        try {
            return app(CurrentTenant::class)->run($organization, $callback);
        } finally {
            URL::forceRootUrl(null);
        }
    }
}
