<?php

namespace App\Http\Controllers;

use App\Logbook\Departments;
use App\Logbook\Member;
use App\Logbook\Models\Logbook;
use App\Logbook\Models\OrgDepartment;
use App\Logbook\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The workspace's departments, from Logbook: listed with their logbooks,
 * added and renamed by a people manager for the whole workspace (Central
 * keeps them and checks it too). Departments are shared with the
 * workspace's other applications, so they are never deleted here.
 */
class DepartmentController extends Controller
{
    public function index(): Response
    {
        $counts = Logbook::query()->where('status', 'active')->whereNotNull('department_id')
            ->selectRaw('department_id, count(*) as total')->groupBy('department_id')->pluck('total', 'department_id');
        $reach = Member::current()->reach(PeopleController::PERMISSION);

        $departments = [];
        foreach (Departments::all() as $department) {
            if ($department->isActive() && ($reach === null || in_array($department->id, $reach, true))) {
                $departments[] = ['id' => $department->id, 'name' => $department->name, 'logbooks' => (int) ($counts[$department->id] ?? 0)];
            }
        }
        usort($departments, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return Inertia::render('departments/index', [
            'departments' => $departments,
            'canEdit' => $reach === null,
            'workspaceLogbooks' => Logbook::query()->where('status', 'active')->whereNull('department_id')->count(),
        ]);
    }

    /** ADR-0040: departments are the app's own now; nothing is written to Central. */
    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->canEdit(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'code' => ['nullable', 'string', 'max:20'],
            'branch_id' => ['nullable', 'uuid'], 'description' => ['nullable', 'string', 'max:5000'],
        ]);
        $department = Organization::saveDepartment(null, $data, $this->user());

        return back()->with('success', "Department {$department->name} added.");
    }

    public function update(Request $request, string $department): RedirectResponse
    {
        abort_unless($this->canEdit(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'code' => ['nullable', 'string', 'max:20'],
            'branch_id' => ['nullable', 'uuid'], 'description' => ['nullable', 'string', 'max:5000'], 'status' => ['nullable', 'in:active,archived'],
        ]);
        Organization::ensure($this->user());
        $row = OrgDepartment::query()->findOrFail($department);
        Organization::saveDepartment($row, [...$row->only(['code', 'branch_id', 'description', 'status']), ...array_filter($data, fn ($v) => $v !== null)], $this->user());

        return back()->with('success', 'Department saved.');
    }

    private function canEdit(): bool
    {
        return Member::current()->everywhere(PeopleController::PERMISSION) || Organization::managesAll();
    }
}
