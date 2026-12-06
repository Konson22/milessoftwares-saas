<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\HallStatus;
use App\Models\Booking;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Models\User;
use App\Support\Clock;
use App\Support\Settings;
use Carbon\CarbonImmutable;

/**
 * Every booking rule in one place: time order, duration, notice, advance
 * period, hall status, capacity, opening hours, equipment, blocks and held
 * bookings. Used to preview a request (live check on the form) and again
 * inside the transaction that writes it (BookingService), with the hall row
 * locked. The exclusion constraint stays the last word on overlaps.
 */
final class Availability
{
    /**
     * @param  array<int, int>  $equipment  equipment id => quantity wanted
     * @return list<array{code: string, message: string}>
     */
    public function problems(
        Hall $hall,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        int $participants,
        array $equipment = [],
        ?int $ignoreBookingId = null,
        bool $checkNotice = true,
        ?User $viewer = null,
    ): array {
        $problems = [];
        $tz = Clock::tz();
        $localStart = $startsAt->setTimezone($tz);
        $localEnd = $endsAt->setTimezone($tz);

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            return [['code' => 'invalid_time', 'message' => 'The end time must be after the start time.']];
        }

        $minutes = (int) $startsAt->diffInMinutes($endsAt);
        $min = (int) Settings::get('min_duration_minutes');
        $max = (int) Settings::get('max_duration_minutes');
        if ($minutes < $min) {
            $problems[] = ['code' => 'duration', 'message' => "A booking must last at least {$min} minutes."];
        }
        if ($minutes > $max) {
            $problems[] = ['code' => 'duration', 'message' => 'A booking can last at most '.self::hours($max).'.'];
        }

        if ($checkNotice) {
            $now = CarbonImmutable::now();
            $notice = (int) Settings::get('min_notice_minutes');
            if ($startsAt->lessThan($now)) {
                $problems[] = ['code' => 'past', 'message' => 'The meeting cannot start in the past.'];
            } elseif ($startsAt->lessThan($now->addMinutes($notice))) {
                $problems[] = ['code' => 'notice', 'message' => 'Bookings need at least '.self::hours($notice).' notice.'];
            }

            $advance = (int) Settings::get('max_advance_days');
            if ($startsAt->greaterThan($now->addDays($advance))) {
                $problems[] = ['code' => 'advance', 'message' => "Bookings can be made at most {$advance} days ahead."];
            }
        }

        if ($hall->status !== HallStatus::Active) {
            $problems[] = ['code' => 'hall_status', 'message' => "{$hall->name} is {$hall->status->label()} and cannot be booked."];
        }

        if ($participants > $hall->capacity) {
            $problems[] = ['code' => 'capacity', 'message' => "{$hall->name} seats {$hall->capacity}; {$participants} participants were requested."];
        }

        if ($localStart->toDateString() !== $localEnd->toDateString() && $localEnd->format('H:i') !== '00:00') {
            $problems[] = ['code' => 'hours', 'message' => 'A booking must start and end on the same day.'];
        } else {
            $schedule = $hall->scheduleFor($localStart->isoWeekday());
            if ($schedule === null) {
                $problems[] = ['code' => 'hours', 'message' => "{$hall->name} is closed on {$localStart->format('l')}s."];
            } elseif ($localStart->format('H:i') < $schedule->opens() || ($localEnd->format('H:i') === '00:00' ? '24:00' : $localEnd->format('H:i')) > $schedule->closes()) {
                $problems[] = ['code' => 'hours', 'message' => "{$hall->name} is open {$schedule->opens()}–{$schedule->closes()} on {$localStart->format('l')}s."];
            }
        }

        if ($equipment !== []) {
            $available = $hall->equipment->mapWithKeys(fn ($item) => [$item->id => (int) $item->pivot->quantity]);
            $names = $hall->equipment->pluck('name', 'id');
            foreach ($equipment as $id => $quantity) {
                if (! $available->has($id)) {
                    $problems[] = ['code' => 'equipment', 'message' => 'Some of the requested equipment is not available in '.$hall->name.'.'];
                    break;
                }
                if ($quantity > $available[$id]) {
                    $problems[] = ['code' => 'equipment', 'message' => "{$hall->name} has {$available[$id]} × {$names[$id]}; {$quantity} requested."];
                }
            }
        }

        $heldUntil = $endsAt->addMinutes((int) Settings::get('buffer_minutes'));

        $blocks = HallBlock::query()->where('hall_id', $hall->id)->active()
            ->overlapping($startsAt, $heldUntil)->orderBy('starts_at')->get();
        foreach ($blocks as $block) {
            $problems[] = [
                'code' => 'blocked',
                'message' => "{$hall->name} is unavailable ({$block->reason->label()}: {$block->title}) from ".Clock::dateTime($block->starts_at).' to '.Clock::dateTime($block->ends_at).'.',
            ];
        }

