<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Logbook\Access;
use App\Logbook\AssetCheckouts;
use App\Logbook\AssetRequests;
use App\Logbook\Assignments;
use App\Logbook\Attachments;
use App\Logbook\Calculations;
use App\Logbook\Dispatches;
use App\Logbook\Fields;
use App\Logbook\MaintenanceWork;
use App\Logbook\Models\Entry;
use App\Logbook\Models\FuelRate;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\LogSheetVersion;
use App\Logbook\Models\Shift;
use App\Logbook\Recording;
use App\Logbook\RentalHandovers;
use App\Logbook\SheetAssets;
use App\Logbook\Stops;
use App\Logbook\Tracks;
use App\Logbook\Verifications;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * What the phone app downloads to work offline: who is signed in, the
 * sheets they write on with their published version, and the versions'
 * fields (immutable, so fetched once by id).
 */
class KitController extends Controller
{
    public function me(CurrentTenant $tenant): JsonResponse
    {
        $user = $this->user();
        $organization = $tenant->require();

        return response()->json([
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'organization' => ['id' => $organization->id, 'name' => $organization->displayName, 'slug' => $organization->slug],
            'can' => [
                'write' => Gate::allows('logbook.entries.create'),
                'review' => Gate::allows('logbook.entries.review'),
                'manageTasks' => Gate::allows('logbook.tasks.manage'),
                'viewRoutes' => Gate::allows(Tracks::VIEW),
                // ADR-0034 phase 4 / ADR-0035: which asset screens the phone shows.
                'rentals' => RentalHandovers::hands(),
                'verify' => Verifications::verifies(),
                'requestMaintenance' => MaintenanceWork::requests(),
                // ADR-0036 phase 5: the Bookings screen (request, or run the check-out desk).
                'bookings' => AssetRequests::creates() || AssetCheckouts::manages(),
            ],
        ]);
    }

