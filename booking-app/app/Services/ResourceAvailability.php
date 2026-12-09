<?php

namespace App\Services;

use App\Enums\HoursMode;
use App\Enums\ResourceStatus;
use App\Models\BookingLine;
use App\Models\Resource;
use App\Models\ResourceBlock;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Whether each resource is free right now, derived from its status, hours,
 * blocks and approved bookings; never from a stored "occupied" flag.
 *
 * States: available (free now), occupied (in use now; for pooled
 * resources: no unit free), reserved_later (free now, booked later today),
 * unavailable (inactive, under maintenance, blocked or closed). Pooled
 * resources also report how many units are free.
 */
final class ResourceAvailability
{
    public function __construct(private readonly Availability $availability) {}

    /**
     * @param  Collection<int, \App\Models\Resource>  $resources
     * @return array<int, array{state: string, label: string, detail: string, until: string|null, free: int|null}>
     */
    public function now(Collection $resources, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $local = $at->setTimezone(Clock::tz());
        $endOfDay = $local->endOfDay()->utc();
        $ids = $resources->pluck('id')->all();

        $lines = BookingLine::query()->whereIn('resource_id', $ids)->holding()
            ->where('ends_at', '>', $at)->where('starts_at', '<', $endOfDay)
            ->orderBy('starts_at')->get()->groupBy('resource_id');
        $blocks = ResourceBlock::query()->whereIn('resource_id', $ids)->active()
            ->where('ends_at', '>', $at)->where('starts_at', '<=', $at)->whereNull('quantity')->get()->keyBy('resource_id');

        $result = [];
        foreach ($resources as $resource) {
            $resource->loadMissing('schedules');
            $today = $lines->get($resource->id, collect());
            $current = $today->first(fn (BookingLine $l) => $l->starts_at->lessThanOrEqualTo($at) && $l->ends_at->greaterThan($at));
            $next = $today->first(fn (BookingLine $l) => $l->starts_at->greaterThan($at));
            $schedule = $resource->scheduleFor($local->isoWeekday());
            $open = $resource->hours_mode === HoursMode::Always
                || ($schedule !== null && $local->format('H:i') >= $schedule->opens() && $local->format('H:i') < $schedule->closes());
            $free = $resource->isPooled() ? $this->availability->freeUnits($resource, $at, $at->addMinute()) : null;
            $closing = $schedule && $resource->hours_mode !== HoursMode::Always ? ' until closing ('.$schedule->closes().')' : '';

            $result[$resource->id] = match (true) {
                $resource->status !== ResourceStatus::Active => self::state('unavailable', 'Unavailable', $resource->status->label(), null, $free),
                $blocks->has($resource->id) => self::state('unavailable', 'Unavailable', $blocks[$resource->id]->reason->label().' until '.Clock::dateTime($blocks[$resource->id]->ends_at), Clock::iso($blocks[$resource->id]->ends_at), $free),
                ! $open => self::state('unavailable', 'Closed', $schedule ? "Open {$schedule->opens()}–{$schedule->closes()}" : 'Closed today', null, $free),
                $resource->isPooled() && $free === 0 => self::state('occupied', 'All in use', "0 of {$resource->quantity} free", null, $free),
                $resource->isPooled() => self::state('available', "{$free} of {$resource->quantity} free", 'Units free now', null, $free),
                $current !== null => self::state('occupied', 'In use now', 'Until '.Clock::time($current->ends_at), Clock::iso($current->ends_at), null),
                $next !== null => self::state('reserved_later', 'Booked later today', 'Free until '.Clock::time($next->starts_at), Clock::iso($next->starts_at), null),
                default => self::state('available', 'Available now', 'Free'.$closing, null, null),
            };
        }

        return $result;
    }

    /**
     * @return array{state: string, label: string, detail: string, until: string|null, free: int|null}
     */
    private static function state(string $state, string $label, string $detail, ?string $until, ?int $free): array
    {
        return ['state' => $state, 'label' => $label, 'detail' => $detail, 'until' => $until, 'free' => $free];
    }
}
