<?php

namespace App\Providers;

use App\Models\User;
use App\Notifications\BookingEmail;
use App\Platform\SetUpWorkspace;
use App\Support\People;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Miles\PlatformClient\PlatformConfig;
use Miles\PlatformClient\Provisioning\ProvisionsTenants;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // What the platform's provisioning call sets up for a new workspace.
        $this->app->bind(ProvisionsTenants::class, SetUpWorkspace::class);

        // Access answers are kept for one request only.
        $this->app->scoped(People::class);
    }

    public function boot(): void
    {
        Date::use(CarbonImmutable::class);

        // Built assets live under the product's path (vite.config.ts).
        $platform = $this->app->make(PlatformConfig::class);
        if ($platform->configured()) {
            Vite::useBuildDirectory($platform->path().'/build');
        }

        // One gate per permission, by its key without "booking."
        // (@can('reports.view_all'), ->can('people.manage') on routes): the
        // platform's grant of booking.<key> in this workspace.
        foreach (array_keys(Permissions::all()) as $permission) {
            Gate::define($permission, fn (User $user) => $user->hasPermission($permission));
        }

        // Marks an e-mail as delivered so a retried queue job skips it.
        Event::listen(NotificationSent::class, function (NotificationSent $event) {
            if ($event->notification instanceof BookingEmail) {
                Cache::put(BookingEmail::sentKey((string) $event->notification->id), true, now()->addDays(2));
            }
        });
    }
}
