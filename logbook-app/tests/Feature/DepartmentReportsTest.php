<?php

use App\Logbook\Models\Entry;
use App\Logbook\Models\LogResource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
 * ADR-0037 phase 5 (A13): the department report (a row per department,
 * the whole workspace as its own) and the session report (closed
 * sessions by asset and by person), on the page and exported.
 */

beforeEach(function () {
    $this->travelTo('2026-12-02 12:00:00');
    $this->team = team();
    $this->maintenance = $this->platform()->department('acme', 'Maintenance');
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'GEN-01', 'name' => 'Generator', 'type' => 'Generator'])->assertSessionHasNoErrors();
    $this->gen = inTenant(fn () => LogResource::query()->where('code', 'GEN-01')->sole());
    $this->plant = logbook('Plant', ['department_id' => $this->maintenance]);
    $this->office = logbook('Office');
    $this->plantSheet = publishedSheet($this->plant, 'GOP', review: true);
    $this->officeSheet = publishedSheet($this->office, 'ACT', review: false);
    addMember($this->plant, $this->team['writer']);
    addMember($this->office, $this->team['writer']);
});

function drEntry(string $sheetId): Entry
{
    $key = (string) Str::uuid7();
    as_(test()->team['writer'], 'logbook_contributor');
    test()->post(p('entries'), ['sheet_id' => $sheetId, 'occurred_at' => '2026-12-01T08:00', 'values' => generatorValues(), 'idempotency_key' => $key, 'submit' => true])
        ->assertSessionHasNoErrors();
    as_(test()->team['manager'], 'logbook_manager');

    return inTenant(fn () => Entry::query()->where('idempotency_key', $key)->sole());
}

it('gives a row per department, the whole workspace as its own, with totals', function () {
    drEntry($this->plantSheet->id);
    drEntry($this->plantSheet->id);
    drEntry($this->officeSheet->id);

    $this->get(p('reports').'?view=departments')->assertOk()->assertInertia(fn ($page) => $page
        ->has('departments.rows', 2)
        ->where('departments.rows.0.label', 'Maintenance')->where('departments.rows.0.entries', 2)->where('departments.rows.0.awaiting', 2)
        ->where('departments.rows.1.label', 'Whole workspace')->where('departments.rows.1.entries', 1)->where('departments.rows.1.awaiting', 0)
        ->where('departments.totals.entries', 3)->where('departments.totals.logbooks', 2));

    $csv = $this->get(p('reports/departments.csv'))->assertOk()->streamedContent();
    expect($csv)->toContain('Maintenance')->toContain('Whole workspace')->toContain('Total');
    $this->get(p('reports/departments.pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('sums closed sessions by asset and by person', function () {
    foreach ([[90, 0], [60, 600]] as [$minutes, $paused]) {
        $e = drEntry($this->plantSheet->id);
        inTenant(fn () => Entry::query()->whereKey($e->id)->update([
            'resource_id' => $this->gen->id, 'activity_started_at' => '2026-12-01 08:00:00',
            'activity_ended_at' => CarbonImmutable::parse('2026-12-01 08:00:00')->addMinutes($minutes), 'paused_seconds' => $paused,
            'calculation' => json_encode(['method' => 'hours', 'quantity' => $minutes / 60, 'unit' => 'h', 'estimated_l' => 2.5]),
        ]));
    }

    $this->get(p('reports').'?view=sessions')->assertInertia(fn ($page) => $page
        ->has('sessionSummary.byAsset', 1)->where('sessionSummary.byAsset.0.label', 'GEN-01 · Generator')
        ->where('sessionSummary.byAsset.0.sessions', 2)->where('sessionSummary.byAsset.0.minutes', 140)->where('sessionSummary.byAsset.0.paused', 10)
        ->where('sessionSummary.byAsset.0.hours', 2.5)->where('sessionSummary.byAsset.0.fuel', 5)
        ->where('sessionSummary.byPerson.0.label', 'Writer'));
    expect($this->get(p('reports/sessions.csv'))->assertOk()->streamedContent())->toContain('GEN-01 · Generator');
});

it('keeps both reports to readers of reports', function () {
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('reports').'?view=departments')->assertForbidden();
    $this->get(p('reports/sessions.csv'))->assertForbidden();
});
