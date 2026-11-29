<?php

namespace App\Logbook;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Simple schedules shared by recurring tasks and scheduled log sheets
 * (ADR-0026 §2.5, §2.6): daily, weekly on chosen weekdays, or monthly on a
 * day of the month. ADR-0037 adds every N days, fortnightly (the chosen
 * weekdays every other week) and quarterly (a day of the month every
 * three months), all counted from the start date, and, for schedules
 * only, every N hours: a day of readings N hours apart.
 *
 * - Weekdays are ISO numbers, 1 (Monday) to 7 (Sunday).
 * - Day 29, 30 or 31 in a shorter month falls on the month's last day.
 * - Times are local wall times ("HH:MM") read in the schedule's time zone,
 *   and stored in UTC. A time that a daylight-saving change skips moves
 *   forward to the next valid time (PHP's rule); a repeated one takes the
 *   first.
 */
final class Recurrence
{
    public const FREQUENCIES = ['daily', 'weekly', 'monthly', 'hourly', 'every_n_days', 'fortnightly', 'quarterly'];

    /** Without hours: what a recurring task (one start and due time a day) can take. */
    public const DAY_FREQUENCIES = ['daily', 'weekly', 'monthly', 'every_n_days', 'fortnightly', 'quarterly'];

    /** Hours that divide the day, so every day has the same readings. */
    public const HOUR_INTERVALS = [1, 2, 3, 4, 6, 8, 12];

    public const LABELS = [
        'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'hourly' => 'Every N hours',
        'every_n_days' => 'Every N days', 'fortnightly' => 'Fortnightly', 'quarterly' => 'Quarterly',
    ];

    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /**
     * Local dates between $from and $to (inclusive, both local dates) on
     * which the schedule falls.
     *
     * @param  list<int>|null  $weekdays
     * @return list<CarbonImmutable> dates at local midnight in $timezone
     */
    public static function dates(string $frequency, ?array $weekdays, ?int $dayOfMonth, CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, CarbonImmutable $from, CarbonImmutable $to, string $timezone, ?int $interval = null): array
    {
        $start = CarbonImmutable::parse($startsOn->toDateString(), $timezone);
        $day = CarbonImmutable::parse($from->toDateString(), $timezone)->max($start);
        $last = CarbonImmutable::parse($to->toDateString(), $timezone);
        if ($endsOn !== null) {
            $last = $last->min(CarbonImmutable::parse($endsOn->toDateString(), $timezone));
        }
        $weekdays = $weekdays !== null && $weekdays !== [] ? array_map('intval', $weekdays) : [$start->isoWeekday()];

        $out = [];
        for ($guard = 0; $day->lte($last) && $guard < 400; $guard++, $day = $day->addDay()) {
            $falls = match ($frequency) {
                // Every N hours: each day, its readings set out in the schedule's times.
                'daily', 'hourly' => true,
                'weekly' => in_array($day->isoWeekday(), $weekdays, true),
                'monthly' => $day->day === min($dayOfMonth ?? $start->day, $day->daysInMonth),
                'every_n_days' => (int) round($start->diffInDays($day, true)) % max(1, $interval ?? 1) === 0,
                'fortnightly' => in_array($day->isoWeekday(), $weekdays, true)
                    && intdiv((int) round($start->startOfWeek()->diffInDays($day->startOfWeek(), true)), 7) % 2 === 0,
                'quarterly' => (($day->year - $start->year) * 12 + $day->month - $start->month) % 3 === 0
                    && $day->day === min($dayOfMonth ?? $start->day, $day->daysInMonth),
                default => false,
            };
            if ($falls) {
                $out[] = $day;
            }
        }

        return $out;
    }

    /** The UTC moment of a local wall time on a local date. */
    public static function at(CarbonImmutable $date, string $time, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i', $date->toDateString().' '.$time, $timezone)->utc();
    }

    /**
     * Checks a schedule's settings; throws with errors keyed by field.
     *
     * @param  array<string, mixed>  $data  frequency, weekdays, day_of_month, timezone, and the time fields named in $times
     * @param  list<string>  $times
     */
    public static function check(array $data, array $times, bool $hours = false): void
    {
        $errors = [];
        $frequency = $data['frequency'] ?? null;
        if (! in_array($frequency, $hours ? self::FREQUENCIES : self::DAY_FREQUENCIES, true)) {
            $errors['frequency'] = $hours ? 'Choose how often: every N hours, daily, every N days, weekly, fortnightly, monthly or quarterly.' : 'Choose daily, every N days, weekly, fortnightly, monthly or quarterly.';
        }
        $interval = filter_var($data['interval'] ?? null, FILTER_VALIDATE_INT);
        if ($frequency === 'hourly' && ! in_array($interval, self::HOUR_INTERVALS, true)) {
            $errors['interval'] = 'Every 1, 2, 3, 4, 6, 8 or 12 hours, so each day has the same readings.';
        }
        if ($frequency === 'every_n_days' && ($interval === false || $interval < 2 || $interval > 366)) {
            $errors['interval'] = 'Every 2 to 366 days.';
        }
        if ($frequency === 'weekly' || $frequency === 'fortnightly') {
            $days = $data['weekdays'] ?? [];
            if (! is_array($days) || $days === [] || array_diff(array_map('intval', $days), range(1, 7)) !== []) {
                $errors['weekdays'] = 'Choose at least one day of the week.';
            }
        }
        if ($frequency === 'monthly' || $frequency === 'quarterly') {
            $dom = $data['day_of_month'] ?? null;
            if (! is_numeric($dom) || (int) $dom < 1 || (int) $dom > 31) {
                $errors['day_of_month'] = 'Choose a day of the month, 1 to 31.';
            }
        }
        if (! in_array($data['timezone'] ?? null, timezone_identifiers_list(), true)) {
            $errors['timezone'] = 'Choose a time zone.';
        }
        foreach ($times as $name) {
            if (! is_string($data[$name] ?? null) || preg_match(self::TIME, $data[$name]) !== 1) {
                $errors[$name] = 'A time such as 08:00.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The weekdays kept for a frequency (weekly and fortnightly only).
     *
     * @param  array<string, mixed>  $data
     * @return list<int>|null
     */
    public static function weekdaysFor(array $data): ?array
    {
        return in_array($data['frequency'], ['weekly', 'fortnightly'], true) ? array_values(array_map('intval', (array) $data['weekdays'])) : null;
    }

    /**
     * The day of the month kept for a frequency (monthly and quarterly only).
     *
     * @param  array<string, mixed>  $data
     */
    public static function dayOfMonthFor(array $data): ?int
    {
        return in_array($data['frequency'], ['monthly', 'quarterly'], true) ? (int) $data['day_of_month'] : null;
    }

    /**
     * The interval kept for a frequency (every N hours or days only).
     *
     * @param  array<string, mixed>  $data
     */
    public static function intervalFor(array $data): ?int
    {
        return in_array($data['frequency'], ['hourly', 'every_n_days'], true) ? (int) $data['interval'] : null;
    }

    /**
     * Every N hours as a day of readings: the first window repeated every
     * N hours from its opening time, the same length each time.
     *
     * @param  array{opens: string, due: string}  $first
     * @return list<array{opens: string, due: string}>
     */
    public static function hourlyTimes(array $first, int $interval): array
    {
        $minutes = fn (string $t) => ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
        $clock = fn (int $m) => sprintf('%02d:%02d', intdiv(($m % 1440 + 1440) % 1440, 60), (($m % 1440 + 1440) % 1440) % 60);
        $opens = $minutes($first['opens']);
        $length = (($minutes($first['due']) - $opens) % 1440 + 1440) % 1440;
        if ($length === 0 || $length > $interval * 60) {
            throw ValidationException::withMessages(['due_time' => "Each reading is due within {$interval} hour".($interval === 1 ? '' : 's').' of opening, after it opens.']);
        }
        $out = [];
        for ($at = $opens; $at < $opens + 1440; $at += $interval * 60) {
            $out[] = ['opens' => $clock($at), 'due' => $clock($at + $length)];
        }
        // In the day's order, as every list of readings is kept.
        usort($out, fn (array $a, array $b) => strcmp($a['opens'], $b['opens']));

        return $out;
    }
}
