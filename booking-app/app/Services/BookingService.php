<?php

namespace App\Services;

use App\Enums\ApprovalPolicy;
use App\Enums\BookingStatus;
use App\Exceptions\BookingConflict;
use App\Exceptions\InvalidTransition;
use App\Models\Booking;
use App\Models\BookingSeries;
use App\Models\BookingStatusHistory;
use App\Models\Hall;
use App\Models\User;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Every write to a booking. Each operation runs in one transaction that
 * first locks the hall row (SELECT ... FOR UPDATE), so two requests for the
 * same hall are checked one after the other; the rules are then checked
 * again against committed data, and the PostgreSQL exclusion constraint
 * and block triggers refuse anything that still overlaps (SQLSTATE 23P01,
 * turned into BookingConflict). Notifications go out after commit.
 *
 * $data keys: hall_id, title, purpose, date (Y-m-d, local), start_time,
 * end_time (H:i, local), participants, department_id, organizer_id,
 * equipment (id => quantity), additional_requirements, remarks,
 * is_confidential.
 */
final class BookingService
{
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
            $hall = $this->lockHalls([(int) $data['hall_id']])->first();
            [$startsAt, $endsAt] = $this->times($data['date'], $data['start_time'], $data['end_time']);
            $equipment = $this->equipmentOf($data);

            $problems = $this->availability->problems($hall, $startsAt, $endsAt, (int) $data['participants'], $equipment, viewer: $actor);
            if ($problems !== []) {
                throw new BookingConflict($problems, $this->availability->alternatives($hall, $startsAt, $endsAt, (int) $data['participants']));
            }

            $booking = $this->insert($actor, $hall, $data, $startsAt, $endsAt, null);
            $this->settleNewBooking($actor, $hall, $booking);

