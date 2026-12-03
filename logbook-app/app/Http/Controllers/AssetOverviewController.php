<?php

namespace App\Http\Controllers;

use App\Logbook\Assets;
use App\Logbook\Assignments;
use App\Logbook\Models\AssetDisposal;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\Verification;
use App\Logbook\Models\WorkFile;
use App\Logbook\RentalReports;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The asset dashboard (ADR-0034 phase 4): the register by stage,
 * availability, condition and category, what needs attention now, and the
 * asset reports grouped in one place. Counts and lists only; costs stay in
 * the cost report, per currency.
 */
class AssetOverviewController extends Controller
{
    public function __invoke(): Response
    {
        $today = Assignments::today();
        $soon = CarbonImmutable::parse($today, Workspace::current()->timezone ?? 'UTC')->addDays(30)->toDateString();
        $assets = fn (): Builder => Assets::visible()->where('kind', 'asset');
        $inService = fn (): Builder => $assets()->whereNotIn('lifecycle_stage', ['disposed', 'retired']);
        $count = fn (Builder $q, string $column): array => $q->toBase()->select(["{$column} as k"])->selectRaw('count(*) as n')->groupBy($column)->pluck('n', 'k')
            ->map(fn ($n) => (int) $n)->all();
        $row = fn (LogResource $r): array => ['id' => $r->id, 'label' => $r->label(), 'location' => $r->location?->path()];
        $withCustodian = ResourceAssignment::query()->where('role', 'custodian')->whereDate('starts_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))->select('log_resource_id');
        $categories = ResourceCategory::query()->pluck('name', 'id');

        return Inertia::render('resources/overview', [
            'totals' => [
                'assets' => $assets()->count(),
                'inService' => $inService()->count(),
                'outOfService' => $inService()->whereIn('operational_status', ['out_of_service', 'under_maintenance'])->count(),
                'noCustodian' => $inService()->whereNotIn('id', $withCustodian)->count(),
            ],
            'byStage' => $count($assets(), 'lifecycle_stage'),
            'byAvailability' => $count($inService(), 'operational_status'),
            'byCondition' => $count($inService()->whereNotNull('condition'), 'condition'),
            'byCategory' => collect($count($inService(), 'category_id'))
                ->map(fn ($n, $id) => ['name' => $categories[$id] ?? 'No category', 'count' => $n])->sortByDesc('count')->values()->all(),
            'labels' => ['stage' => LogResource::LIFECYCLE, 'availability' => LogResource::OPERATIONAL, 'condition' => LogResource::CONDITIONS],
            'attention' => [
                'outOfService' => $inService()->whereIn('operational_status', ['out_of_service', 'under_maintenance'])->with('location.parent')
                    ->orderBy('code')->limit(8)->get()->map(fn (LogResource $r) => [...$row($r), 'status' => LogResource::OPERATIONAL[$r->operational_status] ?? $r->operational_status,
                        'note' => $r->operational_note])->values()->all(),
                'issues' => LogException::query()->whereNotNull('resource_id')->whereIn('status', LogException::OPEN)->whereIn('severity', ['high', 'critical'])
                    ->with('resource:id,code,name')->latest('created_at')->limit(8)->get()
                    ->map(fn (LogException $e) => ['id' => $e->id, 'reference' => $e->reference, 'title' => $e->title, 'severity' => $e->severity,
                        'asset' => $e->resource->label()])->values()->all(),
                'maintenanceOverdue' => Maintenance::query()->whereIn('status', Maintenance::OPEN)->whereNotNull('due_on')->whereDate('due_on', '<', $today)
                    ->with('resource:id,code,name')->orderBy('due_on')->limit(8)->get()
                    ->map(fn (Maintenance $m) => ['id' => $m->id, 'reference' => $m->reference, 'title' => $m->title, 'dueOn' => $m->due_on?->toDateString(),
                        'asset' => $m->resource->label()])->values()->all(),
                'documents' => WorkFile::query()->whereNotNull('resource_id')->whereNotNull('expires_on')->whereDate('expires_on', '<=', $soon)
                    ->with('resource:id,code,name')->orderBy('expires_on')->limit(8)->get()
                    ->map(fn (WorkFile $f) => ['id' => $f->id, 'name' => $f->name, 'resourceId' => $f->resource_id, 'asset' => $f->resource?->label(),
                        'expiresOn' => $f->expires_on?->toDateString(), 'expired' => $f->expires_on !== null && $f->expires_on->toDateString() < $today])->values()->all(),
            ],
            'pending' => [
                'transfers' => AssetTransfer::query()->whereIn('status', AssetTransfer::OPEN)->count(),
                'disposals' => AssetDisposal::query()->whereIn('status', AssetDisposal::OPEN)->count(),
                'verifications' => Verification::query()->where('status', 'open')->count(),
                'maintenance' => Maintenance::query()->whereIn('status', Maintenance::OPEN)->count(),
            ],
            'rentals' => RentalReports::tiles(),
            'reports' => [
                'assets' => Gate::allows('logbook.reports.view'),
                'costs' => Gate::any(['logbook.reports.view', 'logbook.assets.manage', 'logbook.manage']),
                'rentals' => RentalReports::tiles() !== null && Gate::any(['logbook.reports.view', 'logbook.rentals.manage', 'logbook.manage']),
                'labels' => Gate::allows('manage-assets'),
            ],
        ]);
    }
}
