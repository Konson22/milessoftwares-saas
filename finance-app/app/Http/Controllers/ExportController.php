<?php

namespace App\Http\Controllers;

use App\Finance\Audit;
use App\Finance\ExportJobs;
use App\Finance\Payroll\StaffScope;
use App\Models\ExportJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The large exports a member asked for (App\Finance\ExportJobs): PDF reports too long to wait for
 * and complete exports of the books, each kept a week, for whoever asked.
 */
class ExportController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('exports/index', [
            'exports' => ExportJob::query()->where('requested_by', $this->user($request)->id)->orderByDesc('created_at')->limit(50)->get()->map(fn (ExportJob $job) => [
                'id' => $job->id,
                'name' => $job->name,
                'kind' => $job->kind,
                'status' => $job->status,
                'rows' => $job->rows_total,
                'size' => $job->size,
                'sha256' => $job->sha256,
                'error' => $job->error,
                'requestedAt' => $job->created_at->toIso8601String(),
                'expiresAt' => $job->expires_at?->toDateString(),
            ]),
            'canExportAll' => $this->user($request)->can('finance.data.export'),
        ]);
    }

    /** Asks for the complete export of the books, built after the response. */
    public function full(Request $request, ExportJobs $jobs, StaffScope $scope): RedirectResponse
    {
        $jobs->queueFull($this->organizationId(), $this->user($request), $scope->organizationWide('finance.payroll.pay.view'));

        return to_route('exports.index')->with('success', 'Your export is being prepared. Refresh this page in a few minutes.');
    }

    public function download(Request $request, ExportJob $job, Audit $audit): StreamedResponse
    {
        $user = $this->user($request);
        abort_unless($job->requested_by === $user->id, 403);
        abort_unless($job->status === ExportJob::READY && $job->result_path !== null && Storage::disk(ExportJobs::DISK)->exists($job->result_path), 404);
        if ($job->kind === 'full') {
            abort_unless($user->can('finance.data.export'), 403);
        }
        $audit->record('export.downloaded', $job, null, ['kind' => $job->kind, 'sha256' => $job->sha256], $user);

        return Storage::disk(ExportJobs::DISK)->download($job->result_path, "{$job->name}.zip");
    }
}
