<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsWork;
use App\Logbook\AssetAvailability;
use App\Logbook\Attachments;
use App\Logbook\Exceptions;
use App\Logbook\Fuel;
use App\Logbook\MaintenancePlans;
use App\Logbook\MaintenanceWork;
use App\Logbook\Member;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\MaintenancePlan;
use App\Logbook\Models\WorkFile;
use App\Logbook\Tasks;
use App\Logbook\WorkFiles;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Maintenance on the web (ADR-0034 phase 2): requests, work orders and
 * their verification; preventive plans on each asset.
 */
class MaintenanceController extends Controller
{
    use PresentsWork;

    private const TABS = ['open', 'requested', 'work_orders', 'to_verify', 'overdue', 'done', 'any'];

    public function index(Request $request): Response
    {
        $data = $request->validate([
            'tab' => ['nullable', Rule::in(self::TABS)],
            'kind' => ['nullable', Rule::in(array_keys(Maintenance::KINDS))],
            'resource' => ['nullable', 'uuid'],
            'mine' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $tab = $data['tab'] ?? 'open';
        $today = CarbonImmutable::today()->toDateString();
        $me = $this->user()->id;
        $base = fn () => MaintenanceWork::visible()
            ->when($data['mine'] ?? false, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('assignee_id', $me)->orWhere('requested_by', $me)))
            ->when(isset($data['kind']), fn (Builder $q) => $q->where('kind', $data['kind']))
            ->when(isset($data['resource']), fn (Builder $q) => $q->where('resource_id', $data['resource']));
        $scope = fn (Builder $q, string $tab) => match ($tab) {
            'open' => $q->whereIn('status', Maintenance::OPEN),
            'requested' => $q->where('status', 'requested'),
            'work_orders' => $q->whereIn('status', ['approved', 'assigned', 'in_progress']),
            'to_verify' => $q->where('status', 'completed'),
            'overdue' => $q->whereIn('status', Maintenance::OPEN)->where('due_on', '<', $today),
            'done' => $q->whereIn('status', Maintenance::ENDED),
            default => $q,
        };

        $query = $scope($base(), $tab)
            ->when(isset($data['q']) && trim($data['q']) !== '', function (Builder $q) use ($data) {
                $term = '%'.mb_strtolower(trim($data['q'])).'%';
                $q->where(fn (Builder $w) => $w->whereRaw('lower(reference) like ?', [$term])->orWhereRaw('lower(title) like ?', [$term]));
            })
            ->with(['resource:id,code,name', 'assignee:id,name'])
            ->orderByRaw("case priority when 'urgent' then 0 when 'high' then 1 when 'normal' then 2 else 3 end")
            ->latest('created_at');

        $counts = [];
        foreach (self::TABS as $name) {
            if ($name !== 'any') {
                $counts[$name] = $scope($base(), $name)->count();
            }
        }

        return Inertia::render('maintenance/index', [
            'filters' => ['tab' => $tab, 'kind' => $data['kind'] ?? '', 'resource' => $data['resource'] ?? '', 'mine' => (bool) ($data['mine'] ?? false), 'q' => $data['q'] ?? ''],
            'counts' => $counts,
            'records' => $query->paginate(25)->withQueryString()->through(fn ($m) => $m instanceof Maintenance ? self::row($m) : []),
            'labels' => self::labels(),
            'canRequest' => MaintenanceWork::requests(),
            'resources' => self::assetOptions(),
        ]);
    }

    public function show(string $maintenance): Response
    {
        $record = MaintenanceWork::find($maintenance);
        $record->load(['resource', 'assignee:id,name', 'files', 'plan']);
        $member = Member::current();
        $approves = MaintenanceWork::approves($member);
        $works = MaintenanceWork::works($record, $member);
        $issues = $record->issues()->get();

        return Inertia::render('maintenance/show', [
            'record' => [
                ...self::row($record),
                'description' => $record->description,
                'takeOutOfService' => $record->take_out_of_service,
                // ADR-0036 A6: planned downtime, in workspace time.
                'plannedFrom' => $record->planned_from !== null ? AssetAvailability::local($record->planned_from) : null,
                'plannedTo' => $record->planned_to !== null ? AssetAvailability::local($record->planned_to) : null,
                'blocksUse' => $record->blocks_use,
                'requestedBy' => $record->requested_by !== null ? Tasks::name($record->requested_by) : 'Preventive plan',
                'decidedBy' => $record->decided_by !== null ? Tasks::name($record->decided_by) : null,
                'decidedAt' => self::moment($record->decided_at),
                'decisionNote' => $record->decision_note,
                'provider' => $record->provider,
                'warrantyClaimReference' => $record->warranty_claim_reference,
                'startedAt' => self::moment($record->started_at),
                'completedAt' => self::moment($record->completed_at),
                'completedBy' => $record->completed_by !== null ? Tasks::name($record->completed_by) : null,
                'workDone' => $record->work_done,
                'partsUsed' => $record->parts_used,
                'labourHours' => $record->labour_hours,
                'cost' => $record->cost,
                'costCurrency' => $record->cost_currency,
                'reading' => $record->reading,
                'readingMeasure' => $record->reading_measure,
                'verifiedAt' => self::moment($record->verified_at),
                'verifiedBy' => $record->verified_by !== null ? Tasks::name($record->verified_by) : null,
                'verificationNote' => $record->verification_note,
                'cancelledReason' => $record->cancelled_reason,
                'plan' => $record->plan !== null ? ['title' => $record->plan->title, 'every' => MaintenancePlans::every($record->plan)] : null,
                'resourceId' => $record->resource_id,
                'assigneeId' => $record->assignee_id,
                'availability' => LogResource::OPERATIONAL[$record->resource->operational_status] ?? $record->resource->operational_status,
                'issues' => $issues->map(fn (LogException $e) => [
                    'id' => $e->id, 'reference' => $e->reference, 'title' => $e->title, 'severity' => $e->severity, 'status' => Exceptions::label($e->status),
                ])->values()->all(),
                'files' => $record->files->map(fn (WorkFile $f) => WorkFiles::row($f))->values()->all(),
            ],
            'history' => self::history('maintenance', $record->id),
            'can' => [
                'decide' => $approves && $record->status === 'requested' && $record->requested_by !== $member->id,
                'assign' => $approves && in_array($record->status, ['approved', 'assigned'], true),
                'schedule' => $approves && $record->isOpen(),
                'start' => $works && $record->status === 'assigned',
                'complete' => $works && in_array($record->status, ['assigned', 'in_progress'], true),
                'verify' => $approves && $record->status === 'completed' && $record->completed_by !== $member->id,
                'sendBack' => $approves && $record->status === 'completed',
                'cancel' => $record->isOpen() && ($approves || ($record->requested_by === $member->id && $record->status === 'requested')),
                'files' => ! in_array($record->status, Maintenance::ENDED, true) && ($works || $record->requested_by === $member->id),
            ],
            'members' => $approves ? WorkspaceMember::options() : [],
            'currentReading' => [
                'odometer' => Fuel::currentReading($record->resource_id, 'odometer'),
                'hour_meter' => Fuel::currentReading($record->resource_id, 'hour_meter'),
            ],
            'labels' => self::labels(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'resource_id' => ['required', 'uuid'],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'priority' => ['nullable', Rule::in(array_keys(Maintenance::PRIORITIES))],
            'take_out_of_service' => ['nullable', 'boolean'],
            'issue_ids' => ['nullable', 'array', 'max:20'],
            'issue_ids.*' => ['uuid'],
            'due_on' => ['nullable', 'date'],
        ]);
        $record = MaintenanceWork::request($data, $this->user());

        return to_route('maintenance.show', $record->id)->with('success', "{$record->reference} requested.");
    }

    public function approve(Request $request, string $maintenance): RedirectResponse
    {
        $this->reason($request, 'decision_note');
        $data = $request->validate(['decision_note' => ['nullable', 'string', 'max:2000']]);
        $record = MaintenanceWork::approve(MaintenanceWork::find($maintenance), $this->user(), $data['decision_note'] ?? null, $this->revision($request));

        return back()->with('success', "{$record->reference} approved.");
    }

    public function reject(Request $request, string $maintenance): RedirectResponse
    {
        $this->reason($request, 'decision_note');
        $data = $request->validate(['decision_note' => ['required', 'string', 'max:2000']]);
        $record = MaintenanceWork::reject(MaintenanceWork::find($maintenance), $this->user(), $data['decision_note'], $this->revision($request));

        return back()->with('success', "{$record->reference} rejected.");
    }

    public function assign(Request $request, string $maintenance): RedirectResponse
    {
        $data = $request->validate([
            'assignee_id' => ['nullable', 'uuid'], 'provider' => ['nullable', 'string', 'max:160'], 'due_on' => ['nullable', 'date'],
            'warranty_claim_reference' => ['nullable', 'string', 'max:80'],
        ]);
        $record = MaintenanceWork::assign(MaintenanceWork::find($maintenance), $this->user(), $data['assignee_id'] ?? null, $data['provider'] ?? null, $data['due_on'] ?? null, $this->revision($request), $data['warranty_claim_reference'] ?? null);

        return back()->with('success', "Work order {$record->reference} issued.");
    }

    public function schedule(Request $request, string $maintenance): RedirectResponse
    {
        $data = $request->validate(['planned_from' => ['nullable', 'string'], 'planned_to' => ['nullable', 'string'], 'blocks_use' => ['boolean']]);
        [$record, $affected] = MaintenanceWork::schedule(MaintenanceWork::find($maintenance), $this->user(), $data['planned_from'] ?? null, $data['planned_to'] ?? null,
            (bool) ($data['blocks_use'] ?? false), $this->revision($request));
        $message = $record->planned_from === null ? 'Downtime plan removed.' : 'Downtime planned.';
        if ($affected !== []) {
            return back()->with('success', $message.' It falls on '.count($affected).' '.(count($affected) === 1 ? 'booking' : 'bookings').': '
                .implode('; ', array_map(fn ($a) => "{$a['label']} ({$a['from']} to {$a['to']})", $affected)).'. Move them to another time or asset.');
        }

        return back()->with('success', $message);
    }

    public function start(Request $request, string $maintenance): RedirectResponse
    {
        $record = MaintenanceWork::start(MaintenanceWork::find($maintenance), $this->user(), $this->revision($request));

        return back()->with('success', "{$record->reference} in progress.");
    }

    public function complete(Request $request, string $maintenance): RedirectResponse
    {
        $data = $request->validate([
            'work_done' => ['required', 'string', 'max:5000'],
            'parts_used' => ['nullable', 'string', 'max:5000'],
            'labour_hours' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'cost_currency' => ['nullable', 'string', 'size:3'],
            'reading' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'reading_measure' => ['nullable', Rule::in(['odometer', 'hour_meter'])],
        ]);
        $record = MaintenanceWork::complete(MaintenanceWork::find($maintenance), $this->user(), $data, $this->revision($request));

        return back()->with('success', "{$record->reference} completed: waiting for verification.");
    }

    public function verify(Request $request, string $maintenance): RedirectResponse
    {
        $this->reason($request, 'verification_note');
        $data = $request->validate(['verification_note' => ['nullable', 'string', 'max:2000']]);
        $record = MaintenanceWork::verify(MaintenanceWork::find($maintenance), $this->user(), $data['verification_note'] ?? null, $this->revision($request));

        return back()->with('success', "{$record->reference} verified.");
    }

    public function sendBack(Request $request, string $maintenance): RedirectResponse
    {
        $this->reason($request, 'verification_note');
        $data = $request->validate(['verification_note' => ['required', 'string', 'max:2000']]);
        $record = MaintenanceWork::sendBack(MaintenanceWork::find($maintenance), $this->user(), $data['verification_note'], $this->revision($request));

        return back()->with('success', "{$record->reference} sent back.");
    }

    public function cancel(Request $request, string $maintenance): RedirectResponse
    {
        $this->reason($request, 'cancelled_reason');
        $data = $request->validate(['cancelled_reason' => ['required', 'string', 'max:2000']]);
        $record = MaintenanceWork::cancel(MaintenanceWork::find($maintenance), $this->user(), $data['cancelled_reason'], $this->revision($request));

        return back()->with('success', "{$record->reference} cancelled.");
    }

    public function upload(Request $request, string $maintenance): RedirectResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:'.Attachments::MAX_KILOBYTES, 'mimes:'.Attachments::MIMES]]);
        WorkFiles::add(MaintenanceWork::find($maintenance), 'evidence', $data['file'], $this->user());

        return back()->with('success', 'File added.');
    }

    public function removeFile(string $file): RedirectResponse
    {
        $file = WorkFile::query()->whereNotNull('maintenance_id')->findOrFail($file);
        MaintenanceWork::find((string) $file->maintenance_id);
        WorkFiles::remove($file, $this->user());

        return back()->with('success', 'File removed.');
    }

    // ---- Preventive plans (on the asset) ----

    public function storePlan(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        MaintenancePlans::save($resource, $this->planInput($request), $this->user());

        return back()->with('success', 'Maintenance plan added.');
    }

    public function updatePlan(Request $request, string $resource, string $plan): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        $plan = MaintenancePlan::query()->where('resource_id', $resource->id)->findOrFail($plan);
        MaintenancePlans::save($resource, $this->planInput($request), $this->user(), $plan);

        return back()->with('success', 'Maintenance plan saved.');
    }

