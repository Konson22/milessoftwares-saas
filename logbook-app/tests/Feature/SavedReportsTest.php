<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\ReportDefinition;

/*
 * ADR-0037 phase 5 (A13): a report kept under a name, its view, filters
 * and period; private or shared; a rolling period worked out each time.
 */

beforeEach(function () {
    $this->travelTo('2026-12-10 09:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->logbook = logbook('Plant');
    $this->sheet = publishedSheet($this->logbook, 'GOP');
});

it('saves a report and opens it with its rolling period worked out', function () {
    $this->post(p('reports/saved'), [
        'name' => 'Generator week', 'view' => 'calendar', 'period' => 'last_7', 'shared' => false,
        'filters' => ['sheet' => $this->sheet->id, 'from' => '2026-01-01', 'nonsense' => 'x'], 'options' => ['month' => '2026-12'],
    ])->assertSessionHasNoErrors()->assertRedirectContains('view=calendar');
    $saved = inTenant(fn () => ReportDefinition::query()->sole());
    // A rolling period keeps no dates of its own; unknown filters are dropped.
    expect($saved->filters)->toBe(['sheet' => $this->sheet->id])->and($saved->options)->toBe(['month' => '2026-12']);

    $this->travelTo('2026-12-20 09:00:00');
    $to = $this->get(p("reports/saved/{$saved->id}"))->assertRedirect()->headers->get('Location');
    expect($to)->toContain('from=2026-12-14')->toContain('to=2026-12-20')->toContain('month=2026-12')->toContain('saved='.$saved->id);
    $this->get($to)->assertOk()->assertInertia(fn ($page) => $page->where('savedId', $saved->id)->has('savedReports', 1)->where('savedReports.0.canChange', true));
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'report.saved')->count()))->toBe(1);
});

it('keeps private reports to their author and lets only the author or a manager change shared ones', function () {
    as_($this->team['viewer'], 'logbook_viewer');
    $this->post(p('reports/saved'), ['name' => 'Mine', 'view' => 'overview', 'period' => 'fixed', 'filters' => ['from' => '2026-12-01', 'to' => '2026-12-05']])->assertSessionHasNoErrors();
    $this->post(p('reports/saved'), ['name' => 'Ours', 'view' => 'table', 'period' => 'this_month', 'shared' => true])->assertSessionHasNoErrors();
    [$mine, $ours] = inTenant(fn () => [ReportDefinition::query()->where('name', 'Mine')->sole(), ReportDefinition::query()->where('name', 'Ours')->sole()]);
    expect($mine->filters)->toBe(['from' => '2026-12-01', 'to' => '2026-12-05']);

    as_($this->team['auditor'], 'logbook_auditor');
    $this->get(p('reports'))->assertInertia(fn ($page) => $page->has('savedReports', 1)->where('savedReports.0.name', 'Ours')->where('savedReports.0.canChange', false));
    $this->get(p("reports/saved/{$mine->id}"))->assertNotFound();
    $this->delete(p("reports/saved/{$ours->id}"))->assertForbidden();

    as_($this->team['manager'], 'logbook_manager');
    $this->put(p("reports/saved/{$ours->id}"), ['name' => 'Ours, renamed', 'view' => 'table', 'period' => 'this_month', 'shared' => true])->assertSessionHasNoErrors();
    $this->delete(p("reports/saved/{$ours->id}"))->assertRedirect();
    expect(inTenant(fn () => ReportDefinition::query()->count()))->toBe(1);

    $this->post(p('reports/saved'), ['name' => '', 'view' => 'nowhere', 'period' => 'forever'])->assertSessionHasErrors(['name', 'view', 'period']);
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p('reports/saved'), ['name' => 'x', 'view' => 'overview', 'period' => 'fixed'])->assertForbidden();
});
