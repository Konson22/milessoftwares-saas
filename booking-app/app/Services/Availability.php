<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\HoursMode;
use App\Enums\ResourceStatus;
use App\Models\BookingLine;
use App\Models\Resource;
use App\Models\ResourceBlock;
use App\Models\User;
use App\Support\Clock;
use App\Support\Rules;
use Carbon\CarbonImmutable;

/**
 * Every booking rule in one place, per line of a request: resource status,
 * units, duration, notice, advance period, seats, opening hours (per the
 * resource's hours mode), blocks and the bookings already holding it. Used
 * to preview a request and again inside the transaction that writes it,
 * with the resource rows locked. For exclusive resources the exclusion
 * constraint stays the last word; pooled units are counted here.
 */
final class Availability
{
    /**
     * @return list<array{code: string, message: string}>
     */
    public function problems(BookingPlan $plan, ?int $ignoreBookingId = null, bool $checkNotice = true, ?User $viewer = null): array
    {
        if ($plan->endsAt->lessThanOrEqualTo($plan->startsAt)) {
            return [['code' => 'invalid_time', 'message' => 'The end must be after the start.']];
        }
        if ($plan->lines === []) {
            return [['code' => 'lines', 'message' => 'Choose at least one thing to book.']];
        }

        $problems = [];
        $minutes = $plan->minutes();
        $now = CarbonImmutable::now();

        foreach ($plan->lines as $id => $quantity) {
            if (! $plan->resources->has($id)) {
                $problems[] = ['code' => 'missing', 'message' => 'Something you chose can no longer be booked.'];

                continue;
            }
            $resource = $plan->resource($id);
            $rules = Rules::for($resource);
            $name = $resource->name;

            if ($resource->status !== ResourceStatus::Active) {
                $problems[] = ['code' => 'status', 'message' => "{$name} is {$resource->status->label()} and cannot be booked."];
            }

            if (! $resource->isPooled() && $quantity !== 1) {
                $problems[] = ['code' => 'quantity', 'message' => "{$name} is booked as a whole (quantity 1)."];
            } elseif ($quantity < 1 || $quantity > $resource->quantity) {
                $problems[] = ['code' => 'quantity', 'message' => "There are {$resource->quantity} × {$name}; {$quantity} were requested."];
            }

            if ($minutes < $rules['min_duration_minutes']) {
                $problems[] = ['code' => 'duration', 'message' => "{$name} must be booked for at least ".self::hours($rules['min_duration_minutes']).'.'];
            }
            if ($minutes > $rules['max_duration_minutes']) {
                $problems[] = ['code' => 'duration', 'message' => "{$name} can be booked for at most ".self::hours($rules['max_duration_minutes']).'.'];
            }

            if ($checkNotice) {
                if ($plan->startsAt->lessThan($now)) {
                    $problems[] = ['code' => 'past', 'message' => 'The booking cannot start in the past.'];
                } elseif ($plan->startsAt->lessThan($now->addMinutes($rules['min_notice_minutes']))) {
                    $problems[] = ['code' => 'notice', 'message' => "{$name} needs at least ".self::hours($rules['min_notice_minutes']).' notice.'];
                }
                if ($plan->startsAt->greaterThan($now->addDays($rules['max_advance_days']))) {
                    $problems[] = ['code' => 'advance', 'message' => "{$name} can be booked at most {$rules['max_advance_days']} days ahead."];
                }
            }

            if ($plan->participants !== null && $resource->seats !== null && $plan->participants > $resource->seats) {
                $problems[] = ['code' => 'capacity', 'message' => "{$name} seats {$resource->seats}; {$plan->participants} people were requested."];
            }

            if (($hours = $this->hoursProblem($resource, $plan->startsAt, $plan->endsAt)) !== null) {
                $problems[] = ['code' => 'hours', 'message' => $hours];
            }

            $heldUntil = $plan->endsAt->addMinutes($rules['buffer_minutes']);
            array_push($problems, ...($resource->isPooled()
                ? $this->unitProblems($resource, $quantity, $plan->startsAt, $heldUntil, $ignoreBookingId)
                : $this->exclusiveProblems($resource, $plan->startsAt, $heldUntil, $ignoreBookingId, $viewer)));
        }

        return array_values(array_unique($problems, SORT_REGULAR));
    }

