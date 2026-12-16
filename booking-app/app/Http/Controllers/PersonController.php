<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Department;
use App\Models\Member;
use App\Models\Resource;
use App\Models\User;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\People;
use App\Support\Present;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The workspace's Booking people. Who they are, whether they may sign in
 * and which roles they hold is decided in the workspace (Central's access
 * page); Booking keeps their department, phone and job title, and which
 * resources they manage.
 */
class PersonController extends Controller
{
    public function index(Request $request): Response
    {
        $people = People::all()->load('member.department');
        if ($search = mb_strtolower($request->string('q')->trim()->toString())) {
            $people = $people->filter(fn (User $u) => str_contains(mb_strtolower($u->name.' '.$u->email.' '.$u->member?->job_title), $search));
        }
        if ($department = $request->integer('department')) {
            $people = $people->filter(fn (User $u) => $u->member?->department_id === $department);
        }

        return Inertia::render('people/index', [
            'people' => $people->values()->map(fn (User $u) => Present::user($u) + ['roles' => People::roleNames($u->id)]),
            'filters' => (object) $request->only(['q', 'department']),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'accessUrl' => $this->accessUrl($request),
        ]);
    }

    public function show(Request $request, string $person): Response
    {
        $user = $this->person($person);
        $user->load('member.department', 'managedResources');

        return Inertia::render('people/show', [
            'person' => Present::user($user) + [
                'roles' => People::roleNames($user->id),
                'permissions' => $user->permissions(),
                'managedResources' => $user->managedResources->map(fn (Resource $r) => ['id' => $r->id, 'name' => $r->name])->values(),
                'department_id' => $user->member?->department_id,
                'resources' => $user->managedResources->pluck('id')->values(),
            ],
            'stats' => [
                'bookings' => Booking::query()->where('organizer_id', $user->id)->count(),
                'upcoming' => Booking::query()->where('organizer_id', $user->id)->whereIn('status', ['pending', 'approved'])->where('starts_at', '>', now())->count(),
                'cancelled' => Booking::query()->where('organizer_id', $user->id)->where('status', 'cancelled')->count(),
            ],
            'activity' => AuditLog::query()->where('user_id', $user->id)
                ->orderByDesc('id')->limit(25)->get()->map(fn (AuditLog $a) => [
                    'id' => $a->id, 'action' => $a->action, 'label' => $a->entity_label, 'by' => $a->user_name ?? 'System',
                    'at' => Clock::dateTime($a->created_at), 'ip' => $a->ip_address,
                ]),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'resources' => Resource::query()->orderBy('name')->get(['id', 'name']),
            'canAssignResources' => $request->user()?->can('resources.manage') ?? false,
            'accessUrl' => $this->accessUrl($request),
        ]);
    }

    public function update(Request $request, string $person): RedirectResponse
    {
        $user = $this->person($person);
        $v = $request->validate([
            'department_id' => ['nullable', 'integer', Tenant::exists('departments')],
            'phone' => ['nullable', 'string', 'max:40'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'resources' => ['nullable', 'array'],
            'resources.*' => ['integer', Tenant::exists('resources')],
        ]);
        $assignsResources = $request->has('resources') && ($request->user()?->can('resources.manage') ?? false);

        DB::transaction(function () use ($user, $v, $assignsResources) {
            $member = Member::query()->firstOrNew(['user_id' => $user->id]);
            $member->fill(array_intersect_key($v, array_flip(['department_id', 'phone', 'job_title'])));
            [$old, $new] = Audit::diff($member);

            if ($assignsResources) {
                $oldResources = $user->managedResources()->pluck('resources.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                $resources = array_values(array_unique(array_map('intval', (array) ($v['resources'] ?? []))));
                sort($resources);
                if ($oldResources !== $resources) {
                    $user->managedResources()->sync($resources);
                    $old['managed_resources'] = $oldResources;
                    $new['managed_resources'] = $resources;
                }
            }

            $member->save();
            if ($new !== []) {
                Audit::record('person.updated', $member, $old, $new, $user->name);
            }
        });

        return redirect()->route('people.show', $user->id)->with('success', "{$user->name} saved.");
    }

    /** One of the workspace's Booking people, or someone who has used Booking here. */
    private function person(string $id): User
    {
        $user = People::all()->firstWhere('id', $id)
            ?? (Member::query()->where('user_id', $id)->exists() || Booking::query()->where('organizer_id', $id)->exists()
                ? User::query()->find($id)
                : null);

        abort_if($user === null, 404);

        return $user;
    }

    /** The workspace's access page, where accounts and roles are managed. */
    private function accessUrl(Request $request): string
    {
        return $request->getSchemeAndHttpHost().'/manage/access';
    }
}
