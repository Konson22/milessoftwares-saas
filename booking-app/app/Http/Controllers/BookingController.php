<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Enums\LineApproval;
use App\Enums\ResourceStatus;
use App\Exceptions\BookingConflict;
use App\Http\Requests\BookingRequest;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Department;
use App\Models\Resource;
use App\Models\ResourceType;
use App\Models\User;
use App\Services\Availability;
use App\Services\BookingPlan;
use App\Services\BookingService;
use App\Services\BookingVisibility;
use App\Services\RecurrenceRule;
use App\Support\Clock;
use App\Support\People;
use App\Support\Present;
use App\Support\Rules;
use App\Support\Search;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class BookingController extends Controller
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly Availability $availability,
    ) {}

    /** All bookings the person may see in full (their resources, or every resource). */
    public function index(Request $request): Response
    {
        $user = $this->user($request);
        abort_unless(BookingVisibility::seesOthers($user), 403);

        $query = BookingVisibility::scopeDetailed(Booking::query(), $user);
        $bookings = $this->filtered($query, $request)->paginate(20)->withQueryString();

        return Inertia::render('bookings/index', [
            'bookings' => $bookings->through(fn (Booking $b) => Present::booking($b, $user)),
            // An object even when empty: as a JSON array, filters.sort would be Array.prototype.sort.
            'filters' => (object) $request->only(['q', 'status', 'resource', 'type', 'department', 'from', 'to', 'sort']),
            'resources' => Resource::query()->orderBy('name')->get(['id', 'name']),
            'types' => ResourceType::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function mine(Request $request): Response
    {
        $user = $this->user($request);
        $tab = $request->string('tab', 'upcoming')->toString();
        $now = now();

        $base = fn () => Booking::query()->where(fn (Builder $q) => $q->where('organizer_id', $user->id)->orWhere('created_by', $user->id));
        $tabs = [
            'upcoming' => fn (Builder $q) => $q->whereIn('status', ['pending', 'approved'])->where('ends_at', '>', $now)->orderBy('starts_at'),
            'pending' => fn (Builder $q) => $q->where('status', 'pending')->orderBy('starts_at'),
            'approved' => fn (Builder $q) => $q->where('status', 'approved')->orderBy('starts_at'),
            'rejected' => fn (Builder $q) => $q->where('status', 'rejected')->orderByDesc('starts_at'),
            'cancelled' => fn (Builder $q) => $q->where('status', 'cancelled')->orderByDesc('starts_at'),
            'completed' => fn (Builder $q) => $q->where('status', 'completed')->orderByDesc('starts_at'),
            'expired' => fn (Builder $q) => $q->where('status', 'expired')->orderByDesc('starts_at'),
            'history' => fn (Builder $q) => $q->where('ends_at', '<=', $now)->orderByDesc('starts_at'),
        ];
        $tab = array_key_exists($tab, $tabs) ? $tab : 'upcoming';

        $query = $base()->with('lines.resource.type', 'organizer', 'department');
        $tabs[$tab]($query);
        if ($search = $request->string('q')->trim()->toString()) {
            $like = Search::contains($search);
            $query->where(fn (Builder $q) => $q->where('title', 'ilike', $like)->orWhere('reference', 'ilike', $like));
        }

        $counts = [];
        foreach ($tabs as $key => $apply) {
            $counting = $base();
            $apply($counting);
            $counts[$key] = $counting->reorder()->count();
        }

        return Inertia::render('bookings/mine', [
            'tab' => $tab,
            'counts' => $counts,
            'q' => $request->query('q'),
            'bookings' => $query->paginate(15)->withQueryString()->through(fn (Booking $b) => Present::booking($b, $user) + [
                'decisionReason' => $b->decision_reason,
                'cancellationReason' => $b->cancellation_reason,
            ]),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Booking::class);

        return Inertia::render('bookings/form', [
            'mode' => 'create',
            'booking' => null,
            'initial' => [
                'lines' => ($resource = $request->integer('resource')) ? [['resource_id' => $resource, 'quantity' => 1]] : [],
                'start_date' => $request->query('date'),
                'end_date' => $request->query('end_date') ?: $request->query('date'),
                'start_time' => $request->query('start'),
                'end_time' => $request->query('end'),
            ],
            ...$this->formOptions($this->user($request)),
        ]);
    }

    /**
     * Live check for the form: the reasons a request would be refused,
     * competing pending requests, free alternatives, and for a series each
     * occurrence. Nothing is written.
     */
    public function check(BookingRequest $request): JsonResponse
    {
        Gate::authorize('create', Booking::class);
        $user = $this->user($request);
        $data = $request->bookingData();
        $ignore = $request->integer('booking_id') ?: null;
        $existing = null;
        if ($ignore !== null) {
            $existing = Booking::query()->with('lines')->findOrFail($ignore);
            Gate::authorize('update', $existing);
        }

        try {
            $rule = $request->rule();
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'problems' => [['code' => 'recurrence', 'message' => $e->getMessage()]], 'alternatives' => [], 'occurrences' => [], 'pending' => 0]);
        }

        [$startsAt, $endsAt] = $this->bookings->times($data);
        $lines = BookingService::linesOf($data);
        $plan = BookingPlan::load($startsAt, $endsAt, $lines, isset($data['participants']) ? (int) $data['participants'] : null);
        $autoApprove = $plan->resources->every(fn (Resource $r) => $this->bookings->autoApproves($r, $user, $plan->minutes()));

        if ($rule !== null) {
            $rows = $this->bookings->previewSeries($user, $data, $rule, $request->excludedDates());
            $failing = array_filter($rows, fn ($row) => ! $row['excluded'] && $row['problems'] !== []);

            return response()->json([
                'ok' => $failing === [] && count(array_filter($rows, fn ($r) => ! $r['excluded'])) > 0,
                'problems' => [],
                'alternatives' => [],
                'occurrences' => $rows,
                'pending' => 0,
                'autoApprove' => $autoApprove,
            ]);
        }

        // Notice and advance limits apply to a new request, and to a change
        // of period or of what is booked (as BookingService::update).
        $checkNotice = $existing === null
            || ! $existing->starts_at->equalTo($startsAt)
            || ! $existing->ends_at->equalTo($endsAt)
            || array_diff(array_keys($lines), $existing->resourceIds()) !== [];
        $problems = $this->availability->problems($plan, $ignore, $checkNotice, $user);

        return response()->json([
            'ok' => $problems === [],
            'problems' => $problems,
            'alternatives' => $problems === [] ? [] : $this->availability->alternatives($plan, $ignore),
            'occurrences' => [],
            'pending' => $this->availability->pendingOverlaps($plan, $ignore),
            'autoApprove' => $autoApprove,
        ]);
    }

    public function store(BookingRequest $request): RedirectResponse
    {
        Gate::authorize('create', Booking::class);
        $user = $this->user($request);

        try {
            $rule = $request->rule();
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['recurrence.until' => $e->getMessage()]);
        }

        if ($rule !== null) {
            $series = $this->bookings->createSeries($user, $request->bookingData(), $rule, $request->excludedDates());
            $first = $series->bookings()->first();
            $status = $first?->status === BookingStatus::Approved ? 'approved' : 'submitted for approval';

            return redirect()->route('bookings.show', $first)->with('success', "Recurring booking {$series->reference} {$status}: {$series->bookings()->count()} occurrences.");
        }

        $booking = $this->bookings->create($user, $request->bookingData());

        return redirect()->route('bookings.show', $booking)->with('success', $booking->status === BookingStatus::Approved
            ? "Booking {$booking->reference} is confirmed (approved automatically)."
            : "Booking request {$booking->reference} submitted. It is not confirmed until it is approved.");
    }

    public function show(Request $request, Booking $booking): Response
    {
        Gate::authorize('view', $booking);
        $user = $this->user($request);
        $booking->load('lines.resource.type', 'lines.decider', 'organizer', 'creator', 'department', 'decider', 'canceller', 'series', 'history.user');

        // Bookings on the same resources and period: approved ones block a
        // pending request; other pending requests compete with it.
        $sharing = fn (string $status) => Booking::query()->with('lines.resource.type', 'organizer', 'department')
            ->where('status', $status)->whereKeyNot($booking->id)
            ->whereHas('lines', fn ($q) => $q->whereIn('resource_id', $booking->resourceIds())->overlapping($booking->starts_at, $booking->ends_at))
            ->orderBy('starts_at')->get();
        $overlappingApproved = $booking->status === BookingStatus::Pending ? $sharing(BookingStatus::Approved->value) : collect();
        // Other people's pending requests are shown only to those who decide
        // between them; the calendar hides them from everyone else too.
        $competing = $booking->status === BookingStatus::Pending && Gate::allows('decide', $booking)
            ? $sharing(BookingStatus::Pending->value)
            : collect();

        $occurrences = $booking->series
            ? $booking->series->bookings()->with('lines.resource.type', 'organizer', 'department')->get()->map(fn (Booking $b) => Present::booking($b, $user))
            : null;
        $full = BookingVisibility::canSeeDetails($user, $booking);

        return Inertia::render('bookings/show', [
            'booking' => Present::booking($booking, $user) + [
                'createdBy' => $booking->creator->name,
                'updatedAt' => Clock::dateTime($booking->updated_at),
                'remarks' => $booking->remarks,
                'lines' => $booking->lines->map(fn (BookingLine $l) => [
                    'id' => $l->id,
                    'resourceId' => $l->resource_id,
                    'name' => $l->resource->name,
                    'type' => $l->resource->type->name,
                    'kind' => $l->resource->type->kind->value,
                    'quantity' => $l->quantity,
                    'pooled' => $l->resource->isPooled(),
                    'seats' => $l->resource->seats,
                    'approval' => $full ? $l->approval->value : null,
                    'approvalLabel' => $full ? $l->approval->label() : null,
                    'decidedBy' => $full ? $l->decider?->name : null,
                    'decidedAt' => $full ? Clock::dateTime($l->decided_at) : null,
                    'canDecide' => $l->approval === LineApproval::Pending && BookingService::canDecide($user, $l),
                ])->values(),
                'decidedBy' => $booking->decider?->name,
                'decidedAt' => Clock::dateTime($booking->decided_at),
                'decisionReason' => $booking->decision_reason,
                'cancelledBy' => $booking->canceller?->name,
                'cancelledAt' => Clock::dateTime($booking->cancelled_at),
                'cancellationReason' => $booking->cancellation_reason,
                'completedAt' => Clock::dateTime($booking->completed_at),
                'series' => $booking->series ? ['id' => $booking->series->id, 'reference' => $booking->series->reference, 'rule' => $booking->series->describe(), 'isException' => $booking->is_series_exception] : null,
            ],
            'history' => $booking->history->map(fn ($h) => [
                'from' => $h->from_status?->value,
                'to' => $h->to_status->value,
                'by' => $h->user->name ?? 'System',
                'method' => $h->method,
                'reason' => $h->reason,
                'at' => Clock::dateTime($h->created_at),
            ]),
            'audit' => Gate::allows('audit.view') ? AuditLog::query()->where('entity_type', 'booking')->where('entity_id', $booking->id)
                ->orderBy('id')->get()->map(fn (AuditLog $a) => [
                    'id' => $a->id, 'action' => $a->action, 'user' => $a->user_name ?? 'System', 'at' => Clock::dateTime($a->created_at),
                    'old' => $a->old_values, 'new' => $a->new_values, 'ip' => $a->ip_address,
                ]) : null,
            'occurrences' => $occurrences,
            'conflicts' => $overlappingApproved->map(fn (Booking $b) => Present::booking($b, $user)),
            'competing' => $competing->map(fn (Booking $b) => Present::booking($b, $user)),
            'can' => [
                'update' => Gate::allows('update', $booking),
                'cancel' => Gate::allows('cancel', $booking),
                'cancelNeedsReason' => Gate::allows('cancelsForOthers', $booking),
                'decide' => Gate::allows('decide', $booking),
                'complete' => Gate::allows('complete', $booking),
            ],
        ]);
    }

    public function edit(Request $request, Booking $booking): Response
    {
        Gate::authorize('update', $booking);
        $booking->load('lines', 'series');
        $local = Clock::local($booking->starts_at);
        $localEnd = Clock::local($booking->ends_at);
        // A booking ending at midnight is shown as ending at 24:00 the day before.
        $endsAtMidnight = $localEnd->format('H:i') === '00:00';

        return Inertia::render('bookings/form', [
            'mode' => 'edit',
            'booking' => [
                'id' => $booking->id,
                'reference' => $booking->reference,
                'status' => $booking->status->value,
                'series' => $booking->series ? ['reference' => $booking->series->reference, 'rule' => $booking->series->describe()] : null,
            ],
            'initial' => [
                'lines' => $booking->lines->map(fn (BookingLine $l) => ['resource_id' => $l->resource_id, 'quantity' => $l->quantity])->values(),
                'title' => $booking->title,
                'purpose' => $booking->purpose,
                'start_date' => $local->toDateString(),
                'start_time' => $local->format('H:i'),
                'end_date' => $endsAtMidnight ? $localEnd->subDay()->toDateString() : $localEnd->toDateString(),
                'end_time' => $endsAtMidnight ? '24:00' : $localEnd->format('H:i'),
                'participants' => $booking->participants,
                'department_id' => $booking->department_id,
                'organizer_id' => $booking->organizer_id,
                'remarks' => $booking->remarks,
                'is_confidential' => $booking->is_confidential,
            ],
            ...$this->formOptions($this->user($request)),
        ]);
    }

    public function update(BookingRequest $request, Booking $booking): RedirectResponse
    {
        Gate::authorize('update', $booking);
        $scope = $booking->series_id ? ($request->input('scope') ?: 'single') : 'single';
        $data = $request->bookingData();
        if (! $this->user($request)->hasPermission('bookings.manage_all')) {
            $data['organizer_id'] = $booking->organizer_id;
        }

        $this->authorizeOccurrences($booking, $scope, 'update');

        $before = $booking->status;
        $changed = $this->bookings->update($this->user($request), $booking, $data, $scope);
        $booking->refresh();

        $message = match (true) {
            $changed === 0 => 'Nothing changed.',
            $before === BookingStatus::Approved && $booking->status === BookingStatus::Pending => "Booking {$booking->reference} changed. The change needs approval again; until then the slot is not confirmed.",
            $scope !== 'single' => "{$changed} occurrences updated.",
            default => "Booking {$booking->reference} updated.",
        };

        return redirect()->route('bookings.show', $booking)->with('success', $message);
    }

    public function cancel(Request $request, Booking $booking): RedirectResponse
    {
        Gate::authorize('cancel', $booking);
        $needsReason = Gate::allows('cancelsForOthers', $booking);
        $validated = $request->validate([
            'reason' => [$needsReason ? 'required' : 'nullable', 'string', 'max:1000'],
            'scope' => ['nullable', Rule::in(['single', 'future', 'all'])],
        ]);

        $scope = $booking->series_id ? ($validated['scope'] ?? 'single') : 'single';
        $this->authorizeOccurrences($booking, $scope, 'cancel');

        $count = $this->bookings->cancel($this->user($request), $booking, $validated['reason'] ?? null, $scope);

        return back()->with('success', $count > 1 ? "{$count} bookings cancelled. What they held is free again." : "Booking {$booking->reference} cancelled. What it held is free again.");
    }

    /**
     * A series-wide change or cancellation must be allowed for every
     * occurrence it reaches, not only the one it was started from: notice
     * windows and resource management apply to each. Refused occurrences are
     * listed, and nothing is changed.
     *
     * @param  'update'|'cancel'  $ability
     */
    private function authorizeOccurrences(Booking $booking, string $scope, string $ability): void
    {
        if ($scope === 'single' || $booking->series_id === null) {
            return;
        }

        $failed = [];
        foreach ($this->bookings->seriesTargets($booking, $scope === 'future') as $target) {
            $response = Gate::inspect($ability, $target);
            if ($response->denied()) {
                $failed[] = [
                    'date' => Clock::local($target->starts_at)->toDateString(),
                    'problems' => [['code' => 'not_allowed', 'message' => (string) ($response->message() ?: 'You cannot change this occurrence.')]],
                ];
            }
        }

        if ($failed !== []) {
            $verb = $ability === 'cancel' ? 'cancelled' : 'changed';
            throw new BookingConflict([], [], $failed, count($failed)." occurrences cannot be {$verb} by you. Choose this occurrence only, or start from a later one.");
        }
    }

    public function complete(Request $request, Booking $booking): RedirectResponse
    {
        Gate::authorize('complete', $booking);
        $this->bookings->complete($this->user($request), $booking);

        return back()->with('success', "Booking {$booking->reference} marked completed.");
    }

    /**
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    private function filtered(Builder $query, Request $request): Builder
    {
        $query->with('lines.resource.type', 'organizer', 'department');

        if ($search = $request->string('q')->trim()->toString()) {
            $like = Search::contains($search);
            $query->where(fn (Builder $q) => $q->where('title', 'ilike', $like)
                ->orWhere('reference', 'ilike', $like)
                ->orWhereHas('organizer', fn (Builder $o) => $o->where('name', 'ilike', $like)));
        }
        if (in_array($status = $request->query('status'), BookingStatus::values(), true)) {
            $query->where('status', $status);
        }
        if ($resource = $request->integer('resource')) {
            $query->forResources([$resource]);
        }
        if ($type = $request->integer('type')) {
            $query->whereHas('lines.resource', fn (Builder $r) => $r->where('resource_type_id', $type));
        }
        if ($department = $request->integer('department')) {
            $query->where('department_id', $department);
        }
        if (($from = $request->query('from')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $from)) {
            $query->where('starts_at', '>=', Clock::range((string) $from, (string) $from)[0]);
        }
        if (($to = $request->query('to')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $to)) {
            $query->where('starts_at', '<', Clock::range((string) $to, (string) $to)[1]);
        }

        return match ($request->query('sort')) {
            'oldest' => $query->orderBy('starts_at'),
            'created' => $query->orderByDesc('created_at'),
            default => $query->orderByDesc('starts_at'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(User $user): array
    {
        return [
            'resources' => Resource::query()->with('type', 'schedules')->where('status', ResourceStatus::Active->value)
                ->orderBy('name')->get()
                ->map(fn (Resource $r) => Present::resource($r) + [
                    'description' => $r->description,
                    'hours' => $r->schedules->map(fn ($s) => ['weekday' => $s->weekday, 'opens' => $s->opens(), 'closes' => $s->closes()])->values(),
                    'rules' => Rules::for($r),
                ])->values(),
            'types' => ResourceType::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (ResourceType $t) => ['id' => $t->id, 'name' => $t->name, 'kind' => $t->kind->value])->values(),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'organizers' => $user->hasPermission('bookings.manage_all')
                ? People::all()->load('member')->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'department_id' => $u->member?->department_id])->values()
                : null,
            'defaults' => [
                'department_id' => $user->departmentId(),
                'organizer_id' => $user->id,
            ],
            'rules' => [
                'minMinutes' => (int) Settings::get('min_duration_minutes'),
                'maxMinutes' => (int) Settings::get('max_duration_minutes'),
                'bufferMinutes' => (int) Settings::get('buffer_minutes'),
                'maxOccurrences' => RecurrenceRule::maxOccurrences(),
                'today' => Clock::today()->toDateString(),
            ],
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
