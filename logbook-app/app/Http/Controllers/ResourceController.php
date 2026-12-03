<?php

namespace App\Http\Controllers;

use App\Logbook\Access;
use App\Logbook\AllocationPolicy;
use App\Logbook\AssetCodes;
use App\Logbook\AssetDocuments;
use App\Logbook\AssetPackages;
use App\Logbook\AssetQr;
use App\Logbook\AssetRegister;
use App\Logbook\Assets;
use App\Logbook\AssetStatus;
use App\Logbook\AssetTemplates;
use App\Logbook\Assignments;
use App\Logbook\Attachments;
use App\Logbook\AuditTrail;
use App\Logbook\Availability;
use App\Logbook\Classification;
use App\Logbook\Departments;
use App\Logbook\Exceptions;
use App\Logbook\Fields;
use App\Logbook\Fuel;
use App\Logbook\Handovers;
use App\Logbook\Investigations;
use App\Logbook\Lifecycle;
use App\Logbook\MemberScopes;
use App\Logbook\Models\AssetTemplate;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Entry;
use App\Logbook\Models\FuelRate;
use App\Logbook\Models\Investigation;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\MeterEvent;
use App\Logbook\Models\OrgDepartment;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\Models\Schedule;
use App\Logbook\Models\ScheduleOccurrence;
use App\Logbook\Models\Task;
use App\Logbook\Models\Track;
use App\Logbook\Models\VehicleDetail;
use App\Logbook\Models\WorkFile;
use App\Logbook\Movements;
use App\Logbook\Recording;
use App\Logbook\Recurrence;
use App\Logbook\ResourceCategories;
use App\Logbook\Schedules;
use App\Logbook\SheetAssets;
use App\Logbook\Sheets;
use App\Logbook\StarterTemplates;
use App\Logbook\Tasks;
use App\Logbook\Tracks;
use App\Logbook\Vehicles;
use App\Logbook\WorkFiles;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Resources and locations (ADR-0026 §2.10), registered as assets from
 * templates and linked to the log sheets that record them (ADR-0031).
 * Everyone in Logbook reads them; managers (logbook.manage) register,
 * change, link and retire them. Never deleted: retired instead, so every
 * entry keeps naming the same asset.
 */