    /**
     * The member's kit. Each sheet names its current version: the phone
     * downloads the versions it does not hold yet.
     */
    public function kit(): JsonResponse
    {
        $sheets = Gate::allows('logbook.entries.create')
            ? Access::writableSheets()->with(['logbook:id,name,icon', 'publishedVersion:id,log_sheet_id,version,published_at,location,recording,fields'])->orderBy('name')->get()
            : collect();
        $linked = SheetAssets::linkedBySheet($sheets->pluck('id')->map(fn ($id) => (string) $id)->all());

        // ADR-0030: rates for the offline estimate (the server recalculates) and each meter's last end reading.
        $rates = FuelRate::query()->orderBy('effective_from')->orderBy('created_at')->get()
            ->groupBy('log_resource_id')->map(fn ($rows) => $rows->map(fn (FuelRate $f) => Calculations::rateSnapshot($f) + ['method' => $f->method]));
        $meters = [];
        $latest = Entry::query()->whereNotNull('meter_resource_id')->where('status', '!=', 'draft')
            ->groupBy('meter_resource_id', 'meter_measure')
            ->selectRaw('meter_resource_id as resource_id, meter_measure as measure, max(activity_started_at) as last_at');
        foreach (Entry::query()->where('status', '!=', 'draft')
            ->joinSub($latest, 'latest', fn ($j) => $j->on('log_entries.meter_resource_id', '=', 'latest.resource_id')
                ->on('log_entries.meter_measure', '=', 'latest.measure')->on('log_entries.activity_started_at', '=', 'latest.last_at'))
            ->orderBy('log_entries.meter_end')
            ->get(['log_entries.meter_resource_id', 'log_entries.meter_measure', 'log_entries.meter_end']) as $e) {
            $meters[(string) $e->meter_resource_id][(string) $e->meter_measure] = (float) $e->meter_end;
        }

        return response()->json([
            'serverTime' => now()->toIso8601String(),
            'can' => [
                'write' => Gate::allows('logbook.entries.create'),
                'review' => Gate::allows('logbook.entries.review'),
                'manageTasks' => Gate::allows('logbook.tasks.manage'),
            ],
            'limits' => [
                'fileMaxKb' => Attachments::MAX_KILOBYTES,
                'fileTypes' => explode(',', Attachments::MIMES),
                'filesPerField' => Fields::MAX_FILES,
            ],
            'sheets' => $sheets->map(fn (LogSheet $sheet) => [
                'id' => $sheet->id,
                'name' => $sheet->name,
                'code' => $sheet->code,
                'description' => $sheet->description,
                'instructions' => $sheet->instructions,
                'reviewRequired' => $sheet->review_required,
                'logbook' => ['id' => $sheet->logbook->id, 'name' => $sheet->logbook->name, 'icon' => $sheet->logbook->icon],
                'version' => [
                    'id' => $sheet->publishedVersion?->id,
                    'version' => $sheet->publishedVersion?->version,
                ],
                // GPS (ADR-0028): null when the sheet takes no location.
                'location' => Tracks::settings($sheet->publishedVersion),
                // ADR-0030: scheduled, event or on_demand.
                'recording' => ['mode' => Recording::mode($sheet), 'shifts' => Recording::settings($sheet->publishedVersion)['shifts'] ?? 'off', 'activity' => Recording::activity($sheet->publishedVersion), 'stops' => Stops::setting($sheet->publishedVersion)],
                // ADR-0031: the field naming the asset, and the assets the sheet records ([] = any of its type).
                'subject' => Recording::subjectField($sheet->publishedVersion),
                'assets' => $linked[$sheet->id] ?? [],
                // ADR-0032: only assets assigned to the person on the day (see `assignments`).
                'assignedOnly' => Assignments::required($sheet->publishedVersion),
            ])->values()->all(),
            // ADR-0032: the person's assignments that are not over; the phone checks the day offline.
            'assignments' => Assignments::currentFor($this->user()->id),
            // ADR-0032 §4: the person's planned trips still to record.
            'dispatches' => Dispatches::openFor($this->user()->id),
            // For person fields: id and name only.
            'members' => User::query()->whereIn('id', WorkspaceMember::query()->select('user_id'))->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            // For resource fields (ADR-0026 §2.10): active resources only.
            'resources' => LogResource::query()->where('active', true)->with(['location.parent', 'category:id,name'])->orderBy('code')->get()
                ->map(fn (LogResource $r) => [
                    'fuel' => $rates->get($r->id, collect())->values()->all(),
                    'meters' => (object) ($meters[$r->id] ?? []),
                    'id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'type' => $r->type, 'location' => $r->location?->path(),
                    'kind' => $r->kind, 'category' => $r->category?->name,
                ])->values()->all(),
            // ADR-0030: active shifts; logbook null means every logbook. Members only suggest.
            'shifts' => Shift::query()->where('active', true)->with('members:id')->orderBy('starts_time')->get()
                ->map(fn (Shift $s) => ['id' => $s->id, 'name' => $s->name, 'starts' => $s->starts_time, 'ends' => $s->ends_time, 'logbookId' => $s->logbook_id, 'members' => $s->members->pluck('id')->values()->all()])->values()->all(),
        ]);
    }

    /**
     * A published template version, when its sheet is within reach.
     */
    public function version(string $version): JsonResponse
    {
        $version = LogSheetVersion::query()->where('status', 'published')->whereKey($version)->firstOrFail();
        Access::sheet($version->log_sheet_id);

        return response()->json([
            'id' => $version->id,
            'sheetId' => $version->log_sheet_id,
            'version' => $version->version,
            'publishedAt' => self::time($version->published_at),
            'fields' => $version->fields,
            // ADR-0037 A14: 2 when it uses sections, rules, calculations, tables or the new types.
            'engine' => Fields::engine($version->fields),
            'location' => Tracks::settings($version),
            'subject' => Recording::subjectField($version),
        ])->header('Cache-Control', 'no-store, private');
    }
}
