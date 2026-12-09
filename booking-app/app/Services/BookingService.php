<?php

namespace App\Services;

use App\Enums\ApprovalPolicy;
use App\Enums\BookingStatus;
use App\Enums\LineApproval;
use App\Exceptions\BookingConflict;
use App\Exceptions\InvalidTransition;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\BookingSeries;
use App\Models\BookingStatusHistory;
use App\Models\Resource;
use App\Models\User;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\References;
use App\Support\Rules;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every write to a booking (ADR-0042). Each operation runs in one
 * transaction that first locks the rows of the resources involved (in id
 * order), so two requests for the same resource are checked one after the
 * other; the rules are then checked again against committed data. For
 * exclusive resources the PostgreSQL exclusion constraint and block
 * triggers refuse anything that still overlaps (SQLSTATE 23P01, turned into
 * BookingConflict); pooled units are counted under the lock. Notifications
 * go out after commit.
 *
 * $data keys: title, purpose, start_date, start_time, end_date, end_time
 * (local), participants, department_id, organizer_id, remarks,
 * is_confidential, lines (list of {resource_id, quantity}).
 */
final class BookingService
{
    /** Lines whose resource takes its buffer from the workspace setting. */
    private const INHERITS_BUFFER = "NOT jsonb_exists(COALESCE(r.rules, '{}'::jsonb), 'buffer_minutes') AND NOT jsonb_exists(COALESCE(t.rules, '{}'::jsonb), 'buffer_minutes')";

