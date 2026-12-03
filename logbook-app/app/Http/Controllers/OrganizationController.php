<?php

namespace App\Http\Controllers;

use App\Logbook\Assets;
use App\Logbook\AssetStatus;
use App\Logbook\AuditTrail;
use App\Logbook\Departments;
use App\Logbook\Member;
use App\Logbook\MemberScopes;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\MemberScope;
use App\Logbook\Models\OrgDepartment;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\Verification;
use App\Logbook\Organization;
use App\Logbook\OrgDashboard;
use App\Logbook\Personnel;
use App\Logbook\Tasks;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * The organization in the Asset app (ADR-0040 O1, brief §3–§8, §23):
 * branches (one main), their profile, offices, stores, staff and where
 * members reach. Rules live in Organization and MemberScopes.
 */
class OrganizationController extends Controller
{
    /**
     * The main account dashboard, or one branch's (ADR-0040 O5, brief §20).
     * A member who reaches one branch only sees that branch's.
     */
    public function dashboard(Request $request): Response
    {
        $this->mustView();
        Organization::ensure($this->user());
        $branches = Branch::query()->orderByDesc('is_main')->orderBy('name')->get()->filter(fn (Branch $b) => MemberScopes::reachesBranch($b->id))->values();
        $all = $branches->count() === Branch::query()->count() && MemberScopes::branches() === null;
        $branch = is_string($request->query('branch')) && $request->query('branch') !== '' ? (string) $request->query('branch') : null;
        if ($branch !== null && ! $branches->contains('id', $branch)) {
            abort(404);
        }
        if ($branch === null && ! $all && $branches->count() === 1) {
            $branch = $branches->first()?->id;
        }

        return Inertia::render('organization/dashboard', [
            'branch' => $branch, 'canSeeAll' => $all,
            'branches' => $branches->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name.($b->is_main ? ' (main)' : '')])->all(),
            'dashboard' => OrgDashboard::build($branch),
        ]);
    }

    public function branches(): Response
    {
        $this->mustView();
        Organization::ensure($this->user());
        $branches = Branch::query()->orderByDesc('is_main')->orderBy('name')->get()
            ->filter(fn (Branch $b) => MemberScopes::reachesBranch($b->id));
        $count = fn (string $table, string $column, array $where = []) => \DB::table($table)->where('organization_id', $this->organizationId())
            ->where($where)->whereIn($column, $branches->pluck('id'))->select([$column.' as k'])->selectRaw('count(*) as n')->groupBy($column)->pluck('n', 'k');
        $offices = $count('log_locations', 'branch_id', ['kind' => 'office']);
        $stores = $count('log_locations', 'branch_id', ['kind' => 'store']);
        $staff = $count('log_people', 'branch_id');
        $assets = $count('log_resources', 'branch_id', ['kind' => 'asset']);

        return Inertia::render('organization/branches', [
            'branches' => $branches->map(fn (Branch $b) => [
                ...self::branchRow($b), 'offices' => (int) ($offices[$b->id] ?? 0), 'stores' => (int) ($stores[$b->id] ?? 0),
                'staff' => (int) ($staff[$b->id] ?? 0), 'assets' => (int) ($assets[$b->id] ?? 0),
            ])->values()->all(),
            'statuses' => Branch::STATUSES,
            'managers' => self::staffOptions(),
            'can' => ['manage' => Organization::managesAll()],
        ]);
    }

    public function storeBranch(Request $request): RedirectResponse
    {
        $branch = Organization::saveBranch(null, $request->all(), $this->user());

        return to_route('organization.branches.show', $branch->id)->with('success', "Branch {$branch->name} added.");
    }

    public function updateBranch(Request $request, string $branch): RedirectResponse
    {
        Organization::saveBranch(Branch::query()->findOrFail($branch), $request->all(), $this->user());

        return back()->with('success', 'Branch saved.');
    }

    public function makeMain(string $branch): RedirectResponse
    {
        $branch = Organization::makeMain(Branch::query()->findOrFail($branch), $this->user());

        return back()->with('success', "{$branch->name} is now the main branch.");
    }

    /** The branch profile (brief §5): every tab reads the one register and the same records. */
    public function showBranch(string $branch): Response
    {
        $this->mustView();
        Organization::ensure($this->user());
        $branch = Branch::query()->findOrFail($branch);
        abort_unless(MemberScopes::reachesBranch($branch->id), 404);
        $places = Location::query()->where('branch_id', $branch->id)->with('responsible:id,name')->orderBy('name')->get();
        $assets = Assets::visible()->where('kind', 'asset')->where('branch_id', $branch->id)->with(['category:id,name', 'location'])->orderBy('code')->limit(500)->get();
        $statuses = AssetStatus::forMany($assets);
        $ids = $assets->pluck('id');
        $placeIds = $places->pluck('id');
        $staff = Person::query()->where('branch_id', $branch->id)->orderBy('name')->get();

        return Inertia::render('organization/branch', [
            'branch' => [...self::branchRow($branch), 'country' => $branch->country, 'region' => $branch->region, 'address' => $branch->address,
                'phone' => $branch->phone, 'email' => $branch->email, 'openedOn' => $branch->opened_on?->toDateString(), 'description' => $branch->description,
                'managerId' => $branch->manager_id],
            'offices' => $places->where('kind', 'office')->map(fn (Location $l) => self::placeRow($l))->values()->all(),
            'stores' => $places->where('kind', 'store')->map(fn (Location $l) => self::placeRow($l))->values()->all(),
            'departments' => OrgDepartment::query()->where(fn ($q) => $q->where('branch_id', $branch->id)
                ->orWhereIn('id', Person::query()->where('branch_id', $branch->id)->whereNotNull('department_id')->select('department_id')))
                ->orderBy('name')->get()->map(fn (OrgDepartment $d) => ['id' => $d->id, 'name' => $d->name, 'code' => $d->code, 'home' => $d->branch_id === $branch->id])->values()->all(),
            'staff' => $staff->map(fn (Person $p) => self::staffRow($p))->values()->all(),
            'assets' => $assets->map(fn (LogResource $r) => [
                'id' => $r->id, 'label' => $r->label(), 'category' => $r->category?->name, 'location' => $r->location?->path(),
                'status' => AssetStatus::STATUSES[$statuses[$r->id] ?? 'in_store'],
            ])->values()->all(),
            'assetStatusCounts' => collect($statuses)->countBy()->map(fn ($n, $k) => ['status' => AssetStatus::STATUSES[$k], 'count' => $n])->values()->all(),
            'assignments' => [
                'staff' => ResourceAssignment::query()->whereIn('log_resource_id', $ids)->where('role', 'custodian')->whereNull('ended_at')
                    ->where(fn ($q) => $q->whereNotNull('user_id')->orWhereNotNull('person_id'))->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))->count(),
                'offices' => ResourceAssignment::query()->whereIn('log_resource_id', $ids)->where('role', 'custodian')->whereNull('ended_at')
                    ->whereIn('location_id', $placeIds)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))->count(),
            ],
            'transfers' => AssetTransfer::query()->where(fn ($q) => $q->whereIn('resource_id', $ids)->orWhereIn('to_location_id', $placeIds))
                ->with('resource:id,code,name')->latest()->limit(30)->get()->map(fn (AssetTransfer $t) => [
                    'id' => $t->id, 'reference' => $t->reference, 'asset' => $t->resource->label(), 'status' => AssetTransfer::STATUSES[$t->status],
                    'incoming' => $placeIds->contains($t->to_location_id) && ! $ids->contains($t->resource_id),
                ])->values()->all(),
            'maintenance' => Maintenance::query()->whereIn('resource_id', $ids)->latest()->limit(30)->get()->map(fn (Maintenance $m) => [
                'id' => $m->id, 'reference' => $m->reference, 'title' => $m->title, 'status' => Maintenance::STATUSES[$m->status] ?? $m->status,
            ])->values()->all(),
            'verifications' => Verification::query()->whereIn('location_id', $placeIds)->latest()->limit(20)->get()->map(fn (Verification $v) => [
                'id' => $v->id, 'reference' => $v->reference, 'title' => $v->title, 'status' => $v->status,
            ])->values()->all(),
            'activity' => AuditEvent::query()->where(fn ($q) => $q->where(fn ($b) => $b->where('subject_type', 'branch')->where('subject_id', $branch->id))
                ->orWhere(fn ($r) => $r->where('subject_type', 'resource')->whereIn('subject_id', $ids)))->latest()->limit(50)->get()
                ->map(fn (AuditEvent $e) => ['at' => $e->created_at->toIso8601String(), 'action' => $e->action, 'subject' => $e->subject_label, 'by' => $e->user_name])->values()->all(),
            'statuses' => Branch::STATUSES,
            'managers' => self::staffOptions(),
            'can' => ['manage' => Organization::managesAll(), 'managePlaces' => Organization::manages()],
        ]);
    }

    /** Offices or stores (one place model, brief §7, §14). */
    public function places(Request $request, string $kind): Response
    {
        $this->mustView();
        Organization::ensure($this->user());
        $branch = $request->validate(['branch' => ['nullable', 'uuid']])['branch'] ?? null;
        $places = Location::query()->where('kind', $kind)->when($branch, fn ($q, $b) => $q->where('branch_id', $b))
            ->with('responsible:id,name')->orderBy('name')->get()->filter(fn (Location $l) => MemberScopes::reachesPlace($l));
        $held = ResourceAssignment::query()->where('role', 'custodian')->whereNull('ended_at')->whereIn('location_id', $places->pluck('id'))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->selectRaw('location_id as k, count(*) as n')->groupBy('location_id')->pluck('n', 'k');
        $located = LogResource::query()->where('kind', 'asset')->whereIn('location_id', $places->pluck('id'))
            ->selectRaw('location_id as k, count(*) as n')->groupBy('location_id')->pluck('n', 'k');

        return Inertia::render('organization/places', [
            'kind' => $kind,
            'places' => $places->map(fn (Location $l) => [...self::placeRow($l), 'assigned' => (int) ($held[$l->id] ?? 0), 'located' => (int) ($located[$l->id] ?? 0)])->values()->all(),
            'branches' => self::branchOptions(), 'branch' => $branch,
            'departments' => array_map(fn ($id, $name) => ['value' => (string) $id, 'label' => $name], array_keys(Departments::names()), Departments::names()),
            'officeTypes' => Location::OFFICE_TYPES,
            'staff' => self::staffOptions(),
            'can' => ['manage' => Organization::manages()],
        ]);
    }

    public function storePlace(Request $request, string $kind): RedirectResponse
    {
        $place = Organization::savePlace(null, $kind, $request->all(), $this->user());

        return back()->with('success', ($kind === 'store' ? 'Store ' : 'Office ')."{$place->name} added.");
    }

    public function updatePlace(Request $request, string $kind, string $place): RedirectResponse
    {
        $row = Location::query()->where('kind', $kind)->findOrFail($place);
        abort_unless(MemberScopes::reachesPlace($row), 404);
        Organization::savePlace($row, $kind, $request->all(), $this->user());

        return back()->with('success', 'Saved.');
    }

    /** Staff (brief §8): records apart from login accounts. */
    public function staff(Request $request): Response
    {
        $this->mustView();
        Organization::ensure($this->user());
        $f = $request->validate(['branch' => ['nullable', 'uuid'], 'office' => ['nullable', 'uuid'], 'status' => ['nullable', Rule::in(Person::STATUSES)], 'q' => ['nullable', 'string', 'max:100']]);
        $branches = MemberScopes::branches();
        $people = Personnel::visible()
            ->when($branches !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('branch_id', $branches)->orWhereNull('branch_id')))
            ->when($f['branch'] ?? null, fn ($q, $b) => $q->where('branch_id', $b))
            ->when($f['office'] ?? null, fn ($q, $o) => $q->where('office_id', $o))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('employment_status', $s))
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('employee_id', 'like', "%{$s}%")))
            ->orderBy('name')->limit(1000)->get();
        $holding = ResourceAssignment::query()->where('role', 'custodian')->whereNull('ended_at')
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->whereIn('person_id', $people->pluck('id'))->selectRaw('person_id as k, count(*) as n')->groupBy('person_id')->pluck('n', 'k');
        $byUser = ResourceAssignment::query()->where('role', 'custodian')->whereNull('ended_at')
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->whereIn('user_id', $people->pluck('user_id')->filter())->selectRaw('user_id as k, count(*) as n')->groupBy('user_id')->pluck('n', 'k');

        return Inertia::render('organization/staff', [
            'staff' => $people->map(fn (Person $p) => [...self::staffRow($p), 'assets' => (int) ($holding[$p->id] ?? 0) + (int) ($p->user_id !== null ? ($byUser[$p->user_id] ?? 0) : 0)])->values()->all(),
            'filters' => ['branch' => $f['branch'] ?? null, 'office' => $f['office'] ?? null, 'status' => $f['status'] ?? null, 'q' => $f['q'] ?? null],
            'branches' => self::branchOptions(),
            'offices' => Location::query()->where('kind', 'office')->orderBy('name')->get()->filter(fn (Location $l) => MemberScopes::reachesPlace($l))
                ->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->name, 'branchId' => $l->branch_id])->values()->all(),
            'departments' => array_map(fn ($id, $name) => ['value' => (string) $id, 'label' => $name], array_keys(Departments::names()), Departments::names()),
            'statuses' => Person::LABELS,
            'can' => ['manage' => Personnel::manages() || Organization::manages()],
        ]);
    }

    public function storeStaff(Request $request): RedirectResponse
    {
        abort_unless(Personnel::manages(), 403);
        $data = $this->staffInput($request, null);
        $person = Personnel::add($data, $this->user());

        return back()->with('success', "{$person->name} added.");
    }

    /**
     * Brief §8: a staff member moving branch or office is recorded as such;
     * the assets they hold stay where they are until moved by a movement.
     */
    public function updateStaff(Request $request, string $person): RedirectResponse
    {
        abort_unless(Personnel::manages(), 403);
        $row = Personnel::visible()->findOrFail($person);
        $data = $this->staffInput($request, $row);
        $before = ['branch' => $row->branch_id, 'office' => $row->office_id];
        $row = Personnel::update($row, $data, $this->user());
        if ($before['branch'] !== $row->branch_id || $before['office'] !== $row->office_id) {
            AuditTrail::record('person.moved', $row, $this->user(), [
                'from_branch' => $before['branch'] !== null ? Branch::query()->whereKey($before['branch'])->value('name') : null,
                'to_branch' => $row->branch_id !== null ? Branch::query()->whereKey($row->branch_id)->value('name') : null,
                'from_office' => $before['office'] !== null ? Location::query()->whereKey($before['office'])->value('name') : null,
                'to_office' => $row->office_id !== null ? Location::query()->whereKey($row->office_id)->value('name') : null,
                'assets_moved' => 0,
            ]);
        }

        return back()->with('success', "{$row->name} saved.");
    }

    /** @return array<string, mixed> */
    private function staffInput(Request $request, ?Person $person): array
    {
        $data = $request->validate(Personnel::rules($person));
        $branch = $data['branch_id'] ?? null;
        if ($branch !== null && ! MemberScopes::reachesBranch($branch)) {
            abort(403, 'That branch is outside your reach.');
        }
        if (($data['office_id'] ?? null) !== null) {
            $office = Location::query()->whereKey($data['office_id'])->where('kind', 'office')->first();
            if ($office === null || ($branch !== null && $office->branch_id !== $branch)) {
                throw ValidationException::withMessages(['office_id' => 'Choose an office of their branch.']);
            }
        }

        return $data;
    }

    /** Where members reach (brief §23), set here. */
    public function access(): Response
    {
        abort_unless(Organization::managesAll(), 403);
        Organization::ensure($this->user());
        $scopes = MemberScope::query()->get()->groupBy('user_id');

        return Inertia::render('organization/access', [
            'members' => User::query()->whereIn('id', WorkspaceMember::query()->select('user_id'))->orderBy('name')->get(['id', 'name', 'email'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email,
                    'scopes' => ($scopes[$u->id] ?? collect())->map(fn (MemberScope $s) => ['type' => $s->scope_type, 'id' => $s->scope_id])->values()->all()])
                ->values()->all(),
            'branches' => self::branchOptions(),
            'offices' => Location::query()->whereIn('kind', ['office', 'store'])->orderBy('name')->get()
                ->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->name.($l->kind === 'store' ? ' (store)' : ''), 'branchId' => $l->branch_id])->values()->all(),
        ]);
    }

    public function updateAccess(Request $request, string $user): RedirectResponse
    {
        $data = $request->validate(['scopes' => ['present', 'array', 'max:100'], 'scopes.*.type' => ['required', 'string'], 'scopes.*.id' => ['nullable', 'uuid']]);
        Organization::setScopes($user, $data['scopes'], $this->user());

        return back()->with('success', 'Access saved for '.Tasks::name($user).'.');
    }

    /** @return array<string, mixed> */
    private static function branchRow(Branch $b): array
    {
        return [
            'id' => $b->id, 'name' => $b->name, 'code' => $b->code, 'isMain' => $b->is_main, 'city' => $b->city,
            'status' => $b->status, 'statusLabel' => Branch::STATUSES[$b->status] ?? $b->status,
            'manager' => $b->manager_id !== null ? Person::query()->whereKey($b->manager_id)->value('name') : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function placeRow(Location $l): array
    {
        return [
            'id' => $l->id, 'name' => $l->name, 'code' => $l->code, 'kind' => $l->kind, 'branchId' => $l->branch_id,
            'branch' => $l->branch_id !== null ? Branch::query()->whereKey($l->branch_id)->value('name') : null,
            'departmentId' => $l->department_id, 'department' => $l->department_id !== null ? (Departments::names()[$l->department_id] ?? null) : null,
            'officeType' => $l->office_type, 'officeTypeLabel' => $l->office_type !== null ? (Location::OFFICE_TYPES[$l->office_type] ?? null) : null,
            'building' => $l->building, 'floor' => $l->floor, 'room' => $l->room, 'description' => $l->description,
            'responsibleId' => $l->responsible_person_id, 'responsible' => $l->responsible?->name, 'active' => $l->active,
        ];
    }

    /** @return array<string, mixed> */
    private static function staffRow(Person $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'employeeId' => $p->employee_id, 'jobTitle' => $p->job_title,
            'branchId' => $p->branch_id, 'officeId' => $p->office_id, 'departmentId' => $p->department_id,
            'department' => $p->department_id !== null ? (Departments::names()[$p->department_id] ?? null) : null,
            'office' => $p->office_id !== null ? Location::query()->whereKey($p->office_id)->value('name') : null,
            'branch' => $p->branch_id !== null ? Branch::query()->whereKey($p->branch_id)->value('name') : null,
            'status' => $p->employment_status, 'statusLabel' => Person::LABELS[$p->employment_status] ?? $p->employment_status,
            'hasLogin' => $p->user_id !== null, 'email' => $p->email, 'phone' => $p->phone, 'notes' => $p->notes,
            'startedOn' => $p->started_on?->toDateString(), 'endedOn' => $p->ended_on?->toDateString(),
            'supervisorId' => $p->supervisor_id, 'positionId' => $p->position_id,
        ];
    }

    /** @return array<int, array{value: string, label: string}> */
    private static function branchOptions(): array
    {
        return Branch::query()->orderByDesc('is_main')->orderBy('name')->get()->filter(fn (Branch $b) => MemberScopes::reachesBranch($b->id))
            ->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name.($b->is_main ? ' (main)' : '')])->values()->all();
    }

    /** @return array<int, array{value: string, label: string}> */
    private static function staffOptions(): array
    {
        return Person::query()->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')->get(['id', 'name', 'employee_id'])
            ->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->employee_id !== null ? "{$p->name} ({$p->employee_id})" : $p->name])->values()->all();
    }

    private function mustView(): void
    {
        $member = Member::current();
        abort_unless(Organization::manages($member) || Personnel::manages($member) || $member->can('logbook.reports.view') || $member->can('logbook.audit.view'), 403);
    }

    private function organizationId(): string
    {
        return app(CurrentTenant::class)->require()->id;
    }
}