    /**
     * Units of a pooled resource free over the whole of [from, to): its
     * quantity less the peak of units held by bookings and taken out by
     * blocks at any moment of the period.
     */
    public function freeUnits(Resource $resource, CarbonImmutable $from, CarbonImmutable $to, ?int $ignoreBookingId = null): int
    {
        $lines = BookingLine::query()->where('resource_id', $resource->id)->holding()
            ->when($ignoreBookingId, fn ($q) => $q->where('booking_id', '!=', $ignoreBookingId))
            ->overlapping($from, $to)->get(['starts_at', 'blocked_until', 'quantity']);
        $blocks = ResourceBlock::query()->where('resource_id', $resource->id)->active()->overlapping($from, $to)->get();

        $spans = [];
        foreach ($lines as $line) {
            $spans[] = [$line->starts_at, $line->blocked_until, $line->quantity];
        }
        foreach ($blocks as $block) {
            $spans[] = [$block->starts_at, $block->ends_at, $block->unitsOf($resource)];
        }

        // The peak is reached at the start of the period or where a span starts.
        $points = [$from];
        foreach ($spans as [$start]) {
            if ($start->greaterThan($from) && $start->lessThan($to)) {
                $points[] = $start;
            }
        }

        $peak = 0;
        foreach ($points as $point) {
            $used = 0;
            foreach ($spans as [$start, $end, $units]) {
                if ($start->lessThanOrEqualTo($point) && $end->greaterThan($point)) {
                    $used += $units;
                }
            }
            $peak = max($peak, $used);
        }

        return max(0, $resource->quantity - $peak);
    }

    /**
     * Pending requests for the same resources and period: allowed, but the
     * requester should know they compete.
     */
    public function pendingOverlaps(BookingPlan $plan, ?int $ignoreBookingId = null): int
    {
        return BookingLine::query()->whereIn('resource_id', array_keys($plan->lines))
            ->whereHas('booking', fn ($q) => $q->where('status', BookingStatus::Pending->value))
            ->when($ignoreBookingId, fn ($q) => $q->where('booking_id', '!=', $ignoreBookingId))
            ->overlapping($plan->startsAt, $plan->endsAt)
            ->distinct()->count('booking_id');
    }

    /**
     * Free alternatives: the same request at other times the same day
     * (nearest first), then at the same time with the first resource
     * swapped for another active one of its type.
     *
     * @return list<array{resource_id: int, resource: string, date: string, start: string, end_date: string, end: string, label: string}>
     */
    public function alternatives(BookingPlan $plan, ?int $ignoreBookingId = null): array
    {
        if ($plan->lines === [] || ! $plan->resources->has((int) array_key_first($plan->lines))) {
            return [];
        }

        $tz = Clock::tz();
        $first = $plan->first();
        $minutes = max(15, $plan->minutes());
        $localStart = $plan->startsAt->setTimezone($tz);
        $date = $localStart->toDateString();
        $schedule = $first->scheduleFor($localStart->isoWeekday());
        $found = [];

        // Candidate starts on the same day, nearest the time asked for first.
        $from = $first->hours_mode === HoursMode::Always || $schedule === null
            ? CarbonImmutable::parse($date.' 00:00', $tz)
            : CarbonImmutable::parse($date.' '.$schedule->opens(), $tz);
        $until = $first->hours_mode === HoursMode::Always || $schedule === null
            ? CarbonImmutable::parse($date.' 00:00', $tz)->addDay()
            : CarbonImmutable::parse($date.' '.$schedule->closes(), $tz);
        $candidates = [];
        for ($cursor = $from; $cursor->lessThan($until); $cursor = $cursor->addMinutes(30)) {
            if (! $cursor->equalTo($localStart)) {
                $candidates[] = $cursor;
            }
        }
        usort($candidates, fn ($a, $b) => abs($a->getTimestamp() - $localStart->getTimestamp()) <=> abs($b->getTimestamp() - $localStart->getTimestamp()));

        foreach (array_slice($candidates, 0, 24) as $candidate) {
            $moved = $plan->at($candidate->utc(), $candidate->addMinutes($minutes)->utc());
            if ($this->problems($moved, $ignoreBookingId) === []) {
                $found[] = $this->slot($first, $moved);
            }
            if (count($found) >= 4) {
                break;
            }
        }

        $others = Resource::query()->with('type', 'schedules')
            ->where('resource_type_id', $first->resource_type_id)
            ->whereKeyNot(array_keys($plan->lines))
            ->where('status', ResourceStatus::Active->value)
            ->orderBy('name')->get();
        foreach ($others as $other) {
            $swapped = $plan->replacingFirst($other);
            if ($this->problems($swapped, $ignoreBookingId, checkNotice: false) === []) {
                $found[] = $this->slot($other, $swapped);
            }
            if (count($found) >= 7) {
                break;
            }
        }

        return $found;
    }

