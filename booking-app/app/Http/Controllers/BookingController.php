<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Enums\HallStatus;
use App\Http\Requests\BookingRequest;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Department;
use App\Models\Hall;
use App\Models\User;
use App\Services\Availability;
use App\Services\BookingService;
use App\Services\BookingVisibility;
use App\Services\RecurrenceRule;
use App\Support\Clock;
use App\Support\People;
use App\Support\Present;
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

    /** All bookings the person may see in full (their halls, or every hall). */
    public function index(Request $request): Response
    {
        $user = $this->user($request);
        abort_unless(BookingVisibility::seesOthers($user), 403);

        $query = BookingVisibility::scopeDetailed(Booking::query(), $user);
        $bookings = $this->filtered($query, $request)->paginate(20)->withQueryString();

        return Inertia::render('bookings/index', [
            'bookings' => $bookings->through(fn (Booking $b) => Present::booking($b, $user)),
            'filters' => $request->only(['q', 'status', 'hall', 'department', 'from', 'to', 'sort']),
            'halls' => Hall::query()->orderBy('name')->get(['id', 'name']),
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
            'history' => fn (Builder $q) => $q->where('ends_at', '<=', $now)->orderByDesc('starts_at'),
        ];
        $tab = array_key_exists($tab, $tabs) ? $tab : 'upcoming';

        $query = $base()->with('hall', 'organizer', 'department');
        $tabs[$tab]($query);
        if ($search = $request->string('q')->trim()->toString()) {
            $query->where(fn (Builder $q) => $q->where('title', 'ilike', "%{$search}%")->orWhere('reference', 'ilike', "%{$search}%"));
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
                'hall_id' => $request->integer('hall') ?: null,
                'date' => $request->query('date'),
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
        if ($ignore !== null) {
            $existing = Booking::query()->findOrFail($ignore);
            Gate::authorize('update', $existing);
        }

        $hall = Hall::query()->with('schedules', 'equipment')->findOrFail((int) $data['hall_id']);

        try {
            $rule = $request->rule();
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'problems' => [['code' => 'recurrence', 'message' => $e->getMessage()]], 'alternatives' => [], 'occurrences' => [], 'pending' => 0]);
        }

        if ($rule !== null) {
            $rows = $this->bookings->previewSeries($user, $data, $rule, $request->excludedDates());
            $failing = array_filter($rows, fn ($row) => ! $row['excluded'] && $row['problems'] !== []);

            return response()->json([
                'ok' => $failing === [] && count(array_filter($rows, fn ($r) => ! $r['excluded'])) > 0,
                'problems' => [],
                'alternatives' => [],
                'occurrences' => $rows,
                'pending' => 0,
                'autoApprove' => $this->bookings->autoApproves($hall, $user, $this->minutes($data)),
            ]);
        }

        [$startsAt, $endsAt] = $this->bookings->times($data['date'], $data['start_time'], $data['end_time']);
        $existingStart = $ignore ? Booking::query()->find($ignore)?->starts_at : null;
        $timesChanged = $existingStart === null || ! $existingStart->equalTo($startsAt);
        $problems = $this->availability->problems($hall, $startsAt, $endsAt, (int) $data['participants'], array_map('intval', array_filter((array) ($data['equipment'] ?? []))), $ignore, $timesChanged, $user);

        return response()->json([
            'ok' => $problems === [],
            'problems' => $problems,
            'alternatives' => $problems === [] ? [] : $this->availability->alternatives($hall, $startsAt, $endsAt, (int) $data['participants'], $ignore),
            'occurrences' => [],
            'pending' => $this->availability->pendingOverlaps($hall, $startsAt, $endsAt, $ignore),
            'autoApprove' => $this->bookings->autoApproves($hall, $user, (int) $startsAt->diffInMinutes($endsAt)),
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
            : "Booking request {$booking->reference} submitted. It is not confirmed until a hall manager approves it.");
    }

    public function show(Request $request, Booking $booking): Response
    {
        Gate::authorize('view', $booking);
        $user = $this->user($request);
        $booking->load('hall', 'organizer', 'creator', 'department', 'equipment', 'decider', 'canceller', 'series', 'history.user');

        $overlappingApproved = $booking->status === BookingStatus::Pending
            ? Booking::query()->with('hall', 'organizer', 'department')->where('hall_id', $booking->hall_id)->holding()
                ->whereKeyNot($booking->id)->overlapping($booking->starts_at, $booking->blocked_until)->get()
            : collect();
        $competing = $booking->status === BookingStatus::Pending
            ? Booking::query()->with('hall', 'organizer', 'department')->where('hall_id', $booking->hall_id)->where('status', 'pending')
                ->whereKeyNot($booking->id)->overlapping($booking->starts_at, $booking->blocked_until)->get()
            : collect();

        $occurrences = $booking->series
            ? $booking->series->bookings()->with('hall', 'organizer', 'department')->get()->map(fn (Booking $b) => Present::booking($b, $user))
            : null;

        return Inertia::render('bookings/show', [
            'booking' => Present::booking($booking, $user) + [
                'createdBy' => $booking->creator->name,
                'updatedAt' => Clock::dateTime($booking->updated_at),
                'additionalRequirements' => $booking->additional_requirements,
                'remarks' => $booking->remarks,
                'equipment' => $booking->equipment->map(fn ($e) => ['name' => $e->name, 'quantity' => (int) $e->pivot->quantity, 'countable' => $e->countable])->values(),
                'decidedBy' => $booking->decider?->name,
                'decidedAt' => Clock::dateTime($booking->decided_at),
                'decisionReason' => $booking->decision_reason,
                'cancelledBy' => $booking->canceller?->name,
                'cancelledAt' => Clock::dateTime($booking->cancelled_at),
                'cancellationReason' => $booking->cancellation_reason,
                'completedAt' => Clock::dateTime($booking->completed_at),
                'capacity' => $booking->hall->capacity,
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
        $booking->load('equipment', 'series');
        $local = Clock::local($booking->starts_at);

        return Inertia::render('bookings/form', [
            'mode' => 'edit',
            'booking' => [
                'id' => $booking->id,
                'reference' => $booking->reference,
                'status' => $booking->status->value,
                'series' => $booking->series ? ['reference' => $booking->series->reference, 'rule' => $booking->series->describe()] : null,
            ],
            'initial' => [
                'hall_id' => $booking->hall_id,
                'title' => $booking->title,
                'purpose' => $booking->purpose,
                'date' => $local->toDateString(),
                'start_time' => $local->format('H:i'),
                'end_time' => Clock::local($booking->ends_at)->format('H:i') === '00:00' ? '24:00' : Clock::local($booking->ends_at)->format('H:i'),
                'participants' => $booking->participants,
                'department_id' => $booking->department_id,
                'organizer_id' => $booking->organizer_id,
                'equipment' => $booking->equipment->mapWithKeys(fn ($e) => [$e->id => (int) $e->pivot->quantity]),
                'additional_requirements' => $booking->additional_requirements,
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

        $count = $this->bookings->cancel($this->user($request), $booking, $validated['reason'] ?? null, $booking->series_id ? ($validated['scope'] ?? 'single') : 'single');

        return back()->with('success', $count > 1 ? "{$count} bookings cancelled. The hall is available again." : "Booking {$booking->reference} cancelled. The hall is available again.");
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
        $query->with('hall', 'organizer', 'department');

        if ($search = $request->string('q')->trim()->toString()) {
            $query->where(fn (Builder $q) => $q->where('title', 'ilike', "%{$search}%")
                ->orWhere('reference', 'ilike', "%{$search}%")
                ->orWhereHas('organizer', fn (Builder $o) => $o->where('name', 'ilike', "%{$search}%")));
        }
        if (in_array($status = $request->query('status'), BookingStatus::values(), true)) {
            $query->where('status', $status);
        }
        if ($hall = $request->integer('hall')) {
            $query->where('hall_id', $hall);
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
            'halls' => Hall::query()->with('schedules', 'equipment')->where('status', HallStatus::Active->value)->orderBy('name')->get()
                ->map(fn (Hall $h) => Present::hall($h) + [
                    'hours' => $h->schedules->map(fn ($s) => ['weekday' => $s->weekday, 'opens' => $s->opens(), 'closes' => $s->closes()])->values(),
                    'equipment' => $h->equipment->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, 'quantity' => (int) $e->pivot->quantity, 'countable' => $e->countable])->values(),
                ]),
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

    /**
     * @param  array<string, mixed>  $data
     */
    private function minutes(array $data): int
    {
        [$s, $e] = $this->bookings->times((string) $data['date'], (string) $data['start_time'], (string) $data['end_time']);

        return (int) $s->diffInMinutes($e);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
