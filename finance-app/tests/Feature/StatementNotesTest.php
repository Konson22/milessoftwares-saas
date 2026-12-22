<?php

use App\Models\AuditEvent;
use App\Models\FiscalYear;
use App\Models\StatementNote;
use Illuminate\Support\Str;

/*
| Narrative notes to the financial statements (RFQ 5.1.14): kept per financial year, read with the
| statements, written by those who manage periods, every change audited.
*/

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->actingAsMember('acme', ['finance.periods.manage']);
    $this->post(test()->workspaceUrl('acme', 'periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
    $this->year = $this->asTenant('acme', fn () => FiscalYear::query()->sole()->id);
});

function notesUrl(string $path = ''): string
{
    return test()->workspaceUrl('acme', 'reports/notes'.$path);
}

it('adds, edits and removes a note, in order, and audits each change', function () {
    $this->actingAsMember('acme', ['finance.reports.view', 'finance.periods.manage']);

    $this->post(notesUrl(), ['fiscal_year_id' => $this->year, 'title' => 'Accounting policies', 'body' => 'Prepared on the accrual basis.'])->assertSessionHasNoErrors();
    $this->post(notesUrl(), ['fiscal_year_id' => $this->year, 'title' => 'Going concern', 'body' => 'No doubt.'])->assertSessionHasNoErrors();
    $first = $this->asTenant('acme', fn () => StatementNote::query()->orderBy('position')->first());
    $this->put(notesUrl("/{$first->id}"), ['title' => 'Accounting policies', 'body' => 'Accrual basis, USD.'])->assertSessionHasNoErrors();

    $this->get(notesUrl())->assertInertia(fn ($page) => $page->where('notes.0.body', 'Accrual basis, USD.')->where('notes.1.title', 'Going concern'));

    $this->delete(notesUrl("/{$first->id}"))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => StatementNote::query()->count()))->toBe(1)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'like', 'statement_note.%')->count()))->toBe(4);
});

it('lets those who read statements see the notes but not change them', function () {
    $this->actingAsMember('acme', ['finance.reports.view']);

    $this->get(notesUrl())->assertOk();
    $this->post(notesUrl(), ['fiscal_year_id' => $this->year, 'title' => 'x', 'body' => 'y'])->assertForbidden();
});

it('needs a title and text, and a year of this organization', function () {
    $this->actingAsMember('acme', ['finance.reports.view', 'finance.periods.manage']);

    $this->post(notesUrl(), ['fiscal_year_id' => $this->year, 'title' => '', 'body' => ''])->assertSessionHasErrors(['title', 'body']);
    $this->post(notesUrl(), ['fiscal_year_id' => (string) Str::uuid(), 'title' => 'x', 'body' => 'y'])->assertSessionHasErrors('fiscal_year_id');
});