    /**
     * The asset page's maintenance tab.
     *
     * @return array<string, mixed>
     */
    public static function forAsset(LogResource $resource): array
    {
        $member = Member::current();

        return [
            'plans' => MaintenancePlan::query()->where('resource_id', $resource->id)->orderByDesc('active')->orderBy('title')->get()
                ->map(function (MaintenancePlan $plan) {
                    $status = MaintenancePlans::status($plan);

                    return [
                        'id' => $plan->id, 'title' => $plan->title, 'description' => $plan->description, 'every' => MaintenancePlans::every($plan),
                        'intervalDays' => $plan->interval_days, 'intervalUsage' => $plan->interval_usage, 'usageMeasure' => $plan->usage_measure,
                        'leadDays' => $plan->lead_days, 'leadUsage' => $plan->lead_usage, 'priority' => $plan->priority,
                        'takeOutOfService' => $plan->take_out_of_service, 'active' => $plan->active,
                        'lastDoneOn' => $plan->last_done_on?->toDateString(), 'lastDoneReading' => $plan->last_done_reading,
                        'dueOn' => $status['dueOn'], 'dueReading' => $status['dueReading'], 'reading' => $status['reading'], 'due' => $status['due'],
                    ];
                })->values()->all(),
            'records' => MaintenanceWork::visible()->where('resource_id', $resource->id)->with(['resource:id,code,name', 'assignee:id,name'])
                ->latest('created_at')->limit(50)->get()->map(fn (Maintenance $m) => self::row($m))->values()->all(),
            'openIssues' => Exceptions::visible()->where('resource_id', $resource->id)->whereIn('status', LogException::OPEN)
                ->orderBy('created_at')->get(['id', 'reference', 'title', 'severity'])
                ->map(fn (LogException $e) => ['value' => $e->id, 'label' => "{$e->reference} · {$e->title}", 'severity' => $e->severity])->values()->all(),
            'can' => ['request' => MaintenanceWork::requests($member), 'plan' => MaintenancePlans::manages($member)],
            'measures' => MaintenancePlans::MEASURES,
            'labels' => self::labels(),
        ];
    }