        $held = Booking::query()->where('hall_id', $hall->id)->holding()
            ->when($ignoreBookingId, fn ($q) => $q->whereKeyNot($ignoreBookingId))
            ->overlapping($startsAt, $heldUntil)->orderBy('starts_at')->get();
        foreach ($held as $other) {
            $visible = $viewer !== null && BookingVisibility::canSeeDetails($viewer, $other);
            $what = $visible ? "“{$other->title}” ({$other->reference})" : 'another approved meeting';
            $problems[] = [
                'code' => 'conflict',
                'message' => "{$hall->name} is already booked for {$what} from ".Clock::time($other->starts_at).' to '.Clock::time($other->ends_at).' on '.Clock::date($other->starts_at).'.',
            ];
        }

        return $problems;
    }

    /**
     * Pending requests for the same hall and time: allowed, but the
     * requester should know they compete for the slot.
     */
    public function pendingOverlaps(Hall $hall, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $ignoreBookingId = null): int
    {
        return Booking::query()->where('hall_id', $hall->id)->where('status', BookingStatus::Pending->value)
            ->when($ignoreBookingId, fn ($q) => $q->whereKeyNot($ignoreBookingId))
            ->overlapping($startsAt, $endsAt->addMinutes((int) Settings::get('buffer_minutes')))->count();
    }

    /**
     * Free slots of the same length: later or earlier the same day in the
     * same hall, and the same time in other halls that seat everyone.
     *
     * @return list<array{hall_id: int, hall: string, date: string, start: string, end: string, label: string}>
     */
    public function alternatives(Hall $hall, CarbonImmutable $startsAt, CarbonImmutable $endsAt, int $participants, ?int $ignoreBookingId = null): array
    {
        $tz = Clock::tz();
        $minutes = max(15, (int) $startsAt->diffInMinutes($endsAt));
        $localStart = $startsAt->setTimezone($tz);
        $date = $localStart->toDateString();
        $found = [];

        $schedule = $hall->scheduleFor($localStart->isoWeekday());
        if ($schedule !== null && $hall->status === HallStatus::Active && $participants <= $hall->capacity) {
            $cursor = CarbonImmutable::parse($date.' '.$schedule->opens(), $tz);
            $close = CarbonImmutable::parse($date.' '.$schedule->closes(), $tz);
            $earliest = CarbonImmutable::now()->addMinutes((int) Settings::get('min_notice_minutes'));
            $sameHall = [];

            while ($cursor->addMinutes($minutes)->lessThanOrEqualTo($close) && count($sameHall) < 12) {
                $candidateStart = $cursor->utc();
                $candidateEnd = $cursor->addMinutes($minutes)->utc();
                if ($candidateStart->greaterThanOrEqualTo($earliest) && ! $candidateStart->equalTo($startsAt) && $this->isFree($hall, $candidateStart, $candidateEnd, $ignoreBookingId)) {
                    $sameHall[] = $this->slot($hall, $candidateStart, $candidateEnd);
                }
                $cursor = $cursor->addMinutes(30);
            }

            // The free slots nearest the time asked for.
            usort($sameHall, fn ($a, $b) => abs(strtotime($a['date'].' '.$a['start']) - $localStart->getTimestamp()) <=> abs(strtotime($b['date'].' '.$b['start']) - $localStart->getTimestamp()));
            $found = array_slice($sameHall, 0, 4);
        }

        $others = Hall::query()->with('schedules', 'equipment')->whereKeyNot($hall->id)
            ->where('status', HallStatus::Active->value)->where('capacity', '>=', $participants)->orderBy('name')->get();
        foreach ($others as $other) {
            if ($this->problems($other, $startsAt, $endsAt, $participants, checkNotice: false) === []) {
                $found[] = $this->slot($other, $startsAt, $endsAt);
            }
            if (count($found) >= 7) {
                break;
            }
        }

        return $found;
    }

    public function isFree(Hall $hall, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $ignoreBookingId = null): bool
    {
        $heldUntil = $endsAt->addMinutes((int) Settings::get('buffer_minutes'));

        return ! HallBlock::query()->where('hall_id', $hall->id)->active()->overlapping($startsAt, $heldUntil)->exists()
            && ! Booking::query()->where('hall_id', $hall->id)->holding()
                ->when($ignoreBookingId, fn ($q) => $q->whereKeyNot($ignoreBookingId))
                ->overlapping($startsAt, $heldUntil)->exists();
    }

    /**
     * @return array{hall_id: int, hall: string, date: string, start: string, end: string, label: string}
     */
    private function slot(Hall $hall, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $localStart = $start->setTimezone(Clock::tz());
        $localEnd = $end->setTimezone(Clock::tz());

        return [
            'hall_id' => $hall->id,
            'hall' => $hall->name,
            'date' => $localStart->toDateString(),
            'start' => $localStart->format('H:i'),
            'end' => $localEnd->format('H:i'),
            'label' => $hall->name.', '.$localStart->format('D j M').' '.$localStart->format('H:i').'–'.$localEnd->format('H:i'),
        ];
    }

    public static function hours(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' minute'.($minutes === 1 ? '' : 's');
        }

        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $h.' hour'.($h === 1 ? '' : 's').($m ? " {$m} min" : '');
    }
}