    public function __construct(
        private readonly Availability $availability,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Booking
    {
        return $this->guarded(function () use ($actor, $data) {
            $lines = self::linesOf($data);
            $plan = $this->planFor($this->lockResources(array_keys($lines)), $data, $lines);

            $problems = $this->availability->problems($plan, viewer: $actor);
            if ($problems !== []) {
                throw new BookingConflict($problems, $this->availability->alternatives($plan));
            }

            $booking = $this->insert($actor, $plan, $data, null);
            $this->settleNewBooking($actor, $booking);

            return $booking;
        });
    }

    /**
     * Each occurrence of a series and what stands in its way (empty when it
     * can be booked). Excluded dates are listed as such.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $excluded
     * @return list<array{date: string, start: string, end: string, excluded: bool, problems: list<array{code: string, message: string}>}>
     */
    public function previewSeries(User $actor, array $data, RecurrenceRule $rule, array $excluded = []): array
    {
        $lines = self::linesOf($data);
        [$startsAt, $endsAt] = $this->times($data);
        $base = BookingPlan::load($startsAt, $endsAt, $lines, self::participantsOf($data));
        $rows = [];

        foreach ($rule->dates() as $date) {
            [$startsAt, $endsAt] = $this->timesOn($data, $date);
            $isExcluded = in_array($date, $excluded, true);
            $rows[] = [
                'date' => $date,
                'start' => substr((string) $data['start_time'], 0, 5),
                'end' => substr((string) $data['end_time'], 0, 5),
                'excluded' => $isExcluded,
                'problems' => $isExcluded ? [] : $this->availability->problems($base->at($startsAt, $endsAt), viewer: $actor),
            ];
        }

        return $rows;
    }

    /**
     * Creates every included occurrence, or nothing: an occurrence that
     * cannot be booked is reported, never skipped.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $excluded
     */
    public function createSeries(User $actor, array $data, RecurrenceRule $rule, array $excluded = []): BookingSeries
    {
        return $this->guarded(function () use ($actor, $data, $rule, $excluded) {
            $lines = self::linesOf($data);
            $base = $this->planFor($this->lockResources(array_keys($lines)), $data, $lines);
            $dates = array_values(array_diff($rule->dates(), $excluded));

            if ($dates === []) {
                throw new BookingConflict([['code' => 'recurrence', 'message' => 'The series has no occurrences left to book.']]);
            }

            $failed = [];
            foreach ($dates as $date) {
                $problems = $this->availability->problems($base->at(...$this->timesOn($data, $date)), viewer: $actor);
                if ($problems !== []) {
                    $failed[] = ['date' => $date, 'problems' => $problems];
                }
            }
            if ($failed !== []) {
                throw new BookingConflict([], [], $failed, count($failed).' of '.count($dates).' occurrences cannot be booked. Adjust the series or exclude those dates.');
            }

            $series = BookingSeries::query()->create([
                'reference' => References::series(Clock::now()->format('Y')),
                'organizer_id' => (string) ($data['organizer_id'] ?? $actor->id),
                'created_by' => $actor->id,
                'title' => $data['title'],
                'frequency' => $rule->frequency,
                'interval' => $rule->interval,
                'weekdays' => $rule->weekdays ?: null,
                'starts_on' => $rule->startsOn->toDateString(),
                'until' => $rule->until?->toDateString(),
                'max_occurrences' => $rule->count,
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'] === '24:00' ? '00:00' : $data['end_time'],
                'span_days' => self::spanDays($data),
                'lines' => array_map(fn ($id, $quantity) => ['resource_id' => $id, 'quantity' => $quantity], array_keys($lines), $lines),
                'excluded_dates' => $excluded ?: null,
            ]);

            Audit::record('series.created', $series, null, [
                'title' => $series->title, 'rule' => $series->describe(),
                'occurrences' => count($dates), 'excluded_dates' => $excluded,
            ]);

            $first = null;
            $last = null;
            foreach ($dates as $date) {
                $booking = $this->insert($actor, $base->at(...$this->timesOn($data, $date)), $data, $series->id);
                $this->settleNewBooking($actor, $booking, notify: false);
                $first ??= $booking;
                $last = $booking;
            }

            $summary = [count($dates).' occurrences: '.$series->describe().', '.Clock::date($first->starts_at).' to '.Clock::date($last->starts_at)];
            if ($first->status === BookingStatus::Approved) {
                $this->notifier->booking('approved', $first, null, null, $summary);
            } else {
                $this->notifier->booking('submitted', $first, $actor, null, $summary);
                $this->notifier->booking('approval_request', $first, $actor, null, $summary);
            }

            return $series;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  'single'|'future'|'all'  $scope
     * @return int bookings changed
     */
    public function update(User $actor, Booking $booking, array $data, string $scope = 'single'): int
    {
        return $this->guarded(function () use ($actor, $booking, $data, $scope) {
            $targets = $this->targets($booking, $scope);
            $lines = self::linesOf($data);
            $resourceIds = array_values(array_unique([...array_keys($lines), ...BookingLine::query()->whereIn('booking_id', $targets->modelKeys())->pluck('resource_id')->map(fn ($id) => (int) $id)->all()]));
            $resources = $this->lockResources($resourceIds);
            $base = $this->planFor($resources, $data, $lines);

            $failed = [];
            $plans = [];
            foreach ($targets as $target) {
                $target = Booking::query()->with('lines')->lockForUpdate()->findOrFail($target->id);
                if (! $target->status->isOpen()) {
                    continue;
                }
                $plan = $scope === 'single' ? $base : $base->at(...$this->timesOn($data, Clock::local($target->starts_at)->toDateString()));
                $changedWhere = ! $plan->startsAt->equalTo($target->starts_at) || ! $plan->endsAt->equalTo($target->ends_at)
                    || array_diff(array_keys($lines), $target->resourceIds()) !== [];
                $problems = $this->availability->problems($plan, $target->id, checkNotice: $changedWhere, viewer: $actor);
                if ($problems !== []) {
                    $failed[] = ['date' => Clock::local($plan->startsAt)->toDateString(), 'problems' => $problems];
                }
                $plans[] = [$target, $plan];
            }

            if ($failed !== []) {
                if ($scope === 'single') {
                    throw new BookingConflict($failed[0]['problems'], $this->availability->alternatives($base, $booking->id));
                }
                throw new BookingConflict([], [], $failed, count($failed).' occurrences cannot take this change.');
            }

            $changed = 0;
            foreach ($plans as [$target, $plan]) {
                // A series change is announced once, for its first occurrence.
                $changed += $this->applyChange($actor, $target, $plan, $data, $scope, notify: $changed === 0) ? 1 : 0;
            }

            if ($scope !== 'single' && $booking->series_id !== null) {
                BookingSeries::query()->whereKey($booking->series_id)->update([
                    'title' => $data['title'],
                    'start_time' => $data['start_time'],
                    'end_time' => $data['end_time'] === '24:00' ? '00:00' : $data['end_time'],
                    'span_days' => self::spanDays($data),
                    'lines' => json_encode(array_map(fn ($id, $quantity) => ['resource_id' => $id, 'quantity' => $quantity], array_keys($lines), $lines)),
                ]);
                Audit::record('series.updated', $booking->series, null, ['scope' => $scope, 'occurrences_changed' => $changed]);
            }

            return $changed;
        });
    }

    /**
     * Approves the lines this person decides. The booking is approved when
     * no line is left pending (every resource checked again first).
     *
     * @return bool whether the booking is now approved
     */
    public function approve(User $actor, Booking $booking, ?string $note = null): bool
    {
        return $this->guarded(function () use ($actor, $booking, $note) {
            $resources = $this->lockResources($booking->lines()->pluck('resource_id')->map(fn ($id) => (int) $id)->values()->all());
            $booking = Booking::query()->with('lines')->lockForUpdate()->findOrFail($booking->id);
            $this->assertTransition($booking, BookingStatus::Approved);
            if ($booking->starts_at->isPast()) {
                throw new BookingConflict([['code' => 'past', 'message' => 'This booking has already started; it can no longer be approved.']]);
            }

            $mine = $booking->lines->filter(fn (BookingLine $l) => $l->approval === LineApproval::Pending && self::canDecide($actor, $l));
            if ($mine->isEmpty()) {
                throw new InvalidTransition('Nothing in this booking is waiting for your approval.');
            }

            $plan = new BookingPlan($booking->starts_at, $booking->ends_at, self::linesOfBooking($booking), $resources->keyBy('id'), $booking->participants);
            $problems = $this->availability->problems($plan, $booking->id, checkNotice: false, viewer: $actor);
            if ($problems !== []) {
                throw new BookingConflict($problems);
            }

            foreach ($mine as $line) {
                $line->forceFill(['approval' => LineApproval::Approved, 'decided_by' => $actor->id, 'decided_at' => now()])->save();
            }
            $names = $mine->map(fn (BookingLine $l) => $resources->firstWhere('id', $l->resource_id)?->name)->filter()->implode(', ');
            Audit::record('booking.lines_approved', $booking, null, ['resources' => $names, 'note' => $note]);

            // $mine holds the same line objects, so the booking sees the decisions.
            if ($booking->lines->contains(fn (BookingLine $l) => $l->approval === LineApproval::Pending)) {
                return false;
            }

            $this->markApproved($booking, $actor, 'manual', $note);
            Audit::record('booking.approved', $booking, ['status' => 'pending'], ['status' => 'approved', 'method' => 'manual', 'note' => $note]);
            $this->notifier->booking('approved', $booking, $actor, $note);

            return true;
        });
    }

    public function reject(User $actor, Booking $booking, string $reason): void
    {
        $this->guarded(function () use ($actor, $booking, $reason) {
            $this->lockResources($booking->lines()->pluck('resource_id')->map(fn ($id) => (int) $id)->values()->all());
            $booking = Booking::query()->with('lines')->lockForUpdate()->findOrFail($booking->id);
            $this->assertTransition($booking, BookingStatus::Rejected);

            $mine = $booking->lines->filter(fn (BookingLine $l) => $l->approval === LineApproval::Pending && self::canDecide($actor, $l));
            if ($mine->isEmpty()) {
                throw new InvalidTransition('Nothing in this booking is waiting for your decision.');
            }
            foreach ($mine as $line) {
                $line->forceFill(['approval' => LineApproval::Rejected, 'decided_by' => $actor->id, 'decided_at' => now()])->save();
            }

            $from = $booking->status;
            $booking->forceFill([
                'status' => BookingStatus::Rejected,
                'approval_method' => 'manual',
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_reason' => $reason,
            ])->save();
            $this->history($booking, $from, BookingStatus::Rejected, $actor, 'manual', $reason);
            Audit::record('booking.rejected', $booking, ['status' => $from->value], ['status' => 'rejected', 'reason' => $reason]);
            $this->notifier->booking('rejected', $booking, $actor, $reason);
        });
    }

    /**
     * @param  'single'|'future'|'all'  $scope
     * @return int bookings cancelled
     */
    public function cancel(User $actor, Booking $booking, ?string $reason, string $scope = 'single'): int
    {
        return $this->guarded(function () use ($actor, $booking, $reason, $scope) {
            $this->lockResources($booking->lines()->pluck('resource_id')->map(fn ($id) => (int) $id)->values()->all());
            $targets = $this->targets($booking, $scope);
            $count = 0;

            foreach ($targets as $target) {
                $target = Booking::query()->lockForUpdate()->findOrFail($target->id);
                if ($scope === 'single') {
                    $this->assertTransition($target, BookingStatus::Cancelled);
                } elseif (! $target->status->canBecome(BookingStatus::Cancelled)) {
                    continue;
                }

                $from = $target->status;
                $target->forceFill([
                    'status' => BookingStatus::Cancelled,
                    'cancelled_by' => $actor->id,
                    'cancelled_at' => now(),
                    'cancellation_reason' => $reason,
                ])->save();
                $this->history($target, $from, BookingStatus::Cancelled, $actor, null, $reason);
                Audit::record('booking.cancelled', $target, ['status' => $from->value], ['status' => 'cancelled', 'reason' => $reason, 'scope' => $scope]);
                $count++;
            }

            if ($count > 0) {
                $lines = $scope === 'single' ? [] : ["{$count} occurrences of the series were cancelled."];
                $this->notifier->booking('cancelled', $booking->fresh() ?? $booking, $actor, $reason, $lines);
            }

            return $count;
        });
    }

    public function complete(?User $actor, Booking $booking): void
    {
        DB::transaction(function () use ($actor, $booking) {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $this->assertTransition($booking, BookingStatus::Completed);
            if ($booking->starts_at->isFuture()) {
                throw new InvalidTransition('A booking can be marked completed only once it has started.');
            }

            $booking->forceFill([
                'status' => BookingStatus::Completed,
                'completed_by' => $actor?->id,
                'completed_at' => now(),
            ])->save();
            $this->history($booking, BookingStatus::Approved, BookingStatus::Completed, $actor, $actor ? 'manual' : 'automatic', null);
            Audit::record('booking.completed', $booking, ['status' => 'approved'], ['status' => 'completed', 'method' => $actor ? 'manual' : 'automatic'], actor: $actor);
        });
    }

    /**
     * A request nobody decided before its start time: it can no longer be
     * approved, so it stops being pending and its organizer is told.
     * Returns false when it was decided in the meantime.
     */
    public function expire(Booking $booking): bool
    {
        return DB::transaction(function () use ($booking) {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            if ($booking->status !== BookingStatus::Pending || $booking->starts_at->isFuture()) {
                return false;
            }

            $reason = 'Not approved before the booking was due to start';
            $booking->forceFill(['status' => BookingStatus::Expired, 'approval_method' => 'automatic', 'decided_at' => now(), 'decision_reason' => $reason])->save();
            $this->history($booking, BookingStatus::Pending, BookingStatus::Expired, null, 'automatic', $reason);
            Audit::record('booking.expired', $booking, ['status' => 'pending'], ['status' => 'expired'], actor: null);
            $this->notifier->booking('expired', $booking);

            return true;
        });
    }

    /**
     * Applies a new workspace buffer to every line still to come whose
     * resource takes its buffer from the workspace setting (no override on
     * the resource or its type). A longer buffer that would make approved
     * bookings of an exclusive resource collide is refused, with the
     * bookings named, and nothing changes.
     *
     * @return int lines updated
     */
    public function applyBuffer(int $minutes): int
    {
        try {
            return DB::transaction(function () use ($minutes) {
                Resource::query()->orderBy('id')->lockForUpdate()->get();

                $clashes = $this->bufferClashes($minutes);
                if ($clashes !== []) {
                    throw ValidationException::withMessages(['buffer_minutes' => 'A '.$minutes.'-minute buffer would leave no gap between: '.implode('; ', $clashes).'. Move or cancel those bookings first, or choose a shorter buffer.']);
                }

                return DB::update(
                    "UPDATE booking_lines l SET blocked_until = l.ends_at + make_interval(mins => ?)
                     FROM bookings b, resources r JOIN resource_types t ON t.id = r.resource_type_id
                     WHERE b.id = l.booking_id AND r.id = l.resource_id AND l.organization_id = ?
                       AND b.status IN ('pending', 'approved') AND l.ends_at > ? AND ".self::INHERITS_BUFFER,
                    [$minutes, Tenant::id(), now()],
                );
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23P01') {
                throw ValidationException::withMessages(['buffer_minutes' => 'Bookings changed while the buffer was being applied. Try again.']);
            }
            throw $e;
        }
    }

    /**
     * Whether this person approves a line: everything, or the resources
     * they run.
     */
    public static function canDecide(User $user, BookingLine $line): bool
    {
        return $user->hasPermission('approvals.manage_all')
            || ($user->hasPermission('approvals.manage') && $user->manages($line->resource_id));
    }

    /**
     * Whether a request for this resource is approved without waiting for
     * a manager. Every booking rule has already been checked by then.
     */
    public function autoApproves(Resource $resource, User $actor, int $minutes): bool
    {
        return match ($resource->approval_policy) {
            ApprovalPolicy::Automatic => true,
            ApprovalPolicy::Manual => false,
            ApprovalPolicy::Authorized => ($resource->auto_approve_max_minutes === null || $minutes <= $resource->auto_approve_max_minutes)
                && ($actor->hasPermission('bookings.auto_approve')
                    || $actor->manages($resource)
                    || $resource->autoApprovers()->whereKey($actor->id)->exists()),
        };
    }

    /**
     * The period of a request, in UTC.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function times(array $data): array
    {
        $startDate = (string) $data['start_date'];
        $endDate = (string) ($data['end_date'] ?? $startDate);
        $end = substr((string) $data['end_time'], 0, 5);

        return [
            Clock::at($startDate, (string) $data['start_time']),
            $end === '24:00' ? Clock::at($endDate, '00:00')->addDay() : Clock::at($endDate, $end),
        ];
    }

    /**
     * The open, not yet started occurrences a series-wide change or
     * cancellation reaches: all of them, or this one and later ones.
     *
     * @return Collection<int, Booking>
     */
    public function seriesTargets(Booking $booking, bool $fromThisOne): Collection
    {
        return Booking::query()->where('series_id', $booking->series_id)
            ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Approved->value])
            ->where('starts_at', '>', now())
            ->when($fromThisOne, fn ($q) => $q->where('starts_at', '>=', $booking->starts_at))
            ->orderBy('starts_at')->get();
    }

    /**
     * resource id => quantity, in the order given; quantities of at least 1.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, int>
     */
    public static function linesOf(array $data): array
    {
        $lines = [];
        foreach ((array) ($data['lines'] ?? []) as $line) {
            $id = (int) ($line['resource_id'] ?? 0);
            if ($id > 0) {
                $lines[$id] = ($lines[$id] ?? 0) + max(1, (int) ($line['quantity'] ?? 1));
            }
        }

        return $lines;
    }

    /**
     * @return array<int, int>
     */
    public static function linesOfBooking(Booking $booking): array
    {
        return $booking->lines->mapWithKeys(fn (BookingLine $l) => [$l->resource_id => $l->quantity])->all();
    }

    // ------------------------------------------------------------------

    /**
     * @param  Collection<int, \App\Models\Resource>  $resources
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $lines
     */
    private function planFor(Collection $resources, array $data, array $lines): BookingPlan
    {
        [$startsAt, $endsAt] = $this->times($data);

        return new BookingPlan($startsAt, $endsAt, $lines, $resources->keyBy('id')->toBase(), self::participantsOf($data));
    }

    /**
     * An occurrence on $date keeps the request's times and span in days.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function timesOn(array $data, string $date): array
    {
        $end = CarbonImmutable::parse($date)->addDays(self::spanDays($data))->toDateString();

        return $this->times(['start_date' => $date, 'end_date' => $end] + $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function spanDays(array $data): int
    {
        $start = CarbonImmutable::parse((string) $data['start_date']);
        $end = CarbonImmutable::parse((string) ($data['end_date'] ?? $data['start_date']));

        return max(0, (int) $start->diffInDays($end));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function participantsOf(array $data): ?int
    {
        return isset($data['participants']) && $data['participants'] !== '' ? (int) $data['participants'] : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insert(User $actor, BookingPlan $plan, array $data, ?int $seriesId): Booking
    {
        $booking = Booking::query()->create([
            'reference' => References::booking(Clock::local($plan->startsAt)->format('Y')),
            'series_id' => $seriesId,
            'organizer_id' => (string) ($data['organizer_id'] ?? $actor->id),
            'department_id' => $data['department_id'] ?? $actor->departmentId(),
            'created_by' => $actor->id,
            'title' => $data['title'],
            'purpose' => $data['purpose'] ?? null,
            'starts_at' => $plan->startsAt,
            'ends_at' => $plan->endsAt,
            'participants' => $plan->participants,
            'remarks' => $data['remarks'] ?? null,
            'is_confidential' => (bool) ($data['is_confidential'] ?? false),
            'status' => BookingStatus::Pending,
        ]);

        foreach ($plan->lines as $resourceId => $quantity) {
            $resource = $plan->resource($resourceId);
            $booking->lines()->create([
                'resource_id' => $resourceId,
                'quantity' => $quantity,
                'starts_at' => $plan->startsAt,
                'ends_at' => $plan->endsAt,
                'blocked_until' => $plan->endsAt->addMinutes(Rules::get($resource, 'buffer_minutes')),
                'exclusive' => ! $resource->isPooled(),
                'approval' => $this->autoApproves($resource, $actor, $plan->minutes()) ? LineApproval::NotRequired : LineApproval::Pending,
            ]);
        }

        $booking->load('lines.resource');
        $this->history($booking, null, BookingStatus::Pending, $actor, null, null);
        Audit::record('booking.created', $booking, null, $this->snapshot($booking));

        return $booking;
    }

    private function settleNewBooking(User $actor, Booking $booking, bool $notify = true): void
    {
        if (! $booking->lines->contains(fn (BookingLine $l) => $l->approval === LineApproval::Pending)) {
            $this->markApproved($booking, null, 'automatic', 'Approved automatically');
            if ($notify) {
                $this->notifier->booking('approved', $booking);
            }

            return;
        }

        if ($notify) {
            $this->notifier->booking('submitted', $booking, $actor);
            $this->notifier->booking('approval_request', $booking, $actor);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  'single'|'future'|'all'  $scope
     */
    private function applyChange(User $actor, Booking $target, BookingPlan $plan, array $data, string $scope, bool $notify): bool
    {
        $before = $this->snapshot($target->load('lines.resource'));
        $oldLines = self::linesOfBooking($target);

        $target->fill([
            'title' => $data['title'],
            'purpose' => $data['purpose'] ?? null,
            'department_id' => $data['department_id'] ?? $target->department_id,
            'starts_at' => $plan->startsAt,
            'ends_at' => $plan->endsAt,
            'participants' => $plan->participants,
            'remarks' => $data['remarks'] ?? null,
            'is_confidential' => (bool) ($data['is_confidential'] ?? false),
        ]);
        if ($scope === 'single' && $target->series_id !== null && ($target->isDirty(['starts_at', 'ends_at']) || $oldLines !== $plan->lines)) {
            $target->is_series_exception = true;
        }

        $timesChanged = $target->isDirty(['starts_at', 'ends_at']);
        $morePeople = $plan->participants !== null && $plan->participants > (int) $target->getOriginal('participants');
        if (! $target->isDirty() && $oldLines === $plan->lines) {
            return false;
        }

        // A line needs a decision again when its resource is new, it takes
        // more units, or the period moved (unless it approves automatically).
        $reapprove = [];
        foreach ($plan->lines as $resourceId => $quantity) {
            $material = $timesChanged || $morePeople || ! isset($oldLines[$resourceId]) || $quantity > $oldLines[$resourceId];
            $reapprove[$resourceId] = $material
                ? ($this->autoApproves($plan->resource($resourceId), $actor, $plan->minutes()) ? LineApproval::NotRequired : LineApproval::Pending)
                : null;
        }

        $from = $target->status;
        $needsDecision = in_array(LineApproval::Pending, $reapprove, true)
            || $target->lines->contains(fn (BookingLine $l) => $l->approval === LineApproval::Pending && isset($plan->lines[$l->resource_id]) && $reapprove[$l->resource_id] === null);
        $outcome = null;
        if ($from === BookingStatus::Approved && $needsDecision) {
            // A confirmed booking changed in a way a manager must see again:
            // it goes back to waiting and releases its resources.
            $target->forceFill(['status' => BookingStatus::Pending, 'approval_method' => null, 'decided_by' => null, 'decided_at' => null, 'decision_reason' => null]);
            $outcome = 'pending';
        } elseif ($from === BookingStatus::Approved && in_array(LineApproval::NotRequired, $reapprove, true)) {
            $outcome = 'kept';
        }

        // Pending first, so the lines can move without holding.
        $target->save();
        $this->syncLines($target, $plan, $reapprove);
        if ($from === BookingStatus::Pending && ! $needsDecision) {
            $this->markApproved($target, null, 'automatic', 'Approved automatically after a change');
            $outcome = 'approved';
        }

        if ($outcome === 'kept') {
            $this->history($target, $from, BookingStatus::Approved, $actor, 'automatic', 'Changed and approved again automatically');
            $this->notifyDisplaced($target);
        } elseif ($outcome === 'pending') {
            $this->history($target, $from, BookingStatus::Pending, $actor, null, 'Changed after approval: waiting for approval again');
        }

        Audit::record('booking.updated', $target, $before, $this->snapshot($target->load('lines.resource')) + ($outcome ? ['reapproval' => $outcome] : []));

        if ($notify) {
            $this->notifier->booking('modified', $target, $actor);
            if ($outcome === 'pending') {
                $this->notifier->booking('approval_request', $target, $actor);
            }
        }

        return true;
    }

    /**
     * Makes the booking's lines match the plan: removed resources go, new
     * ones come, kept ones move to the new period.
     *
     * @param  array<int, LineApproval|null>  $approvals  null: keep the line's decision
     */
    private function syncLines(Booking $booking, BookingPlan $plan, array $approvals): void
    {
        $booking->lines()->whereNotIn('resource_id', array_keys($plan->lines))->delete();
        $existing = $booking->lines()->get()->keyBy('resource_id');

        foreach ($plan->lines as $resourceId => $quantity) {
            $resource = $plan->resource($resourceId);
            $values = [
                'quantity' => $quantity,
                'starts_at' => $plan->startsAt,
                'ends_at' => $plan->endsAt,
                'blocked_until' => $plan->endsAt->addMinutes(Rules::get($resource, 'buffer_minutes')),
                'exclusive' => ! $resource->isPooled(),
            ];
            if ($approvals[$resourceId] !== null) {
                $values += ['approval' => $approvals[$resourceId], 'decided_by' => null, 'decided_at' => null];
            }

            $line = $existing->get($resourceId);
            if ($line instanceof BookingLine) {
                $line->forceFill($values)->save();
            } else {
                $booking->lines()->create(['resource_id' => $resourceId] + $values + ['approval' => LineApproval::Pending]);
            }
        }
        $booking->load('lines.resource');
    }

    private function markApproved(Booking $booking, ?User $actor, string $method, ?string $reason): void
    {
        $from = $booking->status;
        $booking->forceFill([
            'status' => BookingStatus::Approved,
            'approval_method' => $method,
            'decided_by' => $actor?->id,
            'decided_at' => now(),
            'decision_reason' => $reason,
        ])->save();
        $this->history($booking, $from, BookingStatus::Approved, $actor, $method, $reason);
        if ($method === 'automatic') {
            Audit::record('booking.approved', $booking, ['status' => $from->value], ['status' => 'approved', 'method' => 'automatic', 'reason' => $reason]);
        }
        $this->notifyDisplaced($booking);
    }

    /**
     * Pending requests that wanted what a booking has just been approved
     * for, and can no longer have all of it: their organizers are told to
     * pick another time or resource. The approved booking is not named.
     */
    private function notifyDisplaced(Booking $approved): void
    {
        $approved->loadMissing('lines.resource');
        $notified = [];
        foreach ($approved->lines as $line) {
            $rivals = Booking::query()->where('status', BookingStatus::Pending->value)->whereKeyNot($approved->id)
                ->whereHas('lines', fn ($q) => $q->where('resource_id', $line->resource_id)->overlapping($line->starts_at, $line->blocked_until))
                ->with('lines')->get();
            foreach ($rivals as $rival) {
                if (isset($notified[$rival->id])) {
                    continue;
                }
                $wanted = $rival->lines->firstWhere('resource_id', $line->resource_id);
                $stillFits = $wanted instanceof BookingLine && $line->resource->isPooled()
                    && $wanted->quantity <= $this->availability->freeUnits($line->resource, $wanted->starts_at, $wanted->blocked_until, $rival->id);
                if (! $stillFits) {
                    $notified[$rival->id] = true;
                    $this->notifier->booking('slot_taken', $rival);
                }
            }
        }
    }

    /**
     * Approved lines of exclusive resources that a workspace buffer of
     * $minutes would push into the next approved line or block.
     *
     * @return list<string>
     */
    private function bufferClashes(int $minutes): array
    {
        $bookings = DB::table('booking_lines as l')
            ->join('booking_lines as o', fn ($j) => $j->on('o.resource_id', '=', 'l.resource_id')->on('o.id', '!=', 'l.id'))
            ->join('bookings as a', 'a.id', '=', 'l.booking_id')
            ->join('bookings as b', 'b.id', '=', 'o.booking_id')
            ->join('resources as r', 'r.id', '=', 'l.resource_id')
            ->join('resource_types as t', 't.id', '=', 'r.resource_type_id')
            ->where('l.organization_id', Tenant::id())
            ->where('l.holds', true)->where('o.holds', true)->where('l.exclusive', true)
            ->where('l.ends_at', '>', now())
            ->whereColumn('o.starts_at', '>=', 'l.ends_at')
            ->whereRaw('l.ends_at + make_interval(mins => ?) > o.starts_at', [$minutes])
            ->whereRaw(self::INHERITS_BUFFER)
            ->orderBy('o.starts_at')->limit(10)
            ->get(['a.reference as first', 'b.reference as second', 'r.name as resource'])
            ->map(fn ($r) => "{$r->first} and {$r->second} ({$r->resource})");

        $blocks = DB::table('booking_lines as l')
            ->join('bookings as a', 'a.id', '=', 'l.booking_id')
            ->join('resource_blocks as x', 'x.resource_id', '=', 'l.resource_id')
            ->join('resources as r', 'r.id', '=', 'l.resource_id')
            ->join('resource_types as t', 't.id', '=', 'r.resource_type_id')
            ->where('l.organization_id', Tenant::id())
            ->where('l.holds', true)->where('l.exclusive', true)->whereNull('x.cancelled_at')
            ->where('l.ends_at', '>', now())
            ->whereColumn('x.starts_at', '>=', 'l.ends_at')
            ->whereRaw('l.ends_at + make_interval(mins => ?) > x.starts_at', [$minutes])
            ->whereRaw(self::INHERITS_BUFFER)
            ->orderBy('x.starts_at')->limit(10)
            ->get(['a.reference as first', 'x.title as block', 'r.name as resource'])
            ->map(fn ($r) => "{$r->first} and the block “{$r->block}” ({$r->resource})");

        return array_values($bookings->merge($blocks)->all());
    }

    private function assertTransition(Booking $booking, BookingStatus $to): void
    {
        if (! $booking->status->canBecome($to)) {
            throw InvalidTransition::between($booking->status, $to);
        }
    }

    private function history(Booking $booking, ?BookingStatus $from, BookingStatus $to, ?User $actor, ?string $method, ?string $reason): void
    {
        BookingStatusHistory::query()->create([
            'booking_id' => $booking->id,
            'from_status' => $from,
            'to_status' => $to,
            'user_id' => $actor?->id,
            'method' => $method,
            'reason' => $reason,
        ]);
    }

    /**
     * @return Collection<int, Booking>
     */
    private function targets(Booking $booking, string $scope): Collection
    {
        if ($scope === 'single' || $booking->series_id === null) {
            return new Collection([$booking]);
        }

        return $this->seriesTargets($booking, $scope === 'future');
    }

    /**
     * Locks the resources' rows (in id order, so two transactions never wait
     * on each other) and returns them with type and hours loaded.
     *
     * @param  array<int>  $ids  any order, duplicates allowed
     * @return Collection<int, \App\Models\Resource>
     */
    private function lockResources(array $ids): Collection
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $resources = Resource::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        if ($resources->count() !== count($ids)) {
            abort(404);
        }
        $resources->load('type', 'schedules');

        return $resources;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Booking $booking): array
    {
        return [
            'reference' => $booking->reference,
            'title' => $booking->title,
            'resources' => $booking->describeResources(),
            'starts_at' => Clock::iso($booking->starts_at),
            'ends_at' => Clock::iso($booking->ends_at),
            'participants' => $booking->participants,
            'status' => $booking->status->value,
            'department_id' => $booking->department_id,
            'is_confidential' => $booking->is_confidential,
        ];
    }

    /**
     * Runs $callback in a transaction; an overlap refused by the database
     * (exclusion constraint or block trigger) becomes a BookingConflict.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guarded(callable $callback): mixed
    {
        try {
            return DB::transaction($callback(...), 3);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? $e->getCode()) === '23P01') {
                throw BookingConflict::raced();
            }
            throw $e;
        }
    }
}