    /** @return array<string, mixed> */
    public static function row(Maintenance $record): array
    {
        return [
            'id' => $record->id,
            'reference' => $record->reference,
            'title' => $record->title,
            'kind' => $record->kind,
            'priority' => $record->priority,
            'status' => $record->status,
            'overdue' => $record->overdue(),
            'resource' => ['id' => $record->resource->id, 'label' => $record->resource->label()],
            'assignee' => $record->assignee?->name,
            'provider' => $record->provider,
            'dueOn' => $record->due_on?->toDateString(),
            'createdAt' => self::moment($record->created_at),
            'revision' => $record->revision,
        ];
    }

    /** @return array{statuses: array<string, string>, kinds: array<string, string>, priorities: array<string, string>} */
    public static function labels(): array
    {
        return ['statuses' => Maintenance::STATUSES, 'kinds' => Maintenance::KINDS, 'priorities' => Maintenance::PRIORITIES];
    }

    /** @return list<array{value: string, label: string}> */
    private static function assetOptions(): array
    {
        return array_values(LogResource::query()->whereNotIn('lifecycle_stage', ['disposed', 'retired'])->orderBy('code')->get(['id', 'code', 'name'])
            ->map(fn (LogResource $r) => ['value' => $r->id, 'label' => $r->label()])->all());
    }

    /** @return array<string, mixed> */
    private function planInput(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'interval_days' => ['nullable', 'integer', 'min:1', 'max:3660'],
            'interval_usage' => ['nullable', 'numeric', 'gt:0', 'max:10000000'],
            'usage_measure' => ['nullable', Rule::in(array_keys(MaintenancePlans::MEASURES))],
            'lead_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'lead_usage' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'last_done_on' => ['nullable', 'date'],
            'last_done_reading' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'priority' => ['nullable', Rule::in(array_keys(Maintenance::PRIORITIES))],
            'take_out_of_service' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
        ]);
    }

    /** The page's reason box sends `reason`; the record calls it by its own name. */
    private function reason(Request $request, string $field): void
    {
        if (! $request->filled($field) && $request->filled('reason')) {
            $request->merge([$field => $request->input('reason')]);
        }
    }

    private function revision(Request $request): ?int
    {
        $revision = $request->input('revision');

        return is_numeric($revision) ? (int) $revision : null;
    }
}
