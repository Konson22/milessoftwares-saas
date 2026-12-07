<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Petrol\CashierReport;
use App\Support\BusinessDate;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** The cashier's daily report on screen, as PDF and as CSV (audit 2026-12-07, G17). */
class CashierReportController extends Controller
{
    use WorksInBranch;

    public function show(Request $request, CashierReport $report): Response
    {
        $date = $this->date($request);

        return Inertia::render('cash/report', [
            'report' => $report->day($this->branchId(), $date),
            'date' => $date,
        ]);
    }

    public function pdf(Request $request, CashierReport $report): HttpResponse
    {
        $date = $this->date($request);

        return Pdf::loadView('cash.report', ['report' => $report->day($this->branchId(), $date)])
            ->setPaper('a4', 'landscape')
            ->download('cashier-report-'.$date.'.pdf');
    }

    public function csv(Request $request, CashierReport $report): HttpResponse
    {
        $date = $this->date($request);

        return response($report->csv($report->day($this->branchId(), $date)), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="cashier-report-'.$date.'.csv"',
        ]);
    }

    private function date(Request $request): string
    {
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        return $validated['date'] ?? BusinessDate::today();
    }
}