class ResourceController extends Controller
{
    public function index(): Response
    {
        $locations = Location::query()->with('parent.parent')->orderBy('name')->get();
        // The rate in force now, per resource (ADR-0030).
        $now = CarbonImmutable::now();
        $rates = FuelRate::query()->where('effective_from', '<=', $now)
            ->orderBy('effective_from')->orderBy('created_at')->orderBy('id')->get()
            ->keyBy('log_resource_id');
        $sheets = DB::table('log_sheet_resources')->where('organization_id', app(CurrentTenant::class)->require()->id)
            ->selectRaw('log_resource_id, count(*) as n')->groupBy('log_resource_id')->pluck('n', 'log_resource_id');

        $list = Assets::visible()->with(['location.parent', 'responsible:id,name', 'category:id,name'])
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'inactive' THEN 1 ELSE 2 END")->orderBy('code')->get();
        // ADR-0039 C1: the RFP status, derived from the records.
        $statuses = AssetStatus::forMany($list->where('kind', 'asset')->values());
        // ADR-0040 O3: the current assignment of each (none: unallocated).
        $today = Assignments::today();
        $custody = ResourceAssignment::query()->where('role', 'custodian')->whereIn('log_resource_id', $list->pluck('id'))
            ->whereDate('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->with(['user:id,name', 'person:id,name', 'location.parent', 'accountable:id,name'])->get()->keyBy('log_resource_id');

        return Inertia::render('resources/index', [
            'assetStatuses' => AssetStatus::STATUSES,
            'resources' => $list
                ->map(fn (LogResource $r) => [
                    'id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'type' => $r->type, 'kind' => $r->kind, 'status' => $r->status,
                    'assetStatus' => $statuses[$r->id] ?? null, 'serialNumber' => $r->serial_number,
                    'serialFlagged' => $r->serial_flagged_at !== null && $r->serial_reviewed_at === null,
                    'categoryId' => $r->category_id, 'category' => $r->category?->name,
                    'description' => $r->description, 'locationId' => $r->location_id, 'location' => $r->location?->path(), 'active' => $r->active,
                    'responsible' => $r->responsible?->name, 'template' => $r->template['name'] ?? null, 'sheets' => (int) ($sheets[$r->id] ?? 0),
                    'fuelRate' => ($rate = $rates->get($r->id)) !== null ? (float) $rate->rate.' '.$rate->unit() : null,
                    'assignment' => ($c = $custody->get($r->id)) === null ? ($r->kind === 'asset' ? 'unallocated' : null) : ($c->assignment_type ?? 'staff'),
                    'holder' => $c?->holder(), 'accountable' => $c?->accountable?->name,
                    // ADR-0040 O5: dashboard links filter by branch and by the office it is assigned to.
                    'branchId' => $r->branch_id, 'officeId' => $c !== null && $c->assignment_type === 'office' ? $c->location_id : null,
                ])->values(),
            'branches' => Branch::query()->orderByDesc('is_main')->orderBy('name')->get(['id', 'name'])
                ->filter(fn (Branch $b) => MemberScopes::reachesBranch($b->id))->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name])->values(),
            'locations' => $locations->map(fn (Location $l) => ['id' => $l->id, 'name' => $l->name, 'path' => $l->path(), 'parentId' => $l->parent_id, 'active' => $l->active])->values(),
            'categories' => self::categoryRows(),
        ]);
    }

    /**
     * The workspace's categories with how many current assets each holds.
     *
     * @return list<array<string, mixed>>
     */
    private static function categoryRows(): array
    {
        $counts = LogResource::query()->where('status', '!=', 'retired')->toBase()
            ->selectRaw('category_id, count(*) as n')->groupBy('category_id')->pluck('n', 'category_id');

        return ResourceCategories::all()->map(fn (ResourceCategory $c) => [
            'key' => $c->key,
            'id' => $c->id, 'name' => $c->name, 'description' => $c->description, 'types' => $c->types ?? [],
            'active' => $c->active, 'assets' => (int) ($counts[$c->id] ?? 0),
        ])->values()->all();
    }

    /** Registering an asset (ADR-0031 §5): a template first, then its details. */
    public function create(Request $request): Response
    {
        return $this->form(null, (string) $request->query('template', ''));
    }

    public function edit(string $resource): Response
    {
        return $this->form(LogResource::query()->findOrFail($resource), '');
    }

    private function form(?LogResource $resource, string $template): Response
    {
        return Inertia::render('resources/form', [
            'resource' => $resource === null ? null : [
                'id' => $resource->id, 'code' => $resource->code, 'name' => $resource->name, 'type' => $resource->type, 'kind' => $resource->kind,
                'categoryId' => $resource->category_id,
                'status' => $resource->status, 'description' => $resource->description, 'locationId' => $resource->location_id,
                'manufacturer' => $resource->manufacturer, 'model' => $resource->model, 'serialNumber' => $resource->serial_number,
                'responsibleId' => $resource->responsible_id,
                'departmentId' => $resource->department_id, 'acquiredOn' => $resource->acquired_on?->toDateString(),
                'barcode' => $resource->barcode, 'ownershipType' => $resource->ownership_type,
                'purchaseCost' => $resource->purchase_cost, 'purchaseCurrency' => $resource->purchase_currency,
                'supplier' => $resource->supplier, 'purchaseReference' => $resource->purchase_reference,
                'invoiceReference' => $resource->invoice_reference, 'leaseReference' => $resource->lease_reference,
                'warrantyExpiresOn' => $resource->warranty_expires_on?->toDateString(), 'usefulLifeMonths' => $resource->useful_life_months,
                'commissionedOn' => $resource->commissioned_on?->toDateString(), 'condition' => $resource->condition,
                'specFields' => array_values((array) ($resource->spec_fields ?? $resource->template['fields'] ?? [])),
                'subcategoryId' => $resource->subcategory_id, 'branchId' => $resource->branch_id, 'assetTag' => $resource->asset_tag,
                'vehicle' => Vehicles::formRow($resource),
                'metadata' => collect($resource->metadata ?? [])->map(fn ($m, $name) => ['name' => $name, ...$m])->values(),
                'template' => $resource->template === null ? null : ['name' => $resource->template['name'] ?? '', 'version' => $resource->template['version'] ?? 1],
            ],
            'templates' => AssetTemplates::all(),
            'chosen' => $template,
            'locations' => Location::query()->with('parent.parent')->where('active', true)->orderBy('name')->get()
                ->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->path(), 'branchId' => $l->branch_id, 'kind' => $l->kind])->values(),
            // ADR-0040: branches and subcategories (with the fields they bring) for the dependent dropdowns.
            'branches' => Branch::query()->orderByDesc('is_main')->orderBy('name')->get()->filter(fn (Branch $b) => MemberScopes::reachesBranch($b->id))
                ->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name.($b->is_main ? ' (main)' : '')])->values(),
            'subcategories' => ResourceSubcategory::query()->orderBy('sort')->orderBy('name')->get()
                ->map(fn (ResourceSubcategory $sub) => [
                    'value' => $sub->id, 'label' => $sub->name, 'categoryId' => $sub->category_id, 'active' => $sub->active,
                    'fields' => array_map(fn ($f) => array_diff_key($f, ['from' => true]), Classification::fields($sub->category_id, $sub->id)),
                ])->values(),
            'members' => WorkspaceMember::options(),
            'departments' => collect(Departments::names())->map(fn (string $name, string $id) => ['value' => $id, 'label' => $name])->values(),
            'ownership' => collect(LogResource::OWNERSHIP)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'conditions' => collect(LogResource::CONDITIONS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'fuels' => collect(VehicleDetail::FUELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'currency' => Workspace::current()->currency ?? 'USD',
            'categories' => ResourceCategories::options(),
            // Types already used, per category: offered next to the category's suggested ones.
            'usedTypes' => (object) LogResource::query()->whereNotNull('category_id')->distinct()->orderBy('type')->get(['category_id', 'type'])
                ->groupBy('category_id')->map(fn ($rows) => $rows->pluck('type')->values())->all(),
            'now' => CarbonImmutable::now(Workspace::current()->timezone ?? 'UTC')->format('Y-m-d\TH:i'),
        ]);
    }

    /**
     * One resource with its fuel rates and meter events (ADR-0030 §4.6,
     * §4.8). Everyone may read them; managers add to them.
     */
    public function show(string $resource): Response
    {
        $resource = LogResource::query()->with(['location.parent', 'responsible:id,name', 'category:id,name'])->findOrFail($resource);
        $tz = Workspace::current()->timezone ?? 'UTC';
        $local = fn ($t) => $t?->setTimezone($tz)->format('Y-m-d H:i');
        $rates = FuelRate::query()->where('log_resource_id', $resource->id)->with('creator:id,name')
            ->orderByDesc('effective_from')->orderByDesc('created_at')->orderByDesc('id')->get();
        $current = Fuel::rateAt($resource->id, CarbonImmutable::now());

        return Inertia::render('resources/show', [
            // ADR-0039 C1: RFP status, serial review and loss.
            'register' => $resource->kind === 'asset' ? [
                'assetStatus' => AssetStatus::of($resource), 'assetStatusLabel' => AssetStatus::STATUSES[AssetStatus::of($resource)],
                'serialFlagged' => $resource->serial_flagged_at !== null && $resource->serial_reviewed_at === null,
                'serialDuplicates' => $resource->serial_flagged_at !== null && trim((string) $resource->serial_number) !== ''
                    ? Assets::visible()->where('kind', 'asset')->whereKeyNot($resource->id)->whereRaw('lower(serial_number) = ?', [mb_strtolower(trim((string) $resource->serial_number))])
                        ->get()->map(fn (LogResource $o) => ['id' => $o->id, 'label' => $o->label()])->values()->all() : [],
                'serialReviewNote' => $resource->serial_review_note,
                'lostAt' => $resource->lost_at?->toIso8601String(), 'lostNote' => $resource->lost_note,
                'lastVerifiedAt' => $resource->last_verified_at?->toIso8601String(),
                'invoiceReference' => $resource->invoice_reference, 'leaseReference' => $resource->lease_reference,
                // ADR-0040: accountable branch and classification.
                'branch' => $resource->branch_id !== null ? Branch::query()->whereKey($resource->branch_id)->value('name') : null,
                'category' => $resource->category?->name,
                'subcategory' => $resource->subcategory_id !== null ? ResourceSubcategory::query()->whereKey($resource->subcategory_id)->value('name') : null,
                'assetTag' => $resource->asset_tag,
                'canReview' => Handovers::officer(),
            ] : null,
            'resource' => [
                'id' => $resource->id, 'code' => $resource->code, 'name' => $resource->name, 'type' => $resource->type,
                'category' => $resource->category?->name,
                'description' => $resource->description, 'location' => $resource->location?->path(), 'active' => $resource->active,
                'kind' => $resource->kind, 'status' => $resource->status, 'manufacturer' => $resource->manufacturer, 'model' => $resource->model,
                'serialNumber' => $resource->serial_number, 'responsible' => $resource->responsible?->name,
                // ADR-0033: owning department, acquisition and operational status.
                'departmentId' => $resource->department_id, 'department' => Departments::names()[$resource->department_id ?? ''] ?? null,
                'acquiredOn' => $resource->acquired_on?->toDateString(),
                'operationalStatus' => $resource->operational_status, 'operationalNote' => $resource->operational_note,
                'operationalChangedAt' => $local($resource->operational_changed_at),
                ...Vehicles::assetRow($resource),
                'metadata' => array_values($resource->metadata ?? []),
                'template' => $resource->template === null ? null : ['name' => $resource->template['name'] ?? '', 'version' => $resource->template['version'] ?? 1],
            ],
            ...$this->operations($resource, $local),
            // ADR-0034 phase 2: plans, records and the open issues a request may cover.
            'maintenance' => MaintenanceController::forAsset($resource),
            'accountability' => AccountabilityController::forAsset($resource),
            'rentals' => RentalController::forAsset($resource),
            // ADR-0036: free now, what holds it next, its booking rule (null without access).
            'availability' => BookingPolicyController::forAsset($resource),
            'qr' => Gate::allows('manage-assets') ? route('scan', ['token' => AssetQr::token($resource)]) : null,
            'currentRate' => $current?->id,
            'rates' => $rates->map(fn (FuelRate $r) => [
                'id' => $r->id, 'fuelType' => $r->fuel_type, 'method' => $r->method, 'rate' => (float) $r->rate, 'unit' => $r->unit(),
                'effectiveFrom' => $local($r->effective_from), 'note' => $r->note, 'by' => $r->creator->name, 'at' => $local($r->created_at),
                'upcoming' => $r->effective_from->isFuture(),
            ])->values(),
            'meterEvents' => MeterEvent::query()->where('log_resource_id', $resource->id)->with('creator:id,name')
                ->orderByDesc('occurred_at')->orderByDesc('created_at')->get()
                ->map(fn (MeterEvent $e) => [
                    'id' => $e->id, 'measure' => $e->measure, 'kind' => $e->kind, 'reading' => (float) $e->reading,
                    'occurredAt' => $local($e->occurred_at), 'reason' => $e->reason, 'by' => $e->creator->name,
                ])->values(),
            'history' => AuditEvent::query()->where('subject_type', 'resource')->where('subject_id', $resource->id)
                ->orderByDesc('created_at')->limit(50)->get()
                ->map(fn (AuditEvent $e) => ['id' => $e->id, 'action' => $e->action, 'user' => $e->user_name, 'at' => $local($e->created_at)])->values(),
            // ADR-0032: who the asset is assigned to, latest first; ended ones stay listed.
            'assignments' => ResourceAssignment::query()->where('log_resource_id', $resource->id)->with(['user:id,name', 'creator:id,name', 'person:id,name', 'location.parent'])
                ->orderByRaw('ended_at is not null')->orderByDesc('starts_on')->orderByDesc('created_at')->limit(100)->get()
                ->map(fn (ResourceAssignment $a) => [
                    'id' => $a->id, 'user' => $a->holder(), 'userId' => $a->user_id, 'role' => $a->role, 'condition' => $a->condition,
                    'from' => $a->starts_on->toDateString(), 'to' => $a->ends_on?->toDateString(), 'note' => $a->note,
                    'by' => $a->creator->name, 'endedAt' => $local($a->ended_at),
                    'state' => match (true) {
                        $a->ends_on !== null && $a->ends_on->lessThan($a->starts_on) => 'cancelled',
                        $a->ends_on !== null && $a->ends_on->toDateString() < Assignments::today() => 'over',
                        $a->starts_on->toDateString() > Assignments::today() => 'upcoming',
                        default => 'current',
                    },
                ])->values(),
            // GPS routes recorded with this asset (a car's trips), the ones this person may see.
            'routes' => Tracks::visible()->where('log_resource_id', $resource->id)->with(['user:id,name', 'logbook:id,name', 'sheet:id,code'])
                ->orderByDesc('started_at')->limit(50)->get()
                ->map(fn (Track $t) => [
                    'id' => $t->id, 'driver' => $t->user->name, 'logbook' => $t->logbook?->name, 'sheet' => $t->sheet?->code,
                    'status' => $t->status, 'startedAt' => $local($t->started_at), 'endedAt' => $local($t->ended_at),
                    'distanceM' => (int) $t->distance_m, 'movingSeconds' => (int) $t->moving_seconds,
                ])->values(),
            'routesTotal' => Tracks::visible()->where('log_resource_id', $resource->id)->count(),
            'routesDistanceM' => (int) Tracks::visible()->where('log_resource_id', $resource->id)->sum('distance_m'),
            'members' => Gate::allows('manage-assets') ? WorkspaceMember::options() : [],
            'today' => Assignments::today(),
            'labels' => Fuel::LABELS,
            'now' => CarbonImmutable::now($tz)->format('Y-m-d\TH:i'),
            'canManage' => Gate::allows('manage-assets'),
            'operationalLabels' => LogResource::OPERATIONAL,
            'lifecycleLabels' => LogResource::LIFECYCLE,
            'lifecycleNext' => Lifecycle::options($resource),
            'custodian' => ($c = Assignments::custodianRow($resource->id)) === null ? null : [
                'holder' => $c->holder(), 'type' => match (true) {
                    $c->user_id !== null => 'user', $c->person_id !== null => 'person', $c->department_id !== null => 'department', default => 'location',
                }, 'from' => $c->starts_on->toDateString(), 'condition' => $c->condition,
                // ADR-0040 O3: how it is assigned, and who answers for an office's custody.
                'assignmentType' => $c->assignment_type, 'accountable' => $c->accountable?->name,
            ],
            'custodianOptions' => Gate::allows('manage-assets') ? [
                'people' => Person::query()->whereNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->name])->values(),
                'departments' => collect(Departments::names())->map(fn (string $name, string $id) => ['value' => $id, 'label' => $name])->values(),
                'locations' => Location::query()->with('parent.parent')->where('active', true)->orderBy('name')->get()
                    ->map(fn (Location $l) => [
                        'value' => $l->id, 'label' => $l->path(), 'kind' => $l->kind, 'responsibleId' => $l->responsible_person_id,
                        'otherBranch' => $resource->branch_id !== null && $l->branch_id !== null && $l->branch_id !== $resource->branch_id,
                    ])->values(),
                // Staff who may answer for an office's custody (with or without a login).
                'staff' => Person::query()->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->name])->values(),
            ] : null,
            'conditionLabels' => LogResource::CONDITIONS,
            'files' => WorkFile::query()->where('resource_id', $resource->id)->latest()->get()
                ->map(fn (WorkFile $f) => [...AssetDocuments::row($f), 'at' => $local($f->created_at)])->values(),
        ]);
    }

    /** ADR-0034 §8: an audited move to another lifecycle stage. */
    public function lifecycle(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $request->validate([
            'lifecycle_stage' => ['required', Rule::in(array_keys(LogResource::LIFECYCLE))],
            'lifecycle_note' => ['nullable', 'string', 'max:500'],
        ]);
        Lifecycle::change($resource, $data['lifecycle_stage'], $data['lifecycle_note'] ?? null, $this->user());

        return back()->with('success', "{$resource->label()} is now ".mb_strtolower(LogResource::LIFECYCLE[$resource->lifecycle_stage]).'.');
    }

    /** ADR-0034 §9: a new custodian (a member, a person without a login, a department or a location). */
    public function custodian(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $request->validate([
            'target_type' => ['required', Rule::in(Assignments::CUSTODIAN_TARGETS)],
            'target_id' => ['required', 'uuid'],
            'accountable_person_id' => ['nullable', 'uuid'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'condition' => ['nullable', Rule::in(array_keys(LogResource::CONDITIONS))],
            'allocation_type' => ['nullable', Rule::in(array_keys(AllocationPolicy::TYPES))],
            'expected_return_on' => ['nullable', 'date_format:Y-m-d'],
            'accessories' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $assignment = Assignments::makeCustodian($resource, $data, $this->user());

        return back()->with('success', "{$assignment->holder()} is now the custodian of {$resource->label()}.");
    }

    /** ADR-0033 §2.6: an audited change of the asset's operational status. */
    public function changeStatus(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $request->validate([
            'operational_status' => ['required', Rule::in(array_keys(LogResource::OPERATIONAL))],
            'operational_note' => ['nullable', 'string', 'max:500'],
        ]);
        Availability::change($resource, $data['operational_status'], $data['operational_note'] ?? null, $this->user());

        return back()->with('success', "{$resource->label()} is now ".mb_strtolower(LogResource::OPERATIONAL[$resource->operational_status]).'.');
    }

    /** A photo or document of the asset (ADR-0033). */
    public function upload(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.Attachments::MAX_KILOBYTES, 'mimes:'.Attachments::MIMES],
            'kind' => ['required', Rule::in(WorkFiles::ASSET_KINDS)],
        ]);
        WorkFiles::add($resource, $data['kind'], $data['file'], $this->user());

        return back()->with('success', 'File added.');
    }

    public function removeFile(string $file): RedirectResponse
    {
        WorkFiles::remove(WorkFile::query()->whereNotNull('resource_id')->findOrFail($file), $this->user());

        return back()->with('success', 'File removed.');
    }

    public function storeRate(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $request->validate([
            'fuel_type' => ['required', 'string'], 'method' => ['required', 'string'], 'rate' => ['required'],
            'effective_from' => ['required', 'string'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $rate = Fuel::addRate($resource, $data, $this->user());

        return back()->with('success', "Fuel rate {$rate->rate} {$rate->unit()} added.");
    }

    public function assign(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $request->validate([
            'user_id' => ['required', 'string'], 'starts_on' => ['nullable', 'string'], 'ends_on' => ['nullable', 'string'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $assignment = Assignments::assign($resource, $data, $this->user());

        return back()->with('success', "{$resource->code} assigned to {$assignment->user->name}.");
    }

    /** ADR-0039 C1: an officer clears a duplicate-serial flag with what they found. */
    public function reviewSerial(Request $request, string $resource): RedirectResponse
    {
        $this->reasonAs($request, 'serial_review_note');
        AssetRegister::reviewSerial(LogResource::query()->findOrFail($resource), $request->string('serial_review_note')->toString(), $this->user());

        return back()->with('success', 'Serial number reviewed.');
    }

    public function reportLost(Request $request, string $resource): RedirectResponse
    {
        abort_unless(Handovers::officer(), 403);
        $this->reasonAs($request, 'lost_note');
        $resource = AssetRegister::reportLost(LogResource::query()->findOrFail($resource), $request->string('lost_note')->toString(), $this->user());

        return back()->with('success', "{$resource->label()} reported lost. It is issued to nobody until found.");
    }

    public function found(Request $request, string $resource): RedirectResponse
    {
        $this->reasonAs($request, 'found_note');
        $resource = AssetRegister::found(LogResource::query()->findOrFail($resource), $request->string('found_note')->toString(), $this->user());

        return back()->with('success', "{$resource->label()} is no longer lost.");
    }

    /**
     * Classification fields first; a template's fields of another name are added.
     *
     * @param  array<mixed>  $classification
     * @param  array<mixed>  $template
     * @return list<array<string, mixed>>
     */
    private static function mergeFields(array $classification, array $template): array
    {
        $out = [];
        foreach ([...$classification, ...$template] as $f) {
            if (is_array($f) && is_string($f['name'] ?? null) && ! isset($out[$f['name']])) {
                $out[$f['name']] = $f;
            }
        }

        return array_values($out);
    }

    /** The shared action button sends "reason". */
    private function reasonAs(Request $request, string $field): void
    {
        if (! $request->filled($field) && $request->filled('reason')) {
            $request->merge([$field => $request->input('reason')]);
        }
    }

    public function endAssignment(string $resource, string $assignment): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $assignment = ResourceAssignment::query()->where('log_resource_id', $resource->id)->findOrFail($assignment);
        Assignments::end($assignment, $this->user());

        return back()->with('success', 'Assignment ended.');
    }

    public function storeMeterEvent(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $request->validate([
            'measure' => ['required', 'string'], 'kind' => ['required', 'string'], 'reading' => ['required'],
            'occurred_at' => ['required', 'string'], 'reason' => ['required', 'string', 'max:500'],
        ]);
        Fuel::addMeterEvent($resource, $data, $this->user());

        return back()->with('success', 'Meter event recorded.');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->resourceInput($request);
        $vehicle = Vehicles::input($request);
        $template = AssetTemplates::find($request->input('template'));
        $fuel = $this->fuelInput($request);
        $resource = DB::transaction(function () use ($data, $template, $fuel, $vehicle) {
            $resource = LogResource::query()->create([...$data, 'template' => $template !== null ? AssetTemplates::snapshot($template) : null]);
            AuditTrail::record('resource.created', $resource, $this->user(), ['template' => $template['name'] ?? null, 'kind' => $resource->kind]);
            AssetRegister::checkSerial($resource, $this->user());
            Vehicles::save($resource, $vehicle, $this->user());
            if ($fuel !== null) {
                Fuel::addRate($resource, $fuel, $this->user());
            }

            return $resource;
        });

        return to_route('resources.show', $resource->id)->with('success', "{$resource->label()} registered. Link it to the log sheets that record it.");
    }

    /**
     * ADR-0039 E1 (RFP brief §26): one imported asset, through exactly the
     * checks of the registration form. The caller holds the transaction.
     *
     * @param  array<string, mixed>  $input  the form's fields
     */
    public function registerImported(array $input, User $by, string $batch): LogResource
    {
        $data = $this->resourceInput(Request::create('/', 'POST', $input));
        $resource = LogResource::query()->create([...$data, 'template' => null]);
        AuditTrail::record('resource.created', $resource, $by, ['kind' => $resource->kind, 'import' => $batch]);
        AssetRegister::checkSerial($resource, $by);

        return $resource;
    }

    public function update(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $this->resourceInput($request, $resource);
        $vehicle = Vehicles::input($request, $resource);
        DB::transaction(function () use ($data, $resource, $vehicle) {
            $tracked = [
                'code', 'name', 'category_id', 'type', 'kind', 'status', 'location_id', 'manufacturer', 'model', 'serial_number', 'responsible_id',
                'branch_id', 'asset_tag', 'department_id', 'acquired_on', 'barcode', 'ownership_type', 'purchase_cost', 'purchase_currency', 'supplier', 'purchase_reference',
                'warranty_expires_on', 'useful_life_months', 'commissioned_on', 'condition', 'invoice_reference', 'lease_reference',
            ];
            $before = $resource->only($tracked);
            $resource->fill($data);
            // ADR-0040 O4 (brief §16): the accountable branch is not edited away from whoever holds the asset;
            // a held or moving asset goes to another branch by a transfer. An unallocated one may be corrected.
            if ($resource->isDirty('branch_id') && $resource->kind === 'asset' && $resource->getOriginal('branch_id') !== null) {
                $held = Assignments::custodianRow($resource->id);
                if ($held !== null && in_array($held->assignment_type, ['staff', 'office', 'department'], true)) {
                    throw ValidationException::withMessages(['branch_id' => "It is assigned to {$held->holder()}: transfer it to the other branch."]);
                }
                if (AssetTransfer::query()->where('resource_id', $resource->id)->whereIn('status', AssetTransfer::OPEN)->exists()) {
                    throw ValidationException::withMessages(['branch_id' => 'A transfer of this asset is under way.']);
                }
                if (! $resource->isDirty('location_id')) {
                    Movements::record($resource, 'relocation', [
                        'from' => $held, 'reason' => 'Accountable branch corrected on the asset register',
                        'executed_by' => $this->user()->id, 'source_type' => 'register',
                    ]);
                }
            }
            // Brief §17: a location changed on the register is a movement too.
            if ($resource->isDirty('location_id') && $resource->kind === 'asset') {
                Movements::record($resource, 'relocation', [
                    'from' => Assignments::custodianRow($resource->id), 'from_location_id' => $resource->getOriginal('location_id'),
                    'to_location_id' => $resource->location_id, 'reason' => 'Location changed on the asset register',
                    'executed_by' => $this->user()->id, 'source_type' => 'register',
                ]);
            }
            $resource->save();
            $after = $resource->only($tracked);
            foreach (['acquired_on', 'warranty_expires_on', 'commissioned_on'] as $date) {
                $before[$date] = $before[$date] instanceof CarbonInterface ? $before[$date]->toDateString() : $before[$date];
                $after[$date] = $after[$date] instanceof CarbonInterface ? $after[$date]->toDateString() : $after[$date];
            }
            $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before)));
            $action = $resource->wasChanged('status') ? 'resource.'.($resource->status === 'active' ? 'restored' : $resource->status) : 'resource.updated';
            AuditTrail::record($action, $resource, $this->user(), [
                'from' => array_intersect_key($before, array_flip($changed)), 'to' => array_intersect_key($after, array_flip($changed)),
            ]);
            Vehicles::save($resource, $vehicle, $this->user());
            if ($resource->wasChanged('serial_number')) {
                AssetRegister::checkSerial($resource, $this->user());
            }
        });

        return back()->with('success', "{$resource->label()} saved.");
    }

    /** Links one of the asset's log sheets (ADR-0031 §6). */
    public function link(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $sheet = Access::managedSheet((string) $request->validate(['sheet_id' => ['required', 'uuid']])['sheet_id']);
        SheetAssets::link($sheet, $resource, $this->user());

        return back()->with('success', "{$resource->code} linked to {$sheet->code}.");
    }

    public function unlink(string $resource, string $sheet): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $sheet = Access::managedSheet($sheet);
        SheetAssets::unlink($sheet, $resource, $this->user());

        return back()->with('success', "{$resource->code} unlinked from {$sheet->code}. Its entries keep naming it.");
    }

    /**
     * A new log sheet from a starter template, linked to the asset. For
     * when no shared sheet fits: one Temperature log serves every cold
     * room, so a sheet is never made per asset by itself.
     */
    public function fromStarter(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $data = $request->validate([
            'template' => ['required', Rule::in(array_keys(StarterTemplates::all()))],
            'logbook_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:160'],
            'code' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z][A-Za-z0-9]{1,11}$/'],
        ], ['code.regex' => 'Letters and digits, starting with a letter (2 to 12).']);
        $logbook = Access::managedLogbook($data['logbook_id']);
        $template = StarterTemplates::all()[$data['template']];
        if (LogSheet::query()->whereRaw('upper(code) = ?', [strtoupper($data['code'])])->exists()) {
            throw ValidationException::withMessages(['code' => 'Another log sheet has this code.']);
        }
        $sheet = DB::transaction(function () use ($logbook, $data, $template, $resource) {
            $sheet = AssetPackages::create($logbook, $data['template'], $template, $resource, $this->user(), $data['name'], $data['code']);
            SheetAssets::link($sheet->fresh(['draftVersion', 'publishedVersion']), $resource, $this->user());

            return $sheet;
        });

        return to_route('sheets.template', $sheet->id)->with('success', "{$sheet->code} created for {$resource->code}. Review its fields, then publish.");
    }

    /** ADR-0034 §5: every log sheet the asset's type suggests, set up at once; applying twice changes nothing. */
    public function applyPackage(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $logbook = Access::managedLogbook((string) $request->validate(['logbook_id' => ['required', 'uuid']])['logbook_id']);
        abort_unless($logbook->isActive(), 409, 'This logbook is archived.');
        $done = AssetPackages::apply($resource, $logbook, $this->user());
        $parts = array_filter([
            $done['created'] === [] ? null : 'created '.implode(', ', $done['created']),
            $done['linked'] === [] ? null : 'linked '.implode(', ', $done['linked']),
            $done['kept'] === [] ? null : count($done['kept']).' already set up',
        ]);
        $message = $parts === [] ? 'Nothing to set up for this asset type.' : ucfirst(implode('; ', $parts)).'.';
        if ($done['refused'] !== []) {
            $message .= ' Not linked: '.implode('; ', array_map(fn ($code, $why) => "{$code} ({$why})", array_keys($done['refused']), $done['refused']));
        }

        return back()->with('success', $message.($done['created'] === [] ? '' : ' Review the new sheets, then publish them.'));
    }

    /** Assets linked from the log sheet's side. */
    public function linkFromSheet(Request $request, string $sheet): RedirectResponse
    {
        $sheet = Access::managedSheet($sheet);
        $ids = (array) $request->validate(['resource_ids' => ['required', 'array', 'max:200'], 'resource_ids.*' => ['uuid']])['resource_ids'];
        $resources = LogResource::query()->whereIn('id', $ids)->get();
        foreach ($resources as $resource) {
            SheetAssets::link($sheet, $resource, $this->user());
        }

        return back()->with('success', $resources->count().' '.($resources->count() === 1 ? 'asset' : 'assets').' linked to '.$sheet->code.'.');
    }

    public function unlinkFromSheet(string $sheet, string $resource): RedirectResponse
    {
        $sheet = Access::managedSheet($sheet);
        $resource = LogResource::query()->findOrFail($resource);
        SheetAssets::unlink($sheet, $resource, $this->user());

        return back()->with('success', "{$resource->code} unlinked from {$sheet->code}.");
    }

    // ---- Asset templates (ADR-0031 §3) ----

    public function templates(): Response
    {
        return Inertia::render('resources/templates', [
            'templates' => AssetTemplates::all(withInactive: true),
            'starters' => collect(StarterTemplates::all())->map(fn ($t, $key) => ['value' => $key, 'label' => $t['name']])->values(),
            'categories' => ResourceCategories::options(),
            'canManage' => Gate::allows('manage-assets'),
        ]);
    }

    public function storeTemplate(Request $request): RedirectResponse
    {
        $template = AssetTemplates::save(null, $request->all(), $this->user());

        return back()->with('success', "Template {$template->name} added.");
    }

    public function updateTemplate(Request $request, string $template): RedirectResponse
    {
        $template = AssetTemplates::save(AssetTemplate::query()->findOrFail($template), $request->all(), $this->user());

        return back()->with('success', "Template {$template->name} saved (version {$template->version}). Assets registered before keep the version they were made with.");
    }

    // ---- Asset categories ----

    public function storeCategory(Request $request): RedirectResponse
    {
        $category = ResourceCategories::save(null, $request->all(), $this->user());

        return back()->with('success', "Category {$category->name} added.");
    }

    public function updateCategory(Request $request, string $category): RedirectResponse
    {
        $category = ResourceCategories::save(ResourceCategory::query()->findOrFail($category), $request->all(), $this->user());

        return back()->with('success', "Category {$category->name} saved.");
    }

    /**
     * What the asset page shows besides fuel (ADR-0031 §10): the sheets
     * that record it, its schedules, recent records, checks, exceptions,
     * tasks and investigations. Each row links to the record itself; only
     * what the viewer may read is listed.
     *
     * @param  callable(mixed): (string|null)  $local
     * @return array<string, mixed>
     */
    private function operations(LogResource $resource, callable $local): array
    {
        $now = CarbonImmutable::now();
        $since = $now->subDays(30);
        $linked = LogSheet::query()->whereIn('id', DB::table('log_sheet_resources')->where('log_resource_id', $resource->id)->select('log_sheet_id'))
            ->with(['logbook:id,name,status', 'publishedVersion', 'draftVersion'])->orderBy('code')->get();
        $visibleSheets = Access::sheets()->pluck('id')->flip();
        $manages = Gate::allows('manage-assets');
        $occurrences = fn () => Schedules::visible()->where('resource_id', $resource->id);
        $starters = StarterTemplates::all();

        return [
            'sheets' => $linked->map(fn (LogSheet $s) => [
                'id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'logbook' => $s->logbook->name, 'status' => $s->status,
                'mode' => Recording::LABELS[Recording::mode($s)], 'visible' => $visibleSheets->has($s->id),
                'canUnlink' => $manages && Access::managesLogbook($s->logbook),
            ])->values(),
            // Sheets a manager could link: they name an asset of this type and are not linked yet.
            'linkable' => ! $manages ? [] : Access::sheets()->where('status', '!=', 'archived')->whereNotIn('id', $linked->pluck('id'))
                ->with(['logbook:id,name,status', 'publishedVersion', 'draftVersion'])->orderBy('code')->get()
                ->filter(fn (LogSheet $s) => Access::managesLogbook($s->logbook) && SheetAssets::refusal($s, $resource) === null)
                ->map(fn (LogSheet $s) => ['value' => $s->id, 'label' => "{$s->code} · {$s->name} ({$s->logbook->name})"])->values(),
            'suggested' => collect($resource->template['suggested_sheets'] ?? [])->filter(fn ($key) => isset($starters[$key]))
                ->map(fn ($key) => ['key' => $key, 'name' => $starters[$key]['name'], 'code' => $starters[$key]['code']])->values(),
            'logbooks' => $manages ? Access::managedLogbooks()->orderBy('name')->get()->filter(fn ($l) => $l->isActive())
                ->map(fn ($l) => ['value' => $l->id, 'label' => $l->name])->values() : [],
            'schedules' => Access::limit(Schedule::query(), array_keys(Access::CAPABILITIES))->where('resource_id', $resource->id)->with('sheet:id,code,name')->get()
                ->map(fn (Schedule $s) => [
                    'id' => $s->id, 'sheet' => $s->sheet->code.' · '.$s->sheet->name, 'state' => Schedules::state($s),
                    'times' => implode(', ', array_column(Schedules::times($s), 'due')), 'frequency' => in_array($s->frequency, ['hourly', 'every_n_days'], true) ? str_replace('N', (string) $s->interval, Recurrence::LABELS[$s->frequency]) : (Recurrence::LABELS[$s->frequency] ?? $s->frequency),
                ])->values(),
            'checks' => Schedules::figures($occurrences()->where('due_at', '>=', $since), $now),
            'missed' => $occurrences()->where('status', 'missed')->with('sheet:id,code')->orderByDesc('due_at')->limit(10)->get()
                ->map(fn (ScheduleOccurrence $o) => ['id' => $o->id, 'sheet' => $o->sheet->code, 'dueAt' => $local($o->due_at)])->values(),
            'records' => Access::entries()->where('resource_id', $resource->id)->where('status', '!=', 'draft')
                ->with(['sheet:id,code,name', 'creator:id,name', 'version:id,fields'])->orderByDesc('occurred_at')->limit(15)->get()
                ->map(fn (Entry $e) => [
                    'id' => $e->id, 'reference' => $e->reference, 'sheet' => $e->sheet->code.' · '.$e->sheet->name, 'occurredAt' => $local($e->occurred_at),
                    'status' => $e->status, 'creator' => $e->creator->name, 'outOfRange' => count(Fields::deviations($e->version->fields, $e->values ?? [])),
                    'fuel' => $e->calculation['estimated_l'] ?? null,
                ])->values(),
            'recordCount' => Access::entries()->where('resource_id', $resource->id)->where('status', '!=', 'draft')->count(),
            'exceptions' => Exceptions::visible()->where('resource_id', $resource->id)->orderByDesc('created_at')->limit(10)->get()
                ->map(fn (LogException $x) => ['id' => $x->id, 'reference' => $x->reference, 'title' => $x->title, 'severity' => $x->severity, 'status' => $x->status, 'at' => $local($x->created_at)])->values(),
            'tasks' => Tasks::visible()->where('resource_id', $resource->id)->orderByDesc('created_at')->limit(10)->get()
                ->map(fn (Task $t) => ['id' => $t->id, 'reference' => $t->reference, 'title' => $t->title, 'status' => $t->status, 'dueAt' => $local($t->due_at)])->values(),
            'investigations' => Investigations::visible()->where('resource_id', $resource->id)->orderByDesc('created_at')->limit(10)->get()
                ->map(fn (Investigation $i) => ['id' => $i->id, 'reference' => $i->reference, 'title' => $i->title, 'status' => $i->status])->values(),
        ];
    }

    public function storeLocation(Request $request): RedirectResponse
    {
        $location = DB::transaction(function () use ($request) {
            $location = Location::query()->create($this->locationInput($request));
            AuditTrail::record('location.created', $location, $this->user());

            return $location;
        });

        return back()->with('success', "{$location->name} added.");
    }

    public function updateLocation(Request $request, string $location): RedirectResponse
    {
        $location = Location::query()->findOrFail($location);
        $data = $this->locationInput($request);
        // No loops: a place cannot sit inside itself or one of its own places.
        for ($at = $data['parent_id'] ?? null, $guard = 0; $at !== null && $guard < 10; $guard++) {
            if ($at === $location->id) {
                throw ValidationException::withMessages(['parent_id' => 'A place cannot sit inside itself.']);
            }
            $at = Location::query()->whereKey($at)->value('parent_id');
        }
        DB::transaction(function () use ($location, $data) {
            $location->update($data);
            AuditTrail::record('location.updated', $location, $this->user());
        });

        return back()->with('success', "{$location->name} saved.");
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceInput(Request $request, ?LogResource $resource = null): array
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }
        // ADR-0034 §6: a new asset without a code gets the next one for its category (VEH-0001…).
        if ($resource === null && in_array($request->input('code'), [null, ''], true) && is_string($request->input('type'))) {
            $request->merge(['code' => AssetCodes::next($request->input('category_id'), $request->input('type'))]);
        }
        if (is_string($request->input('barcode'))) {
            $request->merge(['barcode' => trim($request->input('barcode'))]);
        }
        if (is_string($request->input('purchase_currency'))) {
            $request->merge(['purchase_currency' => strtoupper(trim($request->input('purchase_currency')))]);
        }
        $organizationId = app(CurrentTenant::class)->require()->id;
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Z0-9][A-Z0-9-]*$/', Rule::unique('log_resources', 'code')->where('organization_id', $organizationId)->ignore($resource?->id)],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string', 'max:48'],
            'category_id' => ['nullable', 'uuid', Rule::exists('log_resource_categories', 'id')->where('organization_id', $organizationId)],
            'kind' => ['nullable', Rule::in(LogResource::KINDS)],
            'status' => ['nullable', Rule::in(LogResource::STATUSES)],
            'description' => ['nullable', 'string', 'max:2000'],
            'location_id' => ['nullable', 'uuid', Rule::exists('log_locations', 'id')->where('organization_id', $organizationId)],
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'responsible_id' => ['nullable', 'uuid'],
            'department_id' => ['nullable', 'uuid', Rule::in(array_keys(Departments::names()))],
            // ADR-0040 O1: the accountable branch.
            'branch_id' => ['nullable', 'uuid', Rule::exists('log_branches', 'id')->where('organization_id', $organizationId)],
            'asset_tag' => ['nullable', 'string', 'max:60'],
            // ADR-0040 O2: the subcategory, within the chosen category.
            'subcategory_id' => ['nullable', 'uuid', Rule::exists('log_resource_subcategories', 'id')->where('organization_id', $organizationId)],
            'acquired_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            // ADR-0034 §6: identification, ownership and acquisition, operation.
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('log_resources', 'barcode')->where('organization_id', $organizationId)->ignore($resource?->id)],
            'ownership_type' => ['nullable', Rule::in(array_keys(LogResource::OWNERSHIP))],
            'purchase_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'purchase_currency' => ['nullable', 'required_with:purchase_cost', 'string', 'size:3', 'alpha'],
            'supplier' => ['nullable', 'string', 'max:160'],
            'purchase_reference' => ['nullable', 'string', 'max:80'],
            'invoice_reference' => ['nullable', 'string', 'max:80'],
            'lease_reference' => ['nullable', 'string', 'max:80'],
            'warranty_expires_on' => ['nullable', 'date_format:Y-m-d'],
            'useful_life_months' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'commissioned_on' => ['nullable', 'date_format:Y-m-d'],
            'condition' => ['nullable', Rule::in(array_keys(LogResource::CONDITIONS))],
            'lifecycle_stage' => ['nullable', Rule::in(['registered', 'received', 'commissioned', 'active'])],
            'metadata' => ['nullable', 'array'],
            'active' => ['boolean'],
        ], ['code.regex' => 'Letters, digits and dashes, such as GEN-01.', 'code.unique' => 'Another resource has this code.']);
        if (($data['responsible_id'] ?? null) !== null && ! WorkspaceMember::query()->ofUser($data['responsible_id'])->exists()) {
            throw ValidationException::withMessages(['responsible_id' => 'Choose a member of this workspace.']);
        }
        // ADR-0040 O2: specifications come from the category and subcategory (plus the template's);
        // an asset keeps the definitions it was registered with until it is reclassified.
        $categoryId = $data['category_id'] ?? ($resource !== null ? $resource->category_id : null) ?? ResourceCategories::guess($data['type'])?->id;
        $subcategoryId = $data['subcategory_id'] ?? null;
        // A type typed or kept without a subcategory chosen: its subcategory (made the first time).
        if ($subcategoryId === null && ($resource === null || $data['type'] !== $resource->type || ($data['category_id'] ?? null) !== $resource->category_id)
            && ($data['kind'] ?? $resource->kind ?? 'asset') === 'asset') {
            $subcategoryId = Classification::subcategoryFor($categoryId, (string) $data['type'])?->id;
        }
        if ($subcategoryId !== null && ResourceSubcategory::query()->whereKey($subcategoryId)->value('category_id') !== $categoryId) {
            throw ValidationException::withMessages(['subcategory_id' => 'Choose a subcategory of the chosen category.']);
        }
        $reclassified = $resource === null || ($subcategoryId !== null && $subcategoryId !== $resource->subcategory_id)
            || (($data['category_id'] ?? null) !== null && $data['category_id'] !== $resource->category_id);
        $templateFields = (array) ($resource !== null ? ($resource->template['fields'] ?? []) : (AssetTemplates::find($request->input('template'))['fields'] ?? []));
        $specFields = $reclassified
            ? self::mergeFields(Classification::fields($categoryId, $subcategoryId ?? $resource?->subcategory_id), $templateFields)
            : (array) ($resource->spec_fields ?? $templateFields);
        [$metadata, $errors] = AssetTemplates::metadataInput($data['metadata'] ?? [], $request->has('metadata') ? $specFields : []);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $kind = $data['kind'] ?? $resource->kind ?? 'asset';
        // A monitored place says where it is.
        if ($kind === 'monitored_location' && ($data['location_id'] ?? null) === null) {
            throw ValidationException::withMessages(['location_id' => 'Choose the location this monitored place is.']);
        }
        $out = ['code' => $data['code'], 'name' => $data['name'], 'type' => trim($data['type']), 'kind' => $kind];
        // A category chosen is kept. None chosen: a new asset takes the one its type falls in
        // (LogResource::creating), a changed one keeps its own.
        if (($data['category_id'] ?? null) !== null) {
            $out['category_id'] = $data['category_id'];
        } elseif ($resource !== null && $resource->category_id === null) {
            $out['category_id'] = ResourceCategories::guess($data['type'])?->id;
        }
        foreach (['description', 'location_id', 'manufacturer', 'model', 'serial_number', 'responsible_id'] as $key) {
            $value = $data[$key] ?? null;
            $out[$key] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }
        // ADR-0033/0034: older forms send none of these, and keep what is there.
        foreach ([
            'branch_id', 'asset_tag', 'department_id', 'acquired_on', 'barcode', 'ownership_type', 'purchase_cost', 'purchase_currency', 'supplier',
            'purchase_reference', 'warranty_expires_on', 'useful_life_months', 'commissioned_on', 'condition',
            'invoice_reference', 'lease_reference',
        ] as $key) {
            if ($request->has($key)) {
                $value = $data[$key] ?? null;
                $out[$key] = is_string($value) && trim($value) !== '' ? trim($value) : (is_int($value) || is_float($value) ? $value : null);
            }
        }
        if (array_key_exists('purchase_cost', $out) && $out['purchase_cost'] === null) {
            $out['purchase_currency'] = null;
        }
        if ($subcategoryId !== null) {
            $out['subcategory_id'] = $subcategoryId;
        }
        if ($reclassified && $kind === 'asset') {
            $out['spec_fields'] = $specFields === [] ? null : array_map(fn ($f) => array_diff_key((array) $f, ['from' => true]), $specFields);
        }
        // ADR-0040 O1: an asset belongs to a branch the member reaches; a new one without one takes
        // its department's home branch, else the main branch (once the app keeps branches).
        if (($out['branch_id'] ?? null) !== null && ! MemberScopes::reachesBranch((string) $out['branch_id'])) {
            throw ValidationException::withMessages(['branch_id' => 'Choose a branch you look after.']);
        }
        if ($resource === null && ($out['branch_id'] ?? null) === null && $kind === 'asset' && Branch::query()->exists()) {
            $home = isset($out['department_id']) ? OrgDepartment::query()->whereKey($out['department_id'])->value('branch_id') : null;
            $out['branch_id'] = $home ?? Branch::query()->where('is_main', true)->value('id');
        }
        // A new asset may start before it is in use (registered, received, commissioned); later stages
        // move only through the audited lifecycle change.
        if ($resource === null && isset($data['lifecycle_stage'])) {
            $out['lifecycle_stage'] = $data['lifecycle_stage'];
        }
        // The details form sends every detail; the older quick form sends none and keeps them.
        if ($request->has('metadata')) {
            $out['metadata'] = $metadata === [] ? null : $metadata;
        } elseif ($resource === null) {
            $out['metadata'] = null;
        }
        // The older form sends "active"; the newer one the status.
        if (isset($data['status'])) {
            $out['status'] = $data['status'];
        } elseif (array_key_exists('active', $data)) {
            $out['status'] = $data['active'] ? 'active' : ($resource !== null && $resource->status === 'retired' ? 'retired' : 'inactive');
        }

        return $out;
    }

    /**
     * An optional first fuel rate given while registering (ADR-0031 §8).
     *
     * @return array<string, mixed>|null
     */
    private function fuelInput(Request $request): ?array
    {
        $fuel = $request->input('fuel');
        if (! is_array($fuel) || ! isset($fuel['rate']) || $fuel['rate'] === '') {
            return null;
        }

        return [
            'fuel_type' => $fuel['fuel_type'] ?? 'diesel', 'method' => $fuel['method'] ?? null, 'rate' => $fuel['rate'],
            'effective_from' => $fuel['effective_from'] ?? CarbonImmutable::now(Workspace::current()->timezone ?? 'UTC')->format('Y-m-d\TH:i'),
            'note' => 'Set when registered',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function locationInput(Request $request): array
    {
        $organizationId = app(CurrentTenant::class)->require()->id;

        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'uuid', Rule::exists('log_locations', 'id')->where('organization_id', $organizationId)],
            'active' => ['boolean'],
        ]);
    }
}
