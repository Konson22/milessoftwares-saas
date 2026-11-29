<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Logbook;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Schedule;
use App\Logbook\Models\SheetAssignment;
use App\Logbook\Packages;

/*
 * ADR-0037 phase 4 (A8): a package installs a logbook, its sheets from
 * the starters, schedules and assignments in one step; codes already
 * taken move on; drafts on request.
 */

beforeEach(function () {
    $this->travelTo('2026-12-03 08:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
});

it('installs every package as a working logbook, published with its schedules and assignments', function () {
    $this->get(p('packages'))->assertInertia(fn ($page) => $page->has('packages', count(Packages::all())));
    foreach (array_keys(Packages::all()) as $key) {
        $this->post(p('packages'), ['package' => $key])->assertSessionHasNoErrors()->assertRedirect();
    }
    [$logbooks, $sheets, $schedules] = inTenant(fn () => [Logbook::query()->count(), LogSheet::query()->get(), Schedule::query()->get()]);
    expect($logbooks)->toBe(count(Packages::all()))
        ->and($sheets->every(fn (LogSheet $s) => $s->status === 'active' && $s->published_version_id !== null))->toBeTrue()
        // Shared starters (inspection, maintenance, incidents) got the next free code.
        ->and($sheets->pluck('code')->all())->toContain('INS', 'INS2', 'MNT', 'MNT2', 'INC', 'INC2', 'PTL', 'VIS', 'RCC');

    $cold = inTenant(fn () => LogSheet::query()->where('code', 'TMP')->sole());
    $tmp = $schedules->firstWhere('log_sheet_id', $cold->id);
    expect($tmp->responsibility)->toBe('asset')->and(count($tmp->times))->toBe(2);
    $patrol = $schedules->firstWhere('log_sheet_id', inTenant(fn () => LogSheet::query()->where('code', 'PTL')->value('id')));
    expect($patrol->frequency)->toBe('hourly')->and(count($patrol->times))->toBe(6);
    expect(inTenant(fn () => SheetAssignment::query()->where('log_sheet_id', $cold->id)->value('target_type')))->toBe('custodian');
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'logbook.package_installed')->count()))->toBe(count(Packages::all()));
});

it('assigns the sheets to the chosen department, or leaves them as drafts', function () {
    $department = $this->platform()->department('acme', 'Security');
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('packages'), ['package' => 'general', 'department_id' => $department])->assertSessionHasNoErrors();
    expect(inTenant(fn () => Logbook::query()->where('department_id', $department)->count()))->toBe(1)
        ->and(inTenant(fn () => SheetAssignment::query()->where('target_type', 'department')->where('target_id', $department)->count()))->toBe(2);

    $this->post(p('packages'), ['package' => 'cold_storage', 'name' => 'Pharmacy cold chain', 'publish' => false])->assertSessionHasNoErrors();
    $book = inTenant(fn () => Logbook::query()->where('name', 'Pharmacy cold chain')->sole());
    $drafts = inTenant(fn () => LogSheet::query()->where('logbook_id', $book->id)->get());
    expect($drafts)->toHaveCount(2)->and($drafts->every(fn (LogSheet $s) => $s->status === 'draft'))->toBeTrue()
        ->and(inTenant(fn () => Schedule::query()->whereIn('log_sheet_id', $drafts->pluck('id'))->count()))->toBe(0);
});

it('is for Logbook managers only, and only the packages offered', function () {
    $this->post(p('packages'), ['package' => 'spaceship'])->assertSessionHasErrors('package');
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('packages'))->assertForbidden();
    $this->post(p('packages'), ['package' => 'general'])->assertForbidden();
});
