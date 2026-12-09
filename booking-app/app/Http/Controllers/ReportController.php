<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Department;
use App\Models\ResourceType;
use App\Models\User;
use App\Reports\BookingReports;
use App\Reports\XlsxExport;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\Settings;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The report page and its PDF / Excel exports share one builder, so an
 * export can never contain more than the page would show its viewer.
 */
class ReportController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $reports = new BookingReports($user, $request->query());
        $type = (string) $request->query('type', 'summary');

        return Inertia::render('reports/index', [
            'report' => $reports->build($type),
            'types' => collect(BookingReports::TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'filters' => $reports->filters,
            'scope' => $reports->scope['level'],
            'filterText' => $reports->describeFilters(),
            'resources' => $reports->resources()->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values(),
            'resourceTypes' => ResourceType::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'departments' => $reports->scope['level'] === 'all' ? Department::query()->orderBy('name')->get(['id', 'name']) : [],
            'users' => $reports->scope['level'] === 'own' ? [] : User::query()->whereIn('id', Booking::query()->select('organizer_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function export(Request $request): HttpResponse
    {
        /** @var User $user */
        $user = $request->user();
        $reports = new BookingReports($user, $request->query());
        $report = $reports->build((string) $request->query('type', 'summary'));
        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'pdf';
        $organization = (string) Settings::get('organization_name');
        $generated = Clock::dateTime(now()).' ('.Clock::tz().')';
        $filename = Str::slug($organization.' '.$report['title'].' '.$reports->filters['from'].' '.$reports->filters['to']).'.'.$format;

        Audit::record('report.exported', null, null, ['report' => $report['type'], 'format' => $format, 'filters' => $reports->filters], $report['title']);

        if ($format === 'xlsx') {
            return (new XlsxExport)->download($filename, $organization, $report, $reports->describeFilters(), $generated, $user->name);
        }

        $logo = Settings::get('organization_logo');
        $logoData = is_string($logo) && Storage::disk('local')->exists($logo)
            ? 'data:'.Storage::disk('local')->mimeType($logo).';base64,'.base64_encode((string) Storage::disk('local')->get($logo))
            : null;

        return Pdf::loadView('reports.pdf', [
            'organization' => $organization,
            'logo' => $logoData,
            'report' => $report,
            'filters' => $reports->describeFilters(),
            'generated' => $generated,
            'by' => $user->name,
        ])->setPaper('a4', count($report['columns']) > 7 ? 'landscape' : 'portrait')->download($filename);
    }
}
