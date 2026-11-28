<?php

namespace App\Http\Controllers;

use App\Logbook\AssetAvailability;
use App\Logbook\AssetCheckouts;
use App\Logbook\AssetRequests;
use App\Logbook\Departments;
use App\Logbook\Dispatches;
use App\Logbook\Member;
use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetRequestLine;
use App\Logbook\Models\Dispatch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\ReservationExtension;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Recording;
use App\Logbook\ResourceCategories;
use App\Logbook\Tasks;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Asset requests, their approval, allocation and extensions, and the
 * availability calendar (ADR-0036 phase 2). Every rule lives in
 * AssetRequests and AssetAvailability; this only shapes pages.
 */
class AssetRequestController extends Controller
{
    public function index(Request $request): Response
    {
        $member = Member::current();
        abort_unless(AssetRequests::creates($member) || AssetRequests::seesAll($member) || $member->can(AssetRequests::VIEW_DEPARTMENT), 403);
        $tab = (string) $request->query('tab', 'mine');
        $query = AssetRequests::visible($member)->with('lines.resource:id,code,name', 'lines.category:id,name')->latest('created_at');
        match ($tab) {
            'review' => $query->whereIn('status', AssetRequest::PENDING),
            'allocate' => $query->whereIn('status', ['approved', 'partially_allocated']),
            'all' => null,
            default => $query->where('requested_by', $member->id),
        };
        if (($status = $request->query('status')) && is_string($status) && array_key_exists($status, AssetRequest::STATUSES)) {
            $query->where('status', $status);
        }
        if (($q = trim((string) $request->query('q'))) !== '') {
            $query->where(fn (Builder $w) => $w->where('reference', 'like', "%{$q}%")->orWhere('purpose', 'like', "%{$q}%")->orWhere('project', 'like', "%{$q}%"));
        }

        return Inertia::render('requests/index', [
            'requests' => $query->paginate(25)->withQueryString()->through(fn (AssetRequest $r) => self::row($r)),
            'tab' => $tab, 'filters' => ['status' => $request->query('status'), 'q' => $request->query('q')],
            'statuses' => self::pairs(AssetRequest::STATUSES),
            'counts' => [
                'review' => AssetRequests::approves($member) ? AssetRequests::visible($member)->whereIn('status', AssetRequest::PENDING)->count() : null,
                'allocate' => AssetRequests::allocates($member) ? AssetRequests::visible($member)->whereIn('status', ['approved', 'partially_allocated'])->count() : null,
            ],
            'can' => ['create' => AssetRequests::creates($member), 'approve' => AssetRequests::approves($member), 'allocate' => AssetRequests::allocates($member), 'all' => AssetRequests::seesAll($member)],
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless(AssetRequests::creates(), 403);
        $asset = is_string($request->query('asset')) ? LogResource::query()->where('kind', 'asset')->find($request->query('asset')) : null;

        return Inertia::render('requests/form', [
            'request' => null,
            'preset' => $asset !== null ? ['resource_id' => $asset->id] : null,
            'options' => self::formOptions(),
            'direct' => AssetRequests::allocates() && $request->boolean('direct'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->boolean('direct')) {
            $made = AssetRequests::bookDirectly($request->all(), $this->user());

            return to_route('requests.show', $made->id)->with('success', "{$made->reference} booked.");
        }
        $made = AssetRequests::save(null, $request->all(), $this->user());
        if ($request->boolean('submit')) {
            AssetRequests::submit($made, $this->user());

            return to_route('requests.show', $made->id)->with('success', "{$made->reference} sent for approval.");
        }

        return to_route('requests.show', $made->id)->with('success', "{$made->reference} saved as a draft.");
    }

    public function edit(string $id): Response
    {
        $found = AssetRequests::find($id);
        abort_unless($found->requested_by === $this->user()->id && in_array($found->status, ['draft', 'needs_info'], true), 403);

        return Inertia::render('requests/form', [
            'request' => self::detail($found, false), 'preset' => null, 'options' => self::formOptions(), 'direct' => false,
        ]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $found = AssetRequests::save(AssetRequests::find($id), $request->all(), $this->user());
        if ($request->boolean('submit')) {
            AssetRequests::submit($found, $this->user(), $request->string('answer')->toString());

            return to_route('requests.show', $found->id)->with('success', "{$found->reference} sent for approval.");
        }

        return to_route('requests.show', $found->id)->with('success', "{$found->reference} saved.");
    }

    public function show(string $id): Response
    {
        $found = AssetRequests::find($id);
        $member = Member::current();
        $mine = $found->requested_by === $member->id;
        $open = in_array($found->status, AssetRequest::ALLOCATING, true);
        $allocates = AssetRequests::allocates($member);

        return Inertia::render('requests/show', [
            'request' => self::detail($found, $allocates && $open),
            'members' => $allocates && $open ? WorkspaceMember::options() : [],
            'tripSheets' => $allocates && $open ? self::tripSheets() : [],
            'can' => [
                'edit' => $mine && in_array($found->status, ['draft', 'needs_info'], true),
                'submit' => $mine && in_array($found->status, ['draft', 'needs_info'], true),
                'decide' => ! $mine && AssetRequests::approves($member) && in_array($found->status, AssetRequest::PENDING, true),
                'allocate' => $allocates && $open,
                'cancel' => ! in_array($found->status, AssetRequest::ENDED, true) && ($mine || AssetRequests::approves($member) || $allocates),
                'decideExtensions' => AssetRequests::approves($member) || $allocates,
                'checkout' => AssetCheckouts::manages($member),
            ],
        ]);
    }

    public function submit(Request $request, string $id): RedirectResponse
    {
        $found = AssetRequests::submit(AssetRequests::find($id), $this->user(), $request->string('answer')->toString());

        return back()->with('success', $found->status === 'approved' ? "{$found->reference} approved under the booking rules." : "{$found->reference} sent for approval.");
    }

    public function review(string $id): RedirectResponse
    {
        AssetRequests::review(AssetRequests::find($id), $this->user());

        return back()->with('success', 'Marked as under review.');
    }

    public function askInfo(Request $request, string $id): RedirectResponse
    {
        AssetRequests::askInfo(AssetRequests::find($id), $this->user(), $request->string('reason')->toString());

        return back()->with('success', 'Sent back to the requester for more information.');
    }

    public function approve(Request $request, string $id): RedirectResponse
    {
        $found = AssetRequests::approve(AssetRequests::find($id), $this->user(), $request->string('reason')->toString());

        return back()->with('success', "{$found->reference} approved.");
    }

    public function reject(Request $request, string $id): RedirectResponse
    {
        $found = AssetRequests::reject(AssetRequests::find($id), $this->user(), $request->string('reason')->toString());

        return back()->with('success', "{$found->reference} rejected.");
    }

    public function cancel(Request $request, string $id): RedirectResponse
    {
        $found = AssetRequests::cancel(AssetRequests::find($id), $this->user(), $request->string('reason')->toString());

        return back()->with('success', "{$found->reference} cancelled.");
    }

    public function allocate(Request $request, string $id, string $line): RedirectResponse
    {
        $found = AssetRequests::find($id);
        $line = AssetRequestLine::query()->where('request_id', $found->id)->findOrFail($line);
        $ids = $request->input('resource_ids');
        AssetRequests::allocate($found, $line, is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [], $request->string('operator_id')->toString() ?: null, $this->user());

        return back()->with('success', 'Assets reserved for the request.');
    }

    public function replace(Request $request, string $allocation): RedirectResponse
    {
        AssetRequests::replace(self::allocation($allocation), $request->string('resource_id')->toString(), $request->string('reason')->toString(), $this->user());

        return back()->with('success', 'Asset replaced.');
    }

    public function release(Request $request, string $allocation): RedirectResponse
    {
        AssetRequests::release(self::allocation($allocation), $request->string('reason')->toString(), $this->user());

        return back()->with('success', 'Asset taken back.');
    }

    public function finish(string $allocation): RedirectResponse
    {
        AssetRequests::finish(self::allocation($allocation), $this->user());

        return back()->with('success', 'Booking marked finished.');
    }

    public function extend(Request $request, string $allocation): RedirectResponse
    {
        AssetRequests::askExtension(self::allocation($allocation), $request->input('requested_ends_at'), $request->string('reason')->toString(), $this->user());

        return back()->with('success', 'Extension asked for.');
    }

    public function decideExtension(Request $request, string $extension): RedirectResponse
    {
        $found = ReservationExtension::query()->findOrFail($extension);
        abort_if($found->request_id === null, 404);
        AssetRequests::find($found->request_id);
        $approve = $request->boolean('approve');
        AssetRequests::decideExtension($found, $approve, $request->string('reason')->toString(), $this->user());

        return back()->with('success', $approve ? 'Extension approved.' : 'Extension refused.');
    }

    /** Plans a vehicle trip inside a booking (ADR-0036 phase 4): driver = operator, else requester. */
    public function planTrip(Request $request, string $allocation): RedirectResponse
    {
        abort_unless(AssetRequests::allocates(), 403, 'Only asset allocators plan trips from bookings.');
        $found = self::allocation($allocation);
        $booking = AssetRequests::find($found->request_id);
        $sheet = LogSheet::query()->findOrFail($request->string('sheet_id')->toString());
        Dispatches::plan($sheet, [
            'allocation_id' => $found->id, 'resource_id' => $found->log_resource_id,
            'user_id' => $request->string('user_id')->toString() ?: ($found->operator_id ?? $booking->requested_by),
            'planned_on' => $request->string('planned_on')->toString(), 'planned_time' => $request->string('planned_time')->toString() ?: null,
            'destination' => $request->string('destination')->toString() ?: $booking->destination, 'purpose' => $booking->purpose,
        ], $this->user());

        return back()->with('success', 'Trip planned.');
    }

    /**
     * The availability calendar: assets as rows, holds as bars, over a day,
     * week, month or a free range (at most three months). Details are
     * redacted for viewers without reach.
     */
    public function calendar(Request $request): Response
    {
        abort_unless(AssetAvailability::views(), 403);
        $view = in_array($request->query('view'), ['day', 'week', 'month', 'timeline'], true) ? (string) $request->query('view') : 'week';
        $date = is_string($request->query('date')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->query('date')) ? $request->query('date') : substr(AssetAvailability::local(CarbonImmutable::now()), 0, 10);
        if ($request->query('view') === null || $view === 'week') {
            $date = CarbonImmutable::parse($date)->startOfWeek()->toDateString();
        } elseif ($view === 'month') {
            $date = substr($date, 0, 8).'01';
        }
        [$start] = AssetAvailability::day($date);
        $days = match ($view) {
            'day' => 1,
            'week' => 7,
            'month' => CarbonImmutable::parse($date)->daysInMonth,
            default => max(1, min(92, (int) $request->query('days', 14))),
        };
        $end = $start->addDays($days);
        $assets = LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])->with('location:id,name')->orderBy('code');
        foreach (['category' => 'category_id', 'location' => 'location_id'] as $param => $column) {
            if (is_string($v = $request->query($param)) && $v !== '') {
                $assets->where($column, $v);
            }
        }
        if (is_string($a = $request->query('asset')) && $a !== '') {
            $assets->whereKey($a);
        }
        $list = $assets->limit(80)->get();
        $rows = AssetAvailability::window(array_values($list->pluck('id')->map(fn ($id) => (string) $id)->all()), $start, $end);
        $kind = is_string($request->query('kind')) ? $request->query('kind') : '';
        $project = trim((string) $request->query('project'));
        $department = is_string($request->query('department')) ? $request->query('department') : '';
        $user = is_string($request->query('user')) ? $request->query('user') : '';

        return Inertia::render('resources/calendar', [
            'view' => $view, 'date' => $date, 'from' => $start->toIso8601String(), 'to' => $end->toIso8601String(), 'days' => $days,
            'assets' => $list->map(function (LogResource $r) use ($rows, $kind, $project, $department, $user) {
                $holds = array_values(array_filter($rows[$r->id] ?? [], fn (array $h) => ($kind === '' || $h['kind'] === $kind)
                    && ($project === '' || stripos((string) $h['project'], $project) !== false)
                    && ($department === '' || $h['departmentId'] === $department)
                    && ($user === '' || in_array($user, [$h['forUserId'], $h['operatorId']], true))));

                return ['id' => $r->id, 'label' => $r->label(), 'location' => $r->location?->name, 'holds' => AssetAvailability::redact($holds)];
            })->values()->all(),
            'filters' => $request->only(['category', 'location', 'asset', 'kind', 'project', 'department', 'user']),
            'options' => [
                'categories' => ResourceCategories::all(false)->map(fn (ResourceCategory $c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
                'locations' => Location::query()->orderBy('name')->get(['id', 'name'])->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->name])->values()->all(),
                'departments' => self::pairs(Departments::names()),
                'kinds' => self::pairs(['request' => 'Booking', 'rental' => 'Rental', 'trip' => 'Trip', 'manual' => 'Held', 'hired_in' => 'Hired in', 'maintenance' => 'Maintenance', 'restricted' => 'Restricted']),
                'members' => WorkspaceMember::options(),
            ],
            'canRequest' => AssetRequests::creates(),
        ]);
    }

    // ---- shaping ----

    private static function allocation(string $id): AssetAllocation
    {
        $found = AssetAllocation::query()->findOrFail($id);
        AssetRequests::find($found->request_id);

        return $found;
    }

    /** @return array<string, mixed> */
    private static function row(AssetRequest $r): array
    {
        return [
            'id' => $r->id, 'reference' => $r->reference, 'purpose' => $r->purpose, 'project' => $r->project,
            'status' => $r->status, 'statusLabel' => AssetRequest::STATUSES[$r->status], 'priority' => $r->priority,
            'startsAt' => AssetAvailability::local($r->starts_at), 'endsAt' => AssetAvailability::local($r->ends_at),
            'requester' => Tasks::name($r->requested_by), 'department' => $r->department_id !== null ? (Departments::names()[$r->department_id] ?? null) : null,
            'assets' => $r->lines->map(fn (AssetRequestLine $l) => $l->resource !== null ? $l->resource->label() : $l->quantity.' × '.($l->category->name ?? '?'))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private static function detail(AssetRequest $r, bool $candidates): array
    {
        $r->load('lines.resource:id,code,name', 'lines.category:id,name', 'location:id,name');
        $allocations = AssetAllocation::query()->where('request_id', $r->id)->with('resource:id,code,name,category_id,condition', 'reservation')->orderBy('created_at')->get();
        $extensions = ReservationExtension::query()->where('request_id', $r->id)->orderByDesc('created_at')->get();
        $labels = $allocations->mapWithKeys(fn (AssetAllocation $a) => [(string) $a->reservation_id => $a->resource->label()]);

        return [
            ...self::row($r),
            'destination' => $r->destination, 'locationId' => $r->location_id, 'location' => $r->location?->name, 'requirements' => $r->requirements,
            'operatorNeeded' => $r->operator_needed, 'departmentId' => $r->department_id, 'revision' => $r->revision,
            'startsAtInput' => str_replace(' ', 'T', AssetAvailability::local($r->starts_at)), 'endsAtInput' => str_replace(' ', 'T', AssetAvailability::local($r->ends_at)),
            'infoRequested' => $r->info_requested, 'decisionNote' => $r->decision_note, 'decidedBy' => $r->decided_by !== null ? Tasks::name($r->decided_by) : null,
            'cancelReason' => $r->cancel_reason,
            'lines' => $r->lines->map(fn (AssetRequestLine $l) => [
                'id' => $l->id, 'resourceId' => $l->log_resource_id, 'categoryId' => $l->category_id, 'quantity' => $l->quantity, 'note' => $l->note,
                'label' => $l->resource !== null ? $l->resource->label() : ($l->category->name ?? '?'),
                'given' => $allocations->where('line_id', $l->id)->where('status', 'active')->count(),
                'candidates' => $candidates ? AssetRequests::candidates($r, $l) : [],
            ])->values()->all(),
            'allocations' => $allocations->map(fn (AssetAllocation $a) => [
                'id' => $a->id, 'lineId' => $a->line_id, 'asset' => $a->resource->label(), 'resourceId' => $a->log_resource_id, 'status' => $a->status,
                'operator' => $a->operator_id !== null ? Tasks::name($a->operator_id) : null, 'reason' => $a->reason,
                'hold' => $a->reservation !== null ? ['reference' => $a->reservation->reference, 'status' => $a->reservation->status, 'handover' => $a->reservation->handover, 'flag' => $a->reservation->flag_reason,
                    'endsAt' => AssetAvailability::local($a->reservation->ends_at)] : null,
                'checkout' => CheckoutController::forAllocation($a),
                'trips' => Dispatch::query()->where('asset_allocation_id', $a->id)->orderBy('planned_on')->get()
                    ->map(fn (Dispatch $d) => ['id' => $d->id, 'day' => $d->planned_on->toDateString(), 'time' => $d->planned_time, 'status' => $d->status, 'driver' => Tasks::name($d->user_id)])->values()->all(),
                'hints' => $a->status === 'active' && $a->reservation?->status === 'confirmed' && AssetCheckouts::manages() ? CheckoutController::releaseHints($a->resource) : null,
            ])->values()->all(),
            'extensions' => $extensions->map(fn (ReservationExtension $e) => [
                'id' => $e->id, 'asset' => $labels[(string) $e->reservation_id] ?? '', 'from' => AssetAvailability::local($e->previous_ends_at),
                'to' => AssetAvailability::local($e->requested_ends_at), 'reason' => $e->reason, 'status' => $e->status,
                'requestedBy' => Tasks::name($e->requested_by), 'note' => $e->decision_note,
            ])->values()->all(),
        ];
    }

    /**
     * Open log sheets that record trips on an asset (they name a main asset).
     *
     * @return list<array{value: string, label: string}>
     */
    private static function tripSheets(): array
    {
        return array_values(LogSheet::query()->with('publishedVersion')->orderBy('code')->get()
            ->filter(fn (LogSheet $s) => $s->open() && $s->publishedVersion !== null && Recording::subjectField($s->publishedVersion) !== null)
            ->map(fn (LogSheet $s) => ['value' => (string) $s->id, 'label' => "{$s->code} · {$s->name}"])->values()->all());
    }

    /** @return array<string, mixed> */
    private static function formOptions(): array
    {
        return [
            'assets' => LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])->orderBy('code')->limit(500)->get(['id', 'code', 'name'])
                ->map(fn (LogResource $r) => ['value' => $r->id, 'label' => $r->label()])->values()->all(),
            'categories' => ResourceCategories::all(false)->map(fn (ResourceCategory $c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
            'locations' => Location::query()->orderBy('name')->get(['id', 'name'])->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->name])->values()->all(),
            'departments' => self::pairs(Departments::names()),
            'priorities' => self::pairs(AssetRequest::PRIORITIES),
            'members' => AssetRequests::allocates() ? WorkspaceMember::options() : [],
        ];
    }

    /**
     * @param  array<string, string>  $map
     * @return list<array{value: string, label: string}>
     */
    private static function pairs(array $map): array
    {
        return array_map(fn ($v, $l) => ['value' => (string) $v, 'label' => $l], array_keys($map), $map);
    }
}
