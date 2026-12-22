<?php

namespace App\Http\Controllers;

use App\Finance\Audit;
use App\Models\FiscalYear;
use App\Models\StatementNote;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Notes to the financial statements (RFQ 5.1.14): written by the organization for each financial
 * year, read by those who see statements and changed by those who manage periods. Every change is audited.
 */
class StatementNoteController extends Controller
{
    public function index(Request $request): Response
    {
        $years = FiscalYear::query()->orderByDesc('starts_on')->get(['id', 'name']);
        $year = $years->firstWhere('id', $request->query('year')) ?? $years->first();

        return Inertia::render('reports/notes', [
            'years' => $years->map(fn (FiscalYear $y) => ['id' => $y->id, 'name' => $y->name])->values(),
            'yearId' => $year?->id,
            'notes' => $year === null ? [] : StatementNote::query()->where('fiscal_year_id', $year->id)->orderBy('position')
                ->get()->map(fn (StatementNote $n) => ['id' => $n->id, 'title' => $n->title, 'body' => $n->body])->values(),
        ]);
    }

    public function store(Request $request, Audit $audit): RedirectResponse
    {
        $data = $this->validated($request) + $request->validate(['fiscal_year_id' => ['required', 'uuid', $this->ours('fiscal_years')]]);
        $note = StatementNote::query()->create($data + [
            'position' => 1 + (int) StatementNote::query()->where('fiscal_year_id', $data['fiscal_year_id'])->max('position'),
            'updated_by' => $this->user($request)->id,
        ]);
        $audit->record('statement_note.added', $note, null, ['title' => $note->title], $this->user($request));

        return back()->with('success', 'Note added.');
    }

    public function update(Request $request, StatementNote $note, Audit $audit): RedirectResponse
    {
        $old = ['title' => $note->title, 'body' => $note->body];
        $note->forceFill($this->validated($request) + ['updated_by' => $this->user($request)->id])->save();
        $audit->record('statement_note.updated', $note, $old, ['title' => $note->title, 'body' => $note->body], $this->user($request));

        return back()->with('success', 'Note saved.');
    }

    public function destroy(Request $request, StatementNote $note, Audit $audit): RedirectResponse
    {
        $audit->record('statement_note.removed', $note, ['title' => $note->title, 'body' => $note->body], null, $this->user($request));
        $note->delete();

        return back()->with('success', 'Note removed.');
    }

    /** @return array{title: string, body: string} */
    private function validated(Request $request): array
    {
        return $request->validate(['title' => ['required', 'string', 'max:150'], 'body' => ['required', 'string', 'max:10000']]);
    }
}
