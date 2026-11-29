<?php

use App\Logbook\Models\Schedule;
use App\Logbook\Models\ScheduleOccurrence;
use App\Logbook\Models\Task;
use App\Logbook\Models\TaskSeries;
use App\Logbook\Recurrence;
use Carbon\CarbonImmutable;

/*
 * ADR-0037 phase 3: every N hours (schedules), every N days, fortnightly
 * and quarterly, counted from the start date.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 00:05:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->logbook = logbook('Plant');
    $this->sheet = publishedSheet($this->logbook, 'GOP', review: false);
});

function freqDates(string $frequency, string $start, string $from, string $to, ?array $weekdays = null, ?int $dom = null, ?int $interval = null): array
{
    return array_map(fn (CarbonImmutable $d) => $d->toDateString(), Recurrence::dates(
        $frequency, $weekdays, $dom, CarbonImmutable::parse($start), null, CarbonImmutable::parse($from), CarbonImmutable::parse($to), 'Africa/Juba', $interval,
    ));
}

it('counts every N days, fortnights and quarters from the start date', function () {
    expect(freqDates('every_n_days', '2026-12-01', '2026-12-01', '2026-12-10', interval: 3))
        ->toBe(['2026-12-01', '2026-12-04', '2026-12-07', '2026-12-10'])
        // Looking from a later day keeps the same rhythm.
        ->and(freqDates('every_n_days', '2026-12-01', '2026-12-05', '2026-12-10', interval: 3))->toBe(['2026-12-07', '2026-12-10'])
        // Tuesday 1 December 2026: Tuesdays and Fridays of every other week.
        ->and(freqDates('fortnightly', '2026-12-01', '2026-12-01', '2026-12-31', weekdays: [2, 5]))
        ->toBe(['2026-12-01', '2026-12-04', '2026-12-15', '2026-12-18', '2026-12-29'])
        // Day 31 every three months, on the last day of shorter months.
        ->and(freqDates('quarterly', '2026-11-15', '2026-11-01', '2027-06-30', dom: 31))->toBe(['2026-11-30', '2027-02-28', '2027-05-31']);
});

it('expects a reading every 4 hours, each with the same window', function () {
    $this->post(p("sheets/{$this->sheet->id}/schedules"), [
        'frequency' => 'hourly', 'interval' => 4, 'opens_time' => '05:30', 'due_time' => '06:30', 'late_minutes' => 30,
        'timezone' => 'UTC', 'starts_on' => '2026-12-01', 'completion' => 'submitted',
    ])->assertSessionHasNoErrors();
    $schedule = inTenant(fn () => Schedule::query()->sole());
    expect($schedule->interval)->toBe(4)->and(array_column($schedule->times, 'due'))->toBe(['02:30', '06:30', '10:30', '14:30', '18:30', '22:30']);

    $this->artisan('logbook:operations')->assertSuccessful();
    $today = inTenant(fn () => ScheduleOccurrence::query()->orderBy('opens_at')->get())->filter(fn ($o) => $o->occurs_on->toDateString() === '2026-12-01')->values();
    expect($today)->toHaveCount(6)
        ->and($today->first()->opens_at->toIso8601String())->toBe('2026-12-01T01:30:00+00:00')
        ->and($today->last()->due_at->toIso8601String())->toBe('2026-12-01T22:30:00+00:00');

    // A window longer than the interval, or an interval that does not divide the day, is refused.
    $this->post(p("sheets/{$this->sheet->id}/schedules"), [
        'frequency' => 'hourly', 'interval' => 2, 'opens_time' => '05:00', 'due_time' => '08:00', 'late_minutes' => 30,
        'timezone' => 'UTC', 'starts_on' => '2026-12-01', 'completion' => 'submitted',
    ])->assertSessionHasErrors('due_time');
    $this->post(p("sheets/{$this->sheet->id}/schedules"), [
        'frequency' => 'hourly', 'interval' => 5, 'opens_time' => '05:00', 'due_time' => '06:00', 'late_minutes' => 30,
        'timezone' => 'UTC', 'starts_on' => '2026-12-01', 'completion' => 'submitted',
    ])->assertSessionHasErrors('interval');
});

it('repeats tasks every N days and fortnightly, but never every few hours', function () {
    $series = fn (array $extra) => $this->post(p('task-series'), [
        'title' => 'Tank check', 'assignee_id' => $this->team['writer']->id, 'logbook_id' => $this->logbook->id,
        'start_time' => '08:00', 'due_time' => '12:00', 'timezone' => 'UTC', 'starts_on' => '2026-12-01', ...$extra,
    ]);
    $series(['frequency' => 'hourly', 'interval' => 4])->assertSessionHasErrors('frequency');
    $series(['frequency' => 'every_n_days'])->assertSessionHasErrors('interval');
    $series(['frequency' => 'fortnightly'])->assertSessionHasErrors('weekdays');
    $series(['frequency' => 'every_n_days', 'interval' => 10])->assertSessionHasNoErrors();
    expect(inTenant(fn () => TaskSeries::query()->sole()->interval))->toBe(10);

    $days = fn () => inTenant(fn () => Task::query()->orderBy('due_at')->pluck('due_at')->map(fn ($d) => $d->toDateString())->all());
    $this->artisan('logbook:operations')->assertSuccessful();
    expect($days())->toBe(['2026-12-01']);
    // Nothing in between; the next one ten days on.
    $this->travelTo('2026-12-06 06:00:00');
    $this->artisan('logbook:operations')->assertSuccessful();
    expect($days())->toBe(['2026-12-01']);
    $this->travelTo('2026-12-11 06:00:00');
    $this->artisan('logbook:operations')->assertSuccessful();
    expect($days())->toBe(['2026-12-01', '2026-12-11']);
});
