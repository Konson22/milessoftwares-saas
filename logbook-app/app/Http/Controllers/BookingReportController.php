<?php

namespace App\Http\Controllers;

use App\Logbook\BookingReports;
use App\Logbook\Departments;
use App\Logbook\Member;
use App\Logbook\Models\ResourceCategory;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The booking report (ADR-0036 phase 5). Figures live in BookingReports;
 * this validates the filters, renders the page and streams exports.
 */
class BookingReportController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(BookingReports::views(), 403);
        $filters = self::filters($request);

        return Inertia::render('reports/bookings', [
            'filters' => $filters,
            'report' => BookingReports::report($filters),
            'canExport' => Member::current()->can('logbook.reports.export'),
            'categories' => ResourceCategory::query()->orderBy('sort')->get(['id', 'name'])->map(fn ($c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
            'departments' => collect(Departments::names())->map(fn ($name, $id) => ['value' => (string) $id, 'label' => $name])->values()->all(),
        ]);
    }

    public function export(Request $request, string $section, string $format): StreamedResponse|HttpResponse
    {
        abort_unless(BookingReports::views() && in_array($section, BookingReports::SECTIONS, true) && in_array($format, ['csv', 'pdf'], true), 404);
        $filters = self::filters($request);
        [$title, $columns, $rows] = BookingReports::table($section, $filters);
        $tz = Workspace::current()->timezone ?? 'UTC';

        return ReportController::download($title, $columns, $rows, BookingReports::describe($filters),
            'logbook-bookings-'.$section.'-'.CarbonImmutable::now($tz)->format('Y-m-d'), $format, $this->user()->name);
    }

    /** @return array{from: string, to: string, category: string, department: string} */
    private static function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'category' => ['nullable', 'uuid'], 'department' => ['nullable', 'string', 'max:64'],
        ]);
        $today = CarbonImmutable::now(Workspace::current()->timezone ?? 'UTC');
        $from = $data['from'] ?? $today->subDays(29)->toDateString();
        $to = $data['to'] ?? $today->toDateString();
        // At most a year at once.
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
            $from = CarbonImmutable::parse($to)->subDays(366)->toDateString();
        }

        return ['from' => $from, 'to' => $to, 'category' => $data['category'] ?? '', 'department' => $data['department'] ?? ''];
    }
}
