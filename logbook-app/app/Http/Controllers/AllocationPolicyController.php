<?php

namespace App\Http\Controllers;

use App\Logbook\AllocationPolicy;
use App\Logbook\Departments;
use App\Logbook\Member;
use App\Logbook\Models\AllocationRule;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\Personnel;
use App\Logbook\PolicyExceptions;
use App\Logbook\ResourceCategories;
use App\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Allocation rules and policy exceptions (ADR-0039 phase A). Who may do
 * what is decided in AllocationPolicy and PolicyExceptions.
 */
class AllocationPolicyController extends Controller
{
    public function rules(): Response
    {
        abort_unless(AllocationPolicy::views(), 403);
        $departments = Departments::all();
        $branches = Departments::branchNames();

        return Inertia::render('allocation-rules/index', [
            'rules' => AllocationRule::query()->with('category:id,name')->orderBy('category_id')->orderByDesc('version')->get()
                ->map(fn (AllocationRule $r) => AllocationPolicy::present($r))->values()->all(),
            'categories' => ResourceCategories::all(false)->map(fn (ResourceCategory $c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
            // ADR-0040 O2: a rule may apply to one subcategory.
            'subcategories' => ResourceSubcategory::query()->where('active', true)->orderBy('name')->get()
                ->map(fn (ResourceSubcategory $sub) => ['value' => $sub->id, 'label' => $sub->name, 'categoryId' => $sub->category_id])->values()->all(),
            'departments' => array_map(fn ($d) => ['value' => $d->id, 'label' => $d->name], $departments),
            'branches' => array_map(fn ($id, $name) => ['value' => (string) $id, 'label' => $name], array_keys($branches), $branches),
            'positions' => array_map(fn ($id, $title) => ['value' => (string) $id, 'label' => $title], array_keys(Personnel::positionNames()), Personnel::positionNames()),
            'can' => ['manage' => AllocationPolicy::manages()],
        ]);
    }

    public function storeRule(Request $request): RedirectResponse
    {
        $rule = AllocationPolicy::create($request->all(), $this->user());

        return back()->with('success', "Allocation rule \"{$rule->name}\" saved.");
    }

    /** A change is a new version from a later day; the old one stays as history. */
    public function reviseRule(Request $request, string $rule): RedirectResponse
    {
        $old = AllocationRule::query()->findOrFail($rule);
        $new = AllocationPolicy::create([...$request->all(), 'category_id' => $old->category_id], $this->user(), $old);

        return back()->with('success', "\"{$new->name}\" is now version {$new->version}.");
    }

    public function endRule(Request $request, string $rule): RedirectResponse
    {
        $rule = AllocationRule::query()->findOrFail($rule);
        AllocationPolicy::end($rule, $request->string('effective_to')->toString() ?: null, $this->user());

        return back()->with('success', "\"{$rule->name}\" ends on {$rule->effective_to?->toDateString()}.");
    }

    public function exceptions(Request $request): Response
    {
        abort_unless(AllocationPolicy::views() || PolicyExceptions::visible()->exists(), 403);
        $tab = $request->validate(['tab' => ['nullable', Rule::in(['pending', 'active', 'closed', 'any'])]])['tab'] ?? 'pending';
        $member = Member::current();
        $scope = fn (Builder $q, string $tab) => match ($tab) {
            'pending' => $q->where('status', 'pending'),
            'active' => $q->where('status', 'approved'),
            'closed' => $q->whereNotIn('status', ['pending', 'approved']),
            default => $q,
        };
        $counts = [];
        foreach (['pending', 'active', 'closed'] as $name) {
            $counts[$name] = $scope(PolicyExceptions::visible(), $name)->count();
        }
        $requests = PolicyExceptions::requests();

        return Inertia::render('policy-exceptions/index', [
            'tab' => $tab,
            'counts' => $counts,
            'exceptions' => $scope(PolicyExceptions::visible(), $tab)->with(['category:id,name', 'resource:id,code,name', 'rule', 'requester:id,name'])
                ->latest('created_at')->paginate(25)->withQueryString()
                ->through(fn ($e) => $e instanceof PolicyException ? PolicyExceptions::present($e, $member) : []),
            // Allocations made under an exception that expired or was revoked: to resolve.
            'flagged' => AllocationPolicy::views() ? ResourceAssignment::query()->whereNotNull('flagged_at')
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
                ->with('resource:id,code,name')->latest('flagged_at')->limit(50)->get()
                ->map(fn (ResourceAssignment $a) => [
                    'id' => $a->id, 'assetId' => $a->log_resource_id, 'asset' => $a->resource->label(), 'holder' => $a->holder(),
                    'reason' => $a->flag_reason, 'flaggedAt' => $a->flagged_at?->toIso8601String(),
                ])->values()->all() : [],
            'options' => $requests ? [
                'categories' => ResourceCategories::all(false)->map(fn (ResourceCategory $c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
                'members' => WorkspaceMember::options(),
                'people' => Person::query()->whereNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')
                    ->get(['id', 'name', 'employee_id'])->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->employee_id !== null ? "{$p->name} ({$p->employee_id})" : $p->name])->values()->all(),
                'assets' => LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])->orderBy('code')
                    ->limit(500)->get(['id', 'code', 'name'])->map(fn (LogResource $r) => ['value' => $r->id, 'label' => $r->label()])->values()->all(),
            ] : null,
            'can' => ['request' => $requests],
        ]);
    }

    public function storeException(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'holder_type' => ['required', Rule::in(['user', 'person'])],
            'holder_id' => ['required', 'uuid'],
            'category_id' => ['nullable', 'uuid'],
            'log_resource_id' => ['nullable', 'uuid'],
            'justification' => ['required', 'string', 'max:5000'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['required', 'date_format:Y-m-d'],
            'approver_id' => ['nullable', 'uuid'],
        ]);
        $exception = PolicyExceptions::request($data, $this->user());

        return back()->with('success', "Policy exception {$exception->reference} sent for approval.");
    }

    public function decide(Request $request, string $exception, string $decision): RedirectResponse
    {
        $this->reason($request, 'decision_note');
        $exception = PolicyExceptions::visible()->findOrFail($exception);
        $note = $request->string('decision_note')->toString() ?: null;
        $done = $decision === 'approve'
            ? PolicyExceptions::approve($exception, $this->user(), $note)
            : PolicyExceptions::reject($exception, $this->user(), $note);

        return back()->with('success', "{$done->reference} ".($decision === 'approve' ? 'approved.' : 'rejected.'));
    }

    public function revoke(Request $request, string $exception): RedirectResponse
    {
        $this->reason($request, 'revoke_reason');
        $exception = PolicyExceptions::visible()->findOrFail($exception);
        PolicyExceptions::revoke($exception, $this->user(), $request->string('revoke_reason')->toString() ?: null);

        return back()->with('success', "{$exception->reference} revoked; any asset held under it is flagged.");
    }

    public function cancel(string $exception): RedirectResponse
    {
        $exception = PolicyExceptions::visible()->findOrFail($exception);
        PolicyExceptions::cancel($exception, $this->user());

        return back()->with('success', "{$exception->reference} withdrawn.");
    }

    public function close(string $exception): RedirectResponse
    {
        $exception = PolicyExceptions::visible()->findOrFail($exception);
        PolicyExceptions::close($exception, $this->user());

        return back()->with('success', "{$exception->reference} closed.");
    }

    /** The shared action button sends "reason". */
    private function reason(Request $request, string $field): void
    {
        if (! $request->filled($field) && $request->filled('reason')) {
            $request->merge([$field => $request->input('reason')]);
        }
    }
}