    /**
     * Why the period does not fit the resource's opening hours, or null.
     */
    public function hoursProblem(Resource $resource, CarbonImmutable $startsAt, CarbonImmutable $endsAt): ?string
    {
        if ($resource->hours_mode === HoursMode::Always) {
            return null;
        }

        $tz = Clock::tz();
        $start = $startsAt->setTimezone($tz);
        $end = $endsAt->setTimezone($tz);
        $name = $resource->name;

        if ($resource->hours_mode === HoursMode::WithinHours) {
            $endsAtMidnight = $end->format('H:i') === '00:00' && $end->toDateString() === $start->addDay()->toDateString();
            if ($start->toDateString() !== $end->toDateString() && ! $endsAtMidnight) {
                return "{$name} is booked within one day: the booking must start and end on the same day.";
            }
            $schedule = $resource->scheduleFor($start->isoWeekday());
            if ($schedule === null) {
                return "{$name} is closed on {$start->format('l')}s.";
            }
            $endTime = $endsAtMidnight ? '24:00' : $end->format('H:i');
            if ($start->format('H:i') < $schedule->opens() || $endTime > $schedule->closes()) {
                return "{$name} is open {$schedule->opens()}–{$schedule->closes()} on {$start->format('l')}s.";
            }

            return null;
        }

        // Pick up and return: each end of the booking inside opening hours.
        $pickup = $resource->scheduleFor($start->isoWeekday());
        if ($pickup === null) {
            return "{$name} cannot be collected on a {$start->format('l')}: it is closed that day.";
        }
        if ($start->format('H:i') < $pickup->opens() || $start->format('H:i') >= $pickup->closes()) {
            return "{$name} can be collected between {$pickup->opens()} and {$pickup->closes()} on {$start->format('l')}s.";
        }
        $return = $resource->scheduleFor($end->isoWeekday());
        if ($return === null) {
            return "{$name} cannot be returned on a {$end->format('l')}: it is closed that day.";
        }
        if ($end->format('H:i') <= $return->opens() || $end->format('H:i') > $return->closes()) {
            return "{$name} can be returned between {$return->opens()} and {$return->closes()} on {$end->format('l')}s.";
        }

        return null;
    }

    /**
     * @return list<array{code: string, message: string}>
     */
    private function exclusiveProblems(Resource $resource, CarbonImmutable $from, CarbonImmutable $heldUntil, ?int $ignoreBookingId, ?User $viewer): array
    {
        $problems = [];

        $blocks = ResourceBlock::query()->where('resource_id', $resource->id)->active()
            ->overlapping($from, $heldUntil)->orderBy('starts_at')->get();
        foreach ($blocks as $block) {
            $problems[] = [
                'code' => 'blocked',
                'message' => "{$resource->name} is unavailable ({$block->reason->label()}: {$block->title}) from ".Clock::dateTime($block->starts_at).' to '.Clock::dateTime($block->ends_at).'.',
            ];
        }

        $held = BookingLine::query()->with('booking')->where('resource_id', $resource->id)->holding()
            ->when($ignoreBookingId, fn ($q) => $q->where('booking_id', '!=', $ignoreBookingId))
            ->overlapping($from, $heldUntil)->orderBy('starts_at')->get();
        foreach ($held as $line) {
            $other = $line->booking;
            $visible = $viewer !== null && BookingVisibility::canSeeDetails($viewer, $other);
            $what = $visible ? "“{$other->title}” ({$other->reference})" : 'another approved booking';
            $problems[] = [
                'code' => 'conflict',
                'message' => "{$resource->name} is already booked for {$what} from ".Clock::dateTime($line->starts_at).' to '.Clock::dateTime($line->ends_at).'.',
            ];
        }

        return $problems;
    }

    /**
     * @return list<array{code: string, message: string}>
     */
    private function unitProblems(Resource $resource, int $quantity, CarbonImmutable $from, CarbonImmutable $heldUntil, ?int $ignoreBookingId): array
    {
        $free = $this->freeUnits($resource, $from, $heldUntil, $ignoreBookingId);
        if ($quantity <= $free) {
            return [];
        }

        return [[
            'code' => $free === 0 ? 'conflict' : 'units',
            'message' => $free === 0
                ? "All {$resource->quantity} × {$resource->name} are taken from ".Clock::dateTime($from).' to '.Clock::dateTime($heldUntil).'.'
                : "Only {$free} of {$resource->quantity} × {$resource->name} are free from ".Clock::dateTime($from).' to '.Clock::dateTime($heldUntil)."; {$quantity} were requested.",
        ]];
    }

    /**
     * @return array{resource_id: int, resource: string, date: string, start: string, end_date: string, end: string, label: string}
     */
    private function slot(Resource $resource, BookingPlan $plan): array
    {
        $start = $plan->startsAt->setTimezone(Clock::tz());
        $end = $plan->endsAt->setTimezone(Clock::tz());
        $sameDay = $start->toDateString() === $end->toDateString();

        return [
            'resource_id' => $resource->id,
            'resource' => $resource->name,
            'date' => $start->toDateString(),
            'start' => $start->format('H:i'),
            'end_date' => $end->toDateString(),
            'end' => $end->format('H:i'),
            'label' => $resource->name.', '.$start->format('D j M H:i').'–'.($sameDay ? $end->format('H:i') : $end->format('D j M H:i')),
        ];
    }

    public static function hours(int $minutes): string
    {
        if ($minutes >= 1440 && $minutes % 1440 === 0) {
            $d = intdiv($minutes, 1440);

            return $d.' day'.($d === 1 ? '' : 's');
        }
        if ($minutes < 60) {
            return $minutes.' minute'.($minutes === 1 ? '' : 's');
        }

        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $h.' hour'.($h === 1 ? '' : 's').($m ? " {$m} min" : '');
    }
}
