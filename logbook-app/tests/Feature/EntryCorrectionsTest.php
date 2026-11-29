<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\EntryCorrection;
use App\Logbook\Models\EntryRevision;

/*
 * ADR-0037 phase 3 (A11): a reviewed or finalized entry is corrected
 * through a correction request with its reason, by its author or a
 * logbook manager. It goes back to the author as returned; the correction
 * is a new revision, reviewed again; nothing earlier is overwritten.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->logbook = logbook();
    $this->reviewed = publishedSheet($this->logbook, 'GEN', review: true);
    $this->plain = publishedSheet($this->logbook, 'OBS', review: false);
    addMember($this->logbook, $this->team['writer']);
    addMember($this->logbook, $this->team['reviewer'], 'reviewer');
});

it('sends a reviewed entry back for correction, keeps the reviewed revision, and reviews the correction again', function () {
    as_($this->team['writer'], 'logbook_contributor');
    writeEntry($this->reviewed, generatorValues(['hours' => '7']))->assertSessionHasNoErrors();
    $entry = latestEntry();
    // Not before it is reviewed: submitted entries are returned by reviewers.
    $this->post(p("entries/{$entry->id}/correction"), ['reason' => 'Wrong hours'])->assertSessionHasErrors('reason');

    as_($this->team['reviewer'], 'logbook_reviewer');
    $this->post(p("entries/{$entry->id}/review"), ['decision' => 'reviewed'])->assertSessionHasNoErrors();
    // A reviewer who does not manage the logbook does not reopen it.
    $this->post(p("entries/{$entry->id}/correction"), ['reason' => 'Wrong hours'])->assertForbidden();

    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("entries/{$entry->id}"))->assertInertia(fn ($page) => $page->where('can.requestCorrection', true));
    $this->post(p("entries/{$entry->id}/correction"), ['reason' => ' '])->assertSessionHasErrors('reason');
    $this->post(p("entries/{$entry->id}/correction"), ['reason' => 'The hour meter was read wrong'])->assertRedirect();
    $entry = latestEntry();
    expect($entry->status)->toBe('returned')->and($entry->reviewed_at)->toBeNull();
    $this->get(p("entries/{$entry->id}/edit"))->assertInertia(fn ($page) => $page->where('entry.returnComment', 'Correction: The hour meter was read wrong'));

    $this->put(p("entries/{$entry->id}"), ['occurred_at' => $entry->occurred_at->format('Y-m-d\TH:i'), 'values' => generatorValues(['hours' => '8'])])->assertSessionHasNoErrors();
    $this->post(p("entries/{$entry->id}/submit"))->assertSessionHasNoErrors();
    $entry = latestEntry();
    expect($entry->status)->toBe('submitted')->and($entry->revision)->toBe(2)
        ->and(inTenant(fn () => EntryRevision::query()->where('log_entry_id', $entry->id)->orderBy('revision')->get()->map(fn ($r) => $r->values['hours'])->all()))->toEqual(['7', '8'])
        ->and(inTenant(fn () => EntryCorrection::query()->sole()->corrected_revision))->toBe(2);

    as_($this->team['reviewer'], 'logbook_reviewer');
    $this->post(p("entries/{$entry->id}/review"), ['decision' => 'reviewed'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => AuditEvent::query()->where('subject_id', $entry->id)->orderBy('created_at')->pluck('action')->all()))
        ->toContain('entry.correction_requested', 'entry.resubmitted');
});

it('lets a logbook manager send a finalized entry back, and has the correction reviewed', function () {
    as_($this->team['writer'], 'logbook_contributor');
    writeEntry($this->plain)->assertSessionHasNoErrors();
    $entry = latestEntry();
    expect($entry->status)->toBe('finalized');

    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("entries/{$entry->id}/correction"), ['reason' => 'Missing the second reading'])->assertSessionHasNoErrors();
    expect(latestEntry()->status)->toBe('returned');
    // The manager does not change someone else's entry.
    $this->put(p("entries/{$entry->id}"), ['occurred_at' => $entry->occurred_at->format('Y-m-d\TH:i'), 'values' => generatorValues()])->assertForbidden();

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("entries/{$entry->id}/submit"))->assertSessionHasNoErrors();
    // A corrected entry is reviewed even on a sheet without review.
    expect(latestEntry()->status)->toBe('submitted');
});
