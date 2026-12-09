<?php

namespace App\Http\Middleware;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingVisibility;
use App\Support\Permissions;
use App\Support\Settings;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Miles\PlatformClient\Access\CurrentAccess;
use Miles\PlatformClient\PlatformConfig;
use Miles\PlatformClient\Tenancy\CurrentTenant;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();

        return [
            ...parent::share($request),
            'app' => [
                'name' => 'Miles Booking',
                'title' => 'Booking',
                'developer' => 'Miles Global Softwares',
                // Where the app's links start: /booking on the workspace host.
                'base' => '/'.app(PlatformConfig::class)->path(),
            ],
            'workspace' => function () use ($request) {
                $tenant = app(CurrentTenant::class)->get();

                return $tenant === null ? null : [
                    'slug' => $tenant->slug,
                    'name' => $tenant->displayName,
                    // The workspace home on the platform (outside Booking).
                    'url' => $request->getSchemeAndHttpHost().'/',
                ];
            },
            'organization' => fn () => [
                'name' => Settings::get('organization_name'),
                'logo' => Settings::get('organization_logo') ? route('branding.logo', ['v' => substr(md5((string) Settings::get('organization_logo')), 0, 8)]) : null,
                'timezone' => Settings::timezone(),
                'timeFormat' => Settings::get('time_format'),
            ],
            'user' => fn () => $user === null ? null : [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => Permissions::roleLabel(app(CurrentAccess::class)->get()),
            ],
            // For showing and hiding UI only: every action is authorized
            // again on the server.
            'access' => fn () => $user === null ? null : [
                'permissions' => $user->permissions(),
                'managesResources' => $user->managedResourceIds() !== [],
                'seesAllBookings' => BookingVisibility::seesOthers($user),
                'approves' => $user->hasPermission('approvals.manage_all') || ($user->hasPermission('approvals.manage') && $user->managedResourceIds() !== []),
            ],
            'counts' => fn () => $user === null ? null : [
                'unread' => $user->unreadNotifications()->where('organization_id', app(CurrentTenant::class)->id())->count(),
                'pending' => $this->pendingForApprover($user),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'conflict' => fn () => $request->session()->get('conflict'),
            ],
        ];
    }

    private function pendingForApprover(User $user): int
    {
        if ($user->hasPermission('approvals.manage_all')) {
            return Booking::query()->where('status', BookingStatus::Pending->value)->where('starts_at', '>', now())->count();
        }

        if ($user->hasPermission('approvals.manage') && ($resources = $user->managedResourceIds()) !== []) {
            // Requests with a line of theirs still waiting.
            return Booking::query()->where('status', BookingStatus::Pending->value)->where('starts_at', '>', now())
                ->whereHas('lines', fn ($l) => $l->where('approval', 'pending')->whereIn('resource_id', $resources))->count();
        }

        return 0;
    }
}
