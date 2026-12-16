<?php

namespace App\Http\Middleware;

use App\Logbook\Models\Notification;
use App\Logbook\Organization;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Miles\PlatformClient\Access\CurrentAccess;
use Miles\PlatformClient\Tenancy\CurrentTenant;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Closures run when the page is rendered — after platform.tenant /
        // platform.access have bound the workspace and access for this request.
        return [
            ...parent::share($request),
            'product' => [
                'name' => config('app.name'),
                'code' => config('platform-client.application'),
            ],
            'workspace' => function () use ($request) {
                $tenant = app(CurrentTenant::class)->get();

                return $tenant === null ? null : [
                    'slug' => $tenant->slug,
                    'name' => $tenant->displayName,
                    // The workspace home on the platform (outside this product).
                    'url' => $request->getSchemeAndHttpHost().'/',
                ];
            },
            'user' => fn () => ($user = $request->user()) === null ? null : [
                'name' => $user->getAttribute('name'),
                'email' => $user->getAttribute('email'),
            ],
            // For showing and hiding UI only: every action is authorized
            // again on the server.
            'access' => function () {
                $access = app(CurrentAccess::class)->get();

                $permissions = collect($access?->roles ?? [])->pluck('permissions')->flatten()->unique()->values();

                return $access === null ? null : [
                    'isOwner' => $access->isOwner,
                    // area.organization: decided once by Organization::reachesArea, read by the menu.
                    'permissions' => (Organization::reachesArea() ? $permissions->push('area.organization') : $permissions)->all(),
                ];
            },
            // The bell: the member's unread notifications in this workspace.
            'unread' => fn () => $request->user() === null || app(CurrentTenant::class)->get() === null
                ? 0
                : Notification::query()->where('user_id', $request->user()->getAuthIdentifier())->whereNull('read_at')->count(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
            ],
        ];
    }
}
