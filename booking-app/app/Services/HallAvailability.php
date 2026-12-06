<?php

namespace App\Services;

use App\Enums\HallStatus;
use App\Models\Booking;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Whether each hall is free right now, derived from its administrative
 * status, opening hours, active blocks and approved bookings; never from
 * a stored "occupied" flag.
 *
 * States: available (free now), occupied (an approved meeting is on),
 * reserved_later (free now, booked later today), unavailable (inactive,
 * under maintenance, blocked or closed).
 */
final class HallAvailability
{
    /**
     * @param  Collection<int, Hall>  $halls
     * @return array<int, array{state: string, label: string, detail: string, until: string|null}>
     */
    public function now(Collection $halls, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $local = $at->setTimezone(Clock::tz());
        $endOfDay = $local->endOfDay()->utc();
        $ids = $halls->pluck('id')->all();

        $bookings = Booking::query()->whereIn('hall_id', $ids)->holding()
            ->where('ends_at', '>', $at)->where('starts_at', '<', $endOfDay)
            ->orderBy('starts_at')->get()->groupBy('hall_id');
        $blocks = HallBlock::query()->whereIn('hall_id', $ids)->active()
            ->where('ends_at', '>', $at)->where('starts_at', '<=', $at)->get()->keyBy('hall_id');

        $result = [];
        foreach ($halls as $hall) {
            $hall->loadMissing('schedules');
            $today = $bookings->get($hall->id, collect());
            $current = $today->first(fn (Booking $b) => $b->starts_at->lessThanOrEqualTo($at) && $b->ends_at->greaterThan($at));
            $next = $today->first(fn (Booking $b) => $b->starts_at->greaterThan($at));
            $schedule = $hall->scheduleFor($local->isoWeekday());
            $open = $schedule !== null && $local->format('H:i') >= $schedule->opens() && $local->format('H:i') < $schedule->closes();

            $result[$hall->id] = match (true) {
                $hall->status !== HallStatus::Active => ['state' => 'unavailable', 'label' => 'Unavailable', 'detail' => $hall->status->label(), 'until' => null],
                $blocks->has($hall->id) => ['state' => 'unavailable', 'label' => 'Unavailable', 'detail' => $blocks[$hall->id]->reason->label().' until '.Clock::dateTime($blocks[$hall->id]->ends_at), 'until' => Clock::iso($blocks[$hall->id]->ends_at)],
                $current !== null => ['state' => 'occupied', 'label' => 'Occupied now', 'detail' => 'Until '.Clock::time($current->ends_at), 'until' => Clock::iso($current->ends_at)],
                ! $open => ['state' => 'unavailable', 'label' => 'Closed', 'detail' => $schedule ? "Open {$schedule->opens()}–{$schedule->closes()}" : 'Closed today', 'until' => null],
                $next !== null => ['state' => 'reserved_later', 'label' => 'Reserved later today', 'detail' => 'Free until '.Clock::time($next->starts_at), 'until' => Clock::iso($next->starts_at)],
                default => ['state' => 'available', 'label' => 'Available now', 'detail' => 'Free until closing ('.$schedule->closes().')', 'until' => null],
            };
        }

        return $result;
    }
}
