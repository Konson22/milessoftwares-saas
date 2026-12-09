<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Department;
use App\Models\Member;
use App\Models\User;
use App\Services\BookingVisibility;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\Present;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Departments and units: who organizes meetings, for reporting. Deliberately
 * light; not an HR register.
 */
class DepartmentController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeView($request);
        $stats = DB::table('bookings')->where('organization_id', Tenant::id())
            ->selectRaw("department_id, count(*) as total, count(*) filter (where status in ('approved','completed')) as held, count(*) filter (where status = 'cancelled') as cancelled, coalesce(sum(extract(epoch from ends_at - starts_at)) filter (where status in ('approved','completed')), 0) / 3600 as hours")
            ->groupBy('department_id')->get()->keyBy('department_id');

        return Inertia::render('departments/index', [
            'departments' => Department::query()->withCount('members')->orderBy('name')->get()->map(fn (Department $d) => [
                'id' => $d->id, 'name' => $d->name, 'code' => $d->code, 'description' => $d->description,
                'isActive' => $d->is_active, 'users' => $d->members_count,
                'bookings' => (int) ($stats[$d->id]->total ?? 0),
                'held' => (int) ($stats[$d->id]->held ?? 0),
                'cancelled' => (int) ($stats[$d->id]->cancelled ?? 0),
                'hours' => round((float) ($stats[$d->id]->hours ?? 0), 1),
            ]),
            'canManage' => Gate::allows('departments.manage'),
        ]);
    }

    public function show(Request $request, Department $department): Response
    {
        $this->authorizeView($request);
        /** @var User $user */
        $user = $request->user();

        $byResource = DB::table('bookings')->join('booking_lines', 'booking_lines.booking_id', '=', 'bookings.id')
            ->join('resources', 'resources.id', '=', 'booking_lines.resource_id')
            ->where('bookings.department_id', $department->id)->whereIn('bookings.status', ['approved', 'completed'])
            ->selectRaw('resources.name as resource, count(*) as bookings, sum(extract(epoch from bookings.ends_at - bookings.starts_at)) / 3600 as hours')
            ->groupBy('resources.name')->orderByDesc('bookings')->get();
        $byStatus = DB::table('bookings')->where('department_id', $department->id)
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $recent = BookingVisibility::scopeDetailed(Booking::query(), $user)->with('lines.resource.type', 'organizer', 'department')
            ->where('department_id', $department->id)->orderByDesc('starts_at')->limit(15)->get();

        return Inertia::render('departments/show', [
            'department' => [
                'id' => $department->id, 'name' => $department->name, 'code' => $department->code,
                'description' => $department->description, 'isActive' => $department->is_active,
            ],
            'users' => $department->members()->with('user.member.department')->get()->map(fn (Member $m) => Present::user($m->user))->sortBy('name')->values(),
            'byResource' => $byResource->map(fn ($r) => ['resource' => $r->resource, 'bookings' => (int) $r->bookings, 'hours' => round((float) $r->hours, 1)]),
            'byStatus' => $byStatus,
            'recent' => $recent->map(fn (Booking $b) => Present::booking($b, $user)),
            'generatedAt' => Clock::dateTime(now()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $department = Department::query()->create($this->validated($request));
        Audit::record('department.created', $department, null, $department->only(['name', 'code', 'is_active']));

        return back()->with('success', "{$department->name} added.");
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $department->fill($this->validated($request, $department));
        [$old, $new] = Audit::diff($department);
        $department->save();
        Audit::record('department.updated', $department, $old, $new);

        return back()->with('success', "{$department->name} saved.");
    }

    private function authorizeView(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasPermission('departments.manage') || $user->hasPermission('reports.view_all') || $user->hasPermission('reports.view'), 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Department $department = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:20', 'alpha_dash', Tenant::unique('departments', 'code')->ignore($department?->id)],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
        ]);
    }
}
