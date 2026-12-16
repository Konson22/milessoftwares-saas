<?php

namespace App\Http\Controllers;

use App\Logbook\Models\ReportDefinition;
use App\Logbook\SavedReports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** ADR-0037 A13: saved report definitions, for readers of reports. */
class SavedReportController extends Controller
{
    public function open(string $report): RedirectResponse
    {
        $found = SavedReports::visible()->findOrFail($report);

        return to_route('reports.index', SavedReports::query($found));
    }

    public function store(Request $request): RedirectResponse
    {
        $saved = SavedReports::save(null, $request->all(), $this->user());

        return to_route('reports.index', SavedReports::query($saved))->with('success', 'Report saved'.($saved->shared ? ' and shared.' : '.'));
    }

    public function update(Request $request, string $report): RedirectResponse
    {
        $found = $this->changeable($report);
        SavedReports::save($found, $request->all(), $this->user());

        return back()->with('success', 'Saved report updated.');
    }

    public function destroy(string $report): RedirectResponse
    {
        SavedReports::remove($this->changeable($report), $this->user());

        return to_route('reports.index')->with('success', 'Saved report removed.');
    }

    private function changeable(string $id): ReportDefinition
    {
        $found = SavedReports::visible()->findOrFail($id);
        abort_unless(SavedReports::canChange($found, $this->user()), 403, 'Only its author or a Logsheet manager changes this report.');

        return $found;
    }
}
