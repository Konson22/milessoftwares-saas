<?php

namespace App\Http\Controllers;

use App\Logbook\ApprovalFlow;
use App\Logbook\Approvals;
use App\Logbook\Departments;
use App\Logbook\Models\ApprovalRule;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\ResourceCategories;
use App\Logbook\Tasks;
use App\Models\WorkspaceMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The approvals inbox and the approval rules (ADR-0039 D1, D2).
 */
class ApprovalController extends Controller
{
    public function index(): Response
    {
        $rows = Approvals::pending();

        return Inertia::render('approvals/index', [
            'rows' => $rows,
            'counts' => [
                'mine' => count(array_filter($rows, fn ($r) => $r['mine'])),
                'overdue' => count(array_filter($rows, fn ($r) => $r['overdue'])),
                'all' => count($rows),
            ],
        ]);
    }

    public function rules(): Response
    {
        abort_unless(ApprovalFlow::manages(), 403);
        $departments = Departments::names();
        $branches = Departments::branchNames();
        $categories = ResourceCategory::query()->pluck('name', 'id');

        return Inertia::render('approvals/rules', [
            'rules' => ApprovalRule::query()->orderBy('request_type')->orderByDesc('active')->get()->map(fn (ApprovalRule $r) => [
                'id' => $r->id, 'requestType' => $r->request_type, 'type' => ApprovalFlow::TYPES[$r->request_type] ?? $r->request_type,
                'branchId' => $r->branch_id, 'departmentId' => $r->department_id, 'categoryId' => $r->category_id,
                'scope' => implode(' · ', array_filter([
                    $r->branch_id !== null ? 'Branch '.($branches[$r->branch_id] ?? '?') : null,
                    $r->department_id !== null ? ($departments[$r->department_id] ?? 'A removed department') : null,
                    $r->category_id !== null ? ($categories[$r->category_id] ?? 'A removed category') : null,
                ])) ?: 'Every request of this type',
                'step1ApproverId' => $r->step1_approver_id, 'step1' => $r->step1_approver_id !== null ? Tasks::name($r->step1_approver_id) : 'Any approver',
                'twoSteps' => $r->two_steps, 'step2ApproverId' => $r->step2_approver_id,
                'step2' => $r->two_steps ? ($r->step2_approver_id !== null ? Tasks::name($r->step2_approver_id) : 'Any other approver') : null,
                'dueDays' => $r->due_days, 'escalateTo' => $r->escalate_to, 'escalate' => $r->escalate_to !== null ? Tasks::name($r->escalate_to) : 'Every approver',
                'active' => $r->active,
            ])->values()->all(),
            'types' => ApprovalFlow::TYPES,
            'members' => WorkspaceMember::options(),
            'departments' => array_map(fn ($id, $name) => ['value' => (string) $id, 'label' => $name], array_keys($departments), $departments),
            'branches' => array_map(fn ($id, $name) => ['value' => (string) $id, 'label' => $name], array_keys($branches), $branches),
            'categories' => ResourceCategories::all(false)->map(fn (ResourceCategory $c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
        ]);
    }

    public function storeRule(Request $request): RedirectResponse
    {
        ApprovalFlow::save(null, $request->all(), $this->user());

        return back()->with('success', 'Approval rule saved.');
    }

    public function updateRule(Request $request, string $rule): RedirectResponse
    {
        ApprovalFlow::save(ApprovalRule::query()->findOrFail($rule), $request->all(), $this->user());

        return back()->with('success', 'Approval rule saved.');
    }
}
