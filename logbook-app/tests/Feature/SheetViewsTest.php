<?php

use App\Logbook\Models\Entry;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\SheetViews;
use Illuminate\Support\Str;

/*
 * ADR-0037 phase 5 (A13): the calendar, session and measurement views of
 * Reports, and a sheet printed as on paper, a page per week.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 00:05:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'FRZ-01', 'name' => 'Vaccine freezer', 'type' => 'Freezer'])->assertSessionHasNoErrors();
    $this->unit = inTenant(fn () => LogResource::query()->where('code', 'FRZ-01')->sole());
    $this->logbook = logbook('Cold chain');
    $this->post(p('logbooks/'.$this->logbook->id.'/sheets'), ['name' => 'Temperatures', 'code' => 'TMP', 'review_required' => false])->assertSessionHasNoErrors();
    $this->sheet = inTenant(fn () => LogSheet::query()->where('code', 'TMP')->sole());
    $this->post(p("sheets/{$this->sheet->id}/publish"), [
        'fields' => [
            ['name' => 'unit', 'label' => 'Unit', 'type' => 'resource', 'required' => true],
            ['name' => 'temp', 'label' => 'Temperature', 'type' => 'decimal', 'unit' => '°C', 'required' => true, 'expected_min' => -25, 'expected_max' => -15, 'raise_exception' => true],
            ['name' => 'note', 'label' => 'Note', 'type' => 'text', 'required' => false],
        ],
        'recording' => ['mode' => 'scheduled', 'subject' => 'unit'],
    ])->assertSessionHasNoErrors();
    addMember($this->logbook, $this->team['writer']);
});

function svReading(string $at, string $temp): Entry
{
    $key = (string) Str::uuid7();
    as_(test()->team['writer'], 'logbook_contributor');
    test()->post(p('entries'), [
        'sheet_id' => test()->sheet->id, 'occurred_at' => $at, 'values' => ['unit' => test()->unit->id, 'temp' => $temp, 'note' => 'ok'],
        'idempotency_key' => $key, 'submit' => true,
    ])->assertSessionHasNoErrors();
    as_(test()->team['manager'], 'logbook_manager');

    return inTenant(fn () => Entry::query()->where('idempotency_key', $key)->sole());
}

it('shows a month: entries, flags, and expected readings met or missed', function () {
    $this->post(p("sheets/{$this->sheet->id}/schedules"), [
        'frequency' => 'daily', 'opens_time' => '07:00', 'due_time' => '09:00', 'late_minutes' => 60,
        'timezone' => 'UTC', 'starts_on' => '2026-12-01', 'completion' => 'submitted',
    ])->assertSessionHasNoErrors();
    $this->artisan('logbook:operations')->assertSuccessful();
    $this->travelTo('2026-12-01 08:00:00');
    svReading('2026-12-01T08:00', '-20');
    svReading('2026-12-01T09:30', '-5');
    $this->travelTo('2026-12-03 12:00:00');
    $this->artisan('logbook:operations')->assertSuccessful();

    $this->get(p('reports').'?view=calendar&month=2026-12&sheet='.$this->sheet->id)->assertOk()
        ->assertInertia(fn ($page) => $page->where('calendar.month', '2026-12')->has('calendar.days', 31)
            ->where('calendar.days.0.entries', 2)->where('calendar.days.0.exceptions', 1)
            ->where('calendar.days.0.completed', 1)
            // Nothing on the 2nd: that day's reading was missed.
            ->where('calendar.days.1.entries', 0)->where('calendar.days.1.missed', 1));
});

it('lists sessions with their time, pauses and open ones first', function () {
    $this->travelTo('2026-12-01 12:00:00');
    $closed = svReading('2026-12-01T08:00', '-20');
    inTenant(fn () => Entry::query()->whereKey($closed->id)->update([
        'activity_started_at' => '2026-12-01 08:00:00', 'activity_ended_at' => '2026-12-01 10:30:00', 'paused_seconds' => 1800,
    ]));
    $this->get(p('reports').'?view=sessions&sheet='.$this->sheet->id)->assertOk()
        ->assertInertia(fn ($page) => $page->has('sessions.rows', 1)
            ->where('sessions.rows.0.minutes', 120)->where('sessions.rows.0.pausedMinutes', 30)->where('sessions.rows.0.open', false)
            ->where('sessions.totals.closed', 1)->where('sessions.totals.average', 120));
});

it('follows one measurement with its bands, the asset threshold first', function () {
    $this->travelTo('2026-12-02 12:00:00');
    svReading('2026-12-01T08:00', '-20');
    svReading('2026-12-01T16:00', '-12');
    $url = p('reports').'?view=measurement&field=temp&sheet='.$this->sheet->id;
    $this->get($url)->assertInertia(fn ($page) => $page->has('measurement.points', 2)
        ->where('measurement.source', "The field's normal range")->where('measurement.bands.warnMax', -15)
        ->where('measurement.points.1.band', 'warning'));

    $this->post(p("sheets/{$this->sheet->id}/thresholds"), ['field' => 'temp', 'resource_id' => $this->unit->id, 'warn_max' => -18, 'critical_max' => -14])->assertSessionHasNoErrors();
    $this->get($url.'&resource='.$this->unit->id)->assertInertia(fn ($page) => $page->where('measurement.source', 'Threshold: FRZ-01 · Vaccine freezer')
        ->where('measurement.bands.criticalMax', -14)->where('measurement.points.0.band', null)->where('measurement.points.1.band', 'critical'));
    // Without a sheet there is nothing to follow.
    $this->get(p('reports').'?view=measurement')->assertInertia(fn ($page) => $page->where('measurement', null));
});

it('prints the sheet as on paper, a page per week', function () {
    $this->travelTo('2026-12-09 12:00:00');
    svReading('2026-12-01T08:00', '-20');
    svReading('2026-12-08T08:00', '-21');
    $this->get(p('reports/sheet.pdf').'?sheet='.$this->sheet->id)->assertOk()->assertHeader('content-type', 'application/pdf');
    $paper = inTenant(fn () => SheetViews::paper($this->sheet, [], 500));
    expect($paper['weeks'])->toHaveCount(2)->and($paper['weeks'][0]['from'])->toBe('2026-11-30')
        ->and(array_column($paper['columns'], 'name'))->toBe(['unit', 'temp', 'note'])
        ->and($paper['weeks'][0]['rows'][0]['cells'][1]['text'])->toContain('-20');

    // Reports are not for contributors.
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('reports/sheet.pdf').'?sheet='.$this->sheet->id)->assertForbidden();
});
