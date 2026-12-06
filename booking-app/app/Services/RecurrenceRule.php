<?php

namespace App\Services;

use App\Enums\RecurrenceFrequency;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Expands a recurrence (daily, weekly on chosen weekdays, monthly; every N
 * units; until a date and/or for a number of occurrences) into local dates.
 * Bounded by the Settings limits and config('booking.hard_limits'), so a
 * series can never grow without limit.
 */
final class RecurrenceRule
{
    /**
     * @param  list<int>  $weekdays  ISO weekdays (weekly only)
     */
    public function __construct(
        public readonly RecurrenceFrequency $frequency,
        public readonly int $interval,
        public readonly array $weekdays,
        public readonly CarbonImmutable $startsOn,
        public readonly ?CarbonImmutable $until,
        public readonly ?int $count,
    ) {
        if ($interval < 1 || $interval > 12) {
            throw new InvalidArgumentException('The repeat interval must be between 1 and 12.');
        }
        if ($until === null && $count === null) {
            throw new InvalidArgumentException('A recurring booking needs an end date or a number of occurrences.');
        }
    }

    public static function maxOccurrences(): int
    {
        return min((int) Settings::get('recurrence_max_occurrences'), (int) config('booking.hard_limits.recurrence_occurrences'));
    }

    public function lastAllowedDate(): CarbonImmutable
    {
        return $this->startsOn->addMonthsNoOverflow((int) Settings::get('recurrence_max_months'));
    }

    /**
     * @return list<string> Y-m-d dates, in order
     */
    public function dates(): array
    {
        $limit = min($this->count ?? PHP_INT_MAX, self::maxOccurrences());
        $last = $this->lastAllowedDate();
        if ($this->until !== null && $this->until->lessThan($last)) {
            $last = $this->until;
        }

        $dates = [];

        if ($this->frequency === RecurrenceFrequency::Weekly) {
            $days = $this->weekdays === [] ? [$this->startsOn->isoWeekday()] : array_values(array_unique($this->weekdays));
            sort($days);
            $week = $this->startsOn->startOfWeek(CarbonImmutable::MONDAY);

            while (count($dates) < $limit && $week->lessThanOrEqualTo($last)) {
                foreach ($days as $day) {
                    $date = $week->addDays($day - 1);
                    if ($date->lessThan($this->startsOn) || $date->greaterThan($last) || count($dates) >= $limit) {
                        continue;
                    }
                    $dates[] = $date->toDateString();
                }
                $week = $week->addWeeks($this->interval);
            }

            return $dates;
        }

        $i = 0;
        while (count($dates) < $limit) {
            $date = match ($this->frequency) {
                RecurrenceFrequency::Daily => $this->startsOn->addDays($i * $this->interval),
                // The same day each month; the 31st falls on the last day
                // of shorter months (never skipped).
                default => $this->startsOn->addMonthsNoOverflow($i * $this->interval),
            };
            if ($date->greaterThan($last)) {
                break;
            }
            $dates[] = $date->toDateString();
            $i++;
        }

        return $dates;
    }
}
