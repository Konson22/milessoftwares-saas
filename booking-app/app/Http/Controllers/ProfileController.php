<?php

namespace App\Http\Controllers;

use App\Models\CalendarFeed;
use App\Models\Department;
use App\Models\Member;
use App\Models\User;
use App\Support\Audit;
use App\Support\People;
use App\Support\Present;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A person's own details in this workspace. Name, e-mail, password and
 * photo belong to their platform account and are changed there.
 */
class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->load('member.department', 'managedResources');

        return Inertia::render('profile/edit', [
            'profile' => Present::user($user) + [
                'department_id' => $user->member?->department_id,
                'roles' => People::roleNames($user->id),
                'managedResources' => $user->managedResources->pluck('name'),
            ],
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'feeds' => CalendarFeed::query()->with('resource')->where('user_id', $user->id)->orderByRaw('resource_id is not null')->orderBy('id')->get()
                ->map(fn (CalendarFeed $f) => $f->present())->values(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $v = $request->validate([
            'department_id' => ['nullable', 'integer', Tenant::exists('departments')->where('is_active', true)],
            'phone' => ['nullable', 'string', 'max:40'],
            'job_title' => ['nullable', 'string', 'max:120'],
        ]);

        $member = Member::query()->firstOrNew(['user_id' => $user->id]);
        $member->fill($v);
        [$old, $new] = Audit::diff($member);
        $member->save();
        if ($new !== []) {
            Audit::record('profile.updated', $member, $old, $new, $user->name);
        }

        return back()->with('success', 'Profile saved.');
    }
}