            return $booking;
        });
    }

    /**
     * Each occurrence of a series and what stands in its way (empty when
     * it can be booked). Excluded dates are listed as such.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $excluded
     * @return list<array{date: string, start: string, end: string, excluded: bool, problems: list<array{code: string, message: string}>}>
     */
    public function previewSeries(User $actor, array $data, RecurrenceRule $rule, array $excluded = []): array
    {
        $hall = Hall::query()->with('schedules', 'equipment')->findOrFail((int) $data['hall_id']);
        $equipment = $this->equipmentOf($data);
        $rows = [];

        foreach ($rule->dates() as $date) {
            [$startsAt, $endsAt] = $this->times($date, $data['start_time'], $data['end_time']);
            $isExcluded = in_array($date, $excluded, true);
            $rows[] = [
                'date' => $date,
                'start' => substr((string) $data['start_time'], 0, 5),
                'end' => substr((string) $data['end_time'], 0, 5),
                'excluded' => $isExcluded,
                'problems' => $isExcluded ? [] : $this->availability->problems($hall, $startsAt, $endsAt, (int) $data['participants'], $equipment, viewer: $actor),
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
            $hall = $this->lockHalls([(int) $data['hall_id']])->first();
            $equipment = $this->equipmentOf($data);
            $dates = array_values(array_diff($rule->dates(), $excluded));

            if ($dates === []) {
                throw new BookingConflict([['code' => 'recurrence', 'message' => 'The series has no occurrences left to book.']]);
            }

            $failed = [];
            foreach ($dates as $date) {
                [$startsAt, $endsAt] = $this->times($date, $data['start_time'], $data['end_time']);
                $problems = $this->availability->problems($hall, $startsAt, $endsAt, (int) $data['participants'], $equipment, viewer: $actor);
                if ($problems !== []) {
                    $failed[] = ['date' => $date, 'problems' => $problems];
                }
            }

            if ($failed !== []) {
                throw new BookingConflict([], [], $failed, count($failed).' of '.count($dates).' occurrences cannot be booked. Adjust the series or exclude those dates.');
            }

            $series = BookingSeries::query()->create([
                'reference' => 'SR-'.Clock::now()->format('Y').'-'.str_pad((string) DB::selectOne("select nextval('series_reference_seq') as n")->n, 4, '0', STR_PAD_LEFT),
                'hall_id' => $hall->id,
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
                'end_time' => $data['end_time'],
                'excluded_dates' => $excluded ?: null,
            ]);

            Audit::record('series.created', $series, null, [
                'title' => $series->title, 'hall' => $hall->name, 'rule' => $series->describe(),
                'occurrences' => count($dates), 'excluded_dates' => $excluded,
            ]);

            $first = null;
            $auto = $this->autoApproves($hall, $actor, $this->minutes($data));
            foreach ($dates as $date) {
                [$startsAt, $endsAt] = $this->times($date, $data['start_time'], $data['end_time']);
                $booking = $this->insert($actor, $hall, $data, $startsAt, $endsAt, $series->id);
                $first ??= $booking;
                if ($auto) {
                    $this->markApproved($booking, null, 'automatic', 'Approved automatically: '.$hall->approval_policy->label());
                }
            }

            $summary = [count($dates).' occurrences: '.$series->describe().', '.Clock::date($first->starts_at).' to '.Clock::date($series->bookings()->latest('starts_at')->first()?->starts_at)];
            if ($auto) {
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
            $hallIds = array_values(array_unique($targets->pluck('hall_id')->push((int) $data['hall_id'])->map(fn ($id) => (int) $id)->all()));
            $halls = $this->lockHalls($hallIds)->keyBy('id');
            $hall = $halls[(int) $data['hall_id']];
            $equipment = $this->equipmentOf($data);

            $failed = [];
            $plans = [];
            foreach ($targets as $target) {
                $target = Booking::query()->lockForUpdate()->findOrFail($target->id);
                if (! $target->status->isOpen()) {
                    continue;
                }
                $date = $scope === 'single' ? (string) $data['date'] : Clock::local($target->starts_at)->toDateString();
                [$startsAt, $endsAt] = $this->times($date, $data['start_time'], $data['end_time']);
                $timesChanged = ! $startsAt->equalTo($target->starts_at) || ! $endsAt->equalTo($target->ends_at);
                $problems = $this->availability->problems(
                    $hall, $startsAt, $endsAt, (int) $data['participants'], $equipment, $target->id,
                    checkNotice: $timesChanged || $target->hall_id !== $hall->id, viewer: $actor,
                );
                if ($problems !== []) {
                    $failed[] = ['date' => $date, 'problems' => $problems];
                }
                $plans[] = [$target, $startsAt, $endsAt];
            }

            if ($failed !== []) {
                if ($scope === 'single') {
                    [$startsAt, $endsAt] = $this->times((string) $data['date'], $data['start_time'], $data['end_time']);
                    throw new BookingConflict($failed[0]['problems'], $this->availability->alternatives($hall, $startsAt, $endsAt, (int) $data['participants'], $booking->id));
                }
                throw new BookingConflict([], [], $failed, count($failed).' occurrences cannot take this change.');
            }

            $changed = 0;
            foreach ($plans as [$target, $startsAt, $endsAt]) {
                // A series change is announced once, for its first occurrence.
                $changed += $this->applyChange($actor, $target, $hall, $data, $startsAt, $endsAt, $equipment, $scope, notify: $changed === 0) ? 1 : 0;
            }

            if ($scope !== 'single' && $booking->series_id !== null) {
                BookingSeries::query()->whereKey($booking->series_id)->update([
                    'title' => $data['title'], 'hall_id' => $hall->id,
                    'start_time' => $data['start_time'], 'end_time' => $data['end_time'],
                ]);
                Audit::record('series.updated', $booking->series, null, ['scope' => $scope, 'occurrences_changed' => $changed]);
            }

            return $changed;
        });
    }

    public function approve(User $actor, Booking $booking, ?string $note = null): void
    {
        $this->guarded(function () use ($actor, $booking, $note) {
            $hall = $this->lockHalls([$booking->hall_id])->first();
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $this->assertTransition($booking, BookingStatus::Approved);

            $equipment = $booking->equipment()->get()->mapWithKeys(fn ($e) => [$e->id => (int) $e->pivot->quantity])->all();
            $problems = $this->availability->problems($hall, $booking->starts_at, $booking->ends_at, $booking->participants, $equipment, $booking->id, checkNotice: false, viewer: $actor);
            if ($booking->starts_at->isPast()) {
                $problems[] = ['code' => 'past', 'message' => 'This meeting has already started; it can no longer be approved.'];
            }
            if ($problems !== []) {
                throw new BookingConflict($problems);
            }

            $this->markApproved($booking, $actor, 'manual', $note);
            Audit::record('booking.approved', $booking, ['status' => 'pending'], ['status' => 'approved', 'method' => 'manual', 'note' => $note]);
            $this->notifier->booking('approved', $booking, $actor, $note);
        });
    }

    public function reject(User $actor, Booking $booking, string $reason): void
    {
        $this->guarded(function () use ($actor, $booking, $reason) {
            $this->lockHalls([$booking->hall_id]);
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $this->assertTransition($booking, BookingStatus::Rejected);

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
            $this->lockHalls([$booking->hall_id]);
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
                throw new InvalidTransition('A meeting can be marked completed only once it has started.');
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
     * Whether a request is approved without waiting for a manager. Every
     * booking rule has already been checked by then.
     */
    public function autoApproves(Hall $hall, User $actor, int $minutes): bool
    {
        return match ($hall->approval_policy) {
            ApprovalPolicy::Automatic => true,
            ApprovalPolicy::Manual => false,
            ApprovalPolicy::Authorized => ($hall->auto_approve_max_minutes === null || $minutes <= $hall->auto_approve_max_minutes)
                && ($actor->hasPermission('bookings.auto_approve')
                    || $actor->manages($hall)
                    || $hall->autoApprovers()->whereKey($actor->id)->exists()),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function minutes(array $data): int
    {
        [$s, $e] = $this->times(Clock::today()->toDateString(), $data['start_time'], $data['end_time']);

        return (int) $s->diffInMinutes($e);
    }

    private function settleNewBooking(User $actor, Hall $hall, Booking $booking): void
    {
        if ($this->autoApproves($hall, $actor, $booking->durationMinutes())) {
            $this->markApproved($booking, null, 'automatic', 'Approved automatically: '.$hall->approval_policy->label());
            $this->notifier->booking('approved', $booking);

            return;
        }

        $this->notifier->booking('submitted', $booking, $actor);
        $this->notifier->booking('approval_request', $booking, $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insert(User $actor, Hall $hall, array $data, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $seriesId): Booking
    {
        $booking = Booking::query()->create([
            'reference' => 'BK-'.Clock::local($startsAt)->format('Y').'-'.str_pad((string) DB::selectOne("select nextval('booking_reference_seq') as n")->n, 5, '0', STR_PAD_LEFT),
            'series_id' => $seriesId,
            'hall_id' => $hall->id,
            'organizer_id' => (string) ($data['organizer_id'] ?? $actor->id),
            'department_id' => $data['department_id'] ?? $actor->departmentId(),
            'created_by' => $actor->id,
            'title' => $data['title'],
            'purpose' => $data['purpose'] ?? null,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'blocked_until' => $endsAt->addMinutes((int) Settings::get('buffer_minutes')),
            'participants' => (int) $data['participants'],
            'additional_requirements' => $data['additional_requirements'] ?? null,
            'remarks' => $data['remarks'] ?? null,
            'is_confidential' => (bool) ($data['is_confidential'] ?? false),
            'status' => BookingStatus::Pending,
        ]);

        $this->syncEquipment($booking, $this->equipmentOf($data));
        $this->history($booking, null, BookingStatus::Pending, $actor, null, null);
        Audit::record('booking.created', $booking, null, $this->snapshot($booking, $hall));

        return $booking;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $equipment
     */
    private function applyChange(User $actor, Booking $target, Hall $hall, array $data, CarbonImmutable $startsAt, CarbonImmutable $endsAt, array $equipment, string $scope, bool $notify): bool
    {
        $oldEquipment = $target->equipment()->get()->mapWithKeys(fn ($e) => [$e->id => (int) $e->pivot->quantity])->all();
        ksort($oldEquipment);
        ksort($equipment);
        $before = $this->snapshot($target, $target->hall);

        $target->fill([
            'hall_id' => $hall->id,
            'title' => $data['title'],
            'purpose' => $data['purpose'] ?? null,
            'department_id' => $data['department_id'] ?? $target->department_id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'blocked_until' => $endsAt->addMinutes((int) Settings::get('buffer_minutes')),
            'participants' => (int) $data['participants'],
            'additional_requirements' => $data['additional_requirements'] ?? null,
            'remarks' => $data['remarks'] ?? null,
            'is_confidential' => (bool) ($data['is_confidential'] ?? false),
        ]);
        if ($scope === 'single' && $target->series_id !== null && $target->isDirty(['starts_at', 'ends_at', 'hall_id'])) {
            $target->is_series_exception = true;
        }

        $material = $target->isDirty(['hall_id', 'starts_at', 'ends_at'])
            || $target->participants > (int) $target->getOriginal('participants')
            || $oldEquipment !== $equipment;

        if (! $target->isDirty() && $oldEquipment === $equipment) {
            return false;
        }

        $from = $target->status;
        $reapproval = null;
        if ($material && $from === BookingStatus::Approved) {
            if ($this->autoApproves($hall, $actor, (int) $startsAt->diffInMinutes($endsAt))) {
                $target->forceFill(['approval_method' => 'automatic', 'decided_by' => null, 'decided_at' => now(), 'decision_reason' => 'Approved again automatically after a change']);
                $reapproval = 'kept';
            } else {
                // A confirmed booking changed in a way a manager must see
                // again: it goes back to waiting and releases its slot.
                $target->forceFill(['status' => BookingStatus::Pending, 'approval_method' => null, 'decided_by' => null, 'decided_at' => null, 'decision_reason' => null]);
                $reapproval = 'pending';
            }
        }

        $target->save();
        $this->syncEquipment($target, $equipment);

        if ($reapproval === 'kept') {
            $this->history($target, $from, BookingStatus::Approved, $actor, 'automatic', 'Changed and approved again automatically');
        } elseif ($reapproval === 'pending') {
            $this->history($target, $from, BookingStatus::Pending, $actor, null, 'Changed after approval: waiting for approval again');
        }

        Audit::record('booking.updated', $target, $before, $this->snapshot($target, $hall) + ['equipment' => $equipment] + ($reapproval ? ['reapproval' => $reapproval] : []));

        if ($notify) {
            $this->notifier->booking('modified', $target, $actor);
            if ($reapproval === 'pending') {
                $this->notifier->booking('approval_request', $target, $actor);
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, int>
     */
    private function equipmentOf(array $data): array
    {
        $equipment = [];
        foreach ((array) ($data['equipment'] ?? []) as $id => $quantity) {
            if ((int) $quantity > 0) {
                $equipment[(int) $id] = (int) $quantity;
            }
        }

        return $equipment;
    }

    /**
     * @param  array<int, int>  $equipment
     */
    private function syncEquipment(Booking $booking, array $equipment): void
    {
        $booking->equipment()->sync(collect($equipment)->mapWithKeys(fn ($quantity, $id) => [$id => ['quantity' => $quantity]])->all());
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

        return Booking::query()->where('series_id', $booking->series_id)
            ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Approved->value])
            ->where('starts_at', '>', now())
            ->when($scope === 'future', fn ($q) => $q->where('starts_at', '>=', $booking->starts_at))
            ->orderBy('starts_at')->get();
    }

    /**
     * Locks the halls' rows (in id order, so two transactions never wait
     * on each other) and returns them with hours and equipment loaded.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Hall>
     */
    private function lockHalls(array $ids): Collection
    {
        sort($ids);
        $halls = Hall::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        if ($halls->count() !== count(array_unique($ids))) {
            abort(404);
        }
        $halls->load('schedules', 'equipment');

        return $halls;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function times(string $date, string $start, string $end): array
    {
        $startsAt = Clock::at($date, $start);
        $endsAt = substr($end, 0, 5) === '00:00' || substr($end, 0, 5) === '24:00'
            ? Clock::at($date, '00:00')->addDay()
            : Clock::at($date, $end);

        return [$startsAt, $endsAt];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Booking $booking, ?Hall $hall = null): array
    {
        return [
            'reference' => $booking->reference,
            'title' => $booking->title,
            'hall' => ($hall ?? $booking->hall)->name,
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
