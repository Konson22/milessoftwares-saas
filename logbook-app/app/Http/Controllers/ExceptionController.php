<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsWork;
use App\Logbook\Access;
use App\Logbook\Attachments;
use App\Logbook\Exceptions;
use App\Logbook\MaintenanceWork;
use App\Logbook\Member;
use App\Logbook\Models\ExceptionEntry;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\MaintenanceIssue;
use App\Logbook\Models\Task;
use App\Logbook\Models\WorkFile;
use App\Logbook\Tasks;
use App\Logbook\WorkFiles;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Exceptions on the web (ADR-0026 §2.7): the list, one exception with its
 * source reading, corrective tasks, evidence and history.
 */
class ExceptionController extends Controller
{
    use PresentsWork;

    public function index(Request $request): Response
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...LogException::STATUSES, 'overdue', 'active', 'restricting', 'any'])],
            'category' => ['nullable', Rule::in(array_keys(LogException::CATEGORIES))],
            'resource' => ['nullable', 'uuid'],
            'severity' => ['nullable', Rule::in(LogException::SEVERITIES)],
            'mine' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $filter = $data['status'] ?? 'active';
        $now = CarbonImmutable::now();
        $me = $this->user()->id;
        $base = fn () => Exceptions::visible()->when($data['mine'] ?? false, fn (Builder $q) => $q->where('assignee_id', $me));

        $query = $base()
            ->when($filter === 'active', fn (Builder $q) => $q->whereIn('status', LogException::OPEN))
            ->when($filter === 'overdue', fn (Builder $q) => $q->whereIn('status', LogException::OPEN)->where('due_at', '<', $now))
            ->when(in_array($filter, LogException::STATUSES, true), fn (Builder $q) => $q->where('status', $filter))
            ->when($filter === 'restricting', fn (Builder $q) => $q->where('restriction', '!=', 'none')->whereNull('cleared_at')->where('status', '!=', 'duplicate'))
            ->when(isset($data['severity']), fn (Builder $q) => $q->where('severity', $data['severity']))
            ->when(isset($data['category']), fn (Builder $q) => $q->where('category', $data['category']))
            ->when(isset($data['resource']), fn (Builder $q) => $q->where('resource_id', $data['resource']))
            ->when(isset($data['q']) && trim($data['q']) !== '', function (Builder $q) use ($data) {
                $term = '%'.mb_strtolower(trim($data['q'])).'%';
                $q->where(fn (Builder $w) => $w->whereRaw('lower(reference) like ?', [$term])->orWhereRaw('lower(title) like ?', [$term]));
            })
            ->with(['logbook:id,name', 'sheet:id,name,code', 'assignee:id,name'])
            ->orderByRaw("case severity when 'critical' then 0 when 'high' then 1 when 'medium' then 2 else 3 end")
            ->latest('created_at');

        $counts = [];
        foreach (LogException::STATUSES as $status) {
            $counts[$status] = $base()->where('status', $status)->count();
        }
        $counts['overdue'] = $base()->whereIn('status', LogException::OPEN)->where('due_at', '<', $now)->count();
        $counts['restricting'] = $base()->where('restriction', '!=', 'none')->whereNull('cleared_at')->where('status', '!=', 'duplicate')->count();
        $openBySeverity = $base()->whereIn('status', LogException::OPEN)
            ->selectRaw('severity, count(*) as total')->groupBy('severity')->pluck('total', 'severity');

        return Inertia::render('exceptions/index', [
            'filters' => [
                'status' => $filter, 'severity' => $data['severity'] ?? '', 'category' => $data['category'] ?? '', 'resource' => $data['resource'] ?? '',
                'mine' => (bool) ($data['mine'] ?? false), 'q' => $data['q'] ?? '',
            ],
            'labels' => self::issueLabels(),
            'counts' => $counts,
            'openBySeverity' => collect(LogException::SEVERITIES)->mapWithKeys(fn ($s) => [$s => (int) ($openBySeverity[$s] ?? 0)]),
            'exceptions' => $query->paginate(25)->withQueryString()->through(fn (LogException $e) => self::exceptionRow($e, $now)),
            'canReport' => Gate::any(['logbook.entries.create', 'logbook.entries.review', Tasks::MANAGE]),
            'options' => [
                'logbooks' => self::filterOptions()['logbooks'],
                'resources' => array_values(LogResource::query()->where('active', true)->orderBy('code')->get(['id', 'code', 'name'])
                    ->map(fn (LogResource $r) => ['value' => $r->id, 'label' => $r->label()])->all()),
            ],
        ]);
    }

    public function show(string $exception): Response
    {
        $exception = Exceptions::find($exception);
        $exception->load(['logbook:id,name', 'sheet:id,name,code', 'assignee:id,name', 'raiser:id,name', 'resource', 'files']);
        $member = Member::current();
        $manages = Exceptions::manages($exception, $member);
        $entry = $exception->log_entry_id !== null ? Access::entries()->with('sheet:id,name,code')->find($exception->log_entry_id) : null;
        $mine = $exception->assignee_id === $member->id;
        $works = Exceptions::works($exception, $member);
        $duplicateOf = $exception->duplicate_of_id !== null ? LogException::query()->find($exception->duplicate_of_id, ['id', 'reference', 'title']) : null;

        return Inertia::render('exceptions/show', [
            'exception' => [
                ...self::exceptionRow($exception),
                'description' => $exception->description,
                'field' => $exception->field_label,
                'recordedValue' => $exception->recorded_value,
                'expected' => $exception->expected,
                'resource' => $exception->resource?->label(),
                'raisedBy' => $exception->raised_by !== null ? Tasks::name($exception->raised_by) : 'Logbook',
                'resolutionNotes' => $exception->resolution_notes,
                'resolvedBy' => $exception->resolved_by !== null ? Tasks::name($exception->resolved_by) : null,
                'closedAt' => self::moment($exception->closed_at),
                'closedBy' => $exception->closed_by !== null ? Tasks::name($exception->closed_by) : null,
                'entry' => $entry !== null ? ['id' => $entry->id, 'reference' => $entry->reference, 'sheet' => $entry->sheet->name] : null,
                'files' => $exception->files->map(fn (WorkFile $f) => WorkFiles::row($f))->values()->all(),
                'resourceId' => $exception->resource_id,
                'impact' => $exception->impact,
                'restriction' => $exception->restriction,
                'isRestricting' => $exception->restricts(),
                'clearedAt' => self::moment($exception->cleared_at),
                'clearedBy' => $exception->cleared_by !== null ? Tasks::name($exception->cleared_by) : null,
                'clearanceNote' => $exception->clearance_note,
                'deferredUntil' => $exception->deferred_until?->toDateString(),
                'duplicateOf' => $duplicateOf !== null ? ['id' => $duplicateOf->id, 'reference' => $duplicateOf->reference, 'title' => $duplicateOf->title] : null,
                // Brief §45 D: later entries that reported the same problem, as far as the reader reaches.
                'reportedAgain' => ExceptionEntry::query()->where('exception_id', $exception->id)
                    ->whereIn('log_entry_id', Access::entries()->select('log_entries.id'))
                    ->with('entry:id,reference,occurred_at,log_sheet_id', 'entry.sheet:id,name')->orderBy('created_at')->limit(50)->get()
                    ->map(fn (ExceptionEntry $l) => ['id' => $l->entry->id, 'reference' => $l->entry->reference, 'sheet' => $l->entry->sheet->name,
                        'recorded' => $l->recorded_value, 'at' => self::moment($l->created_at)])->values()->all(),
            ],
            'labels' => self::issueLabels(),
            'duplicateOptions' => $manages && $exception->isOpen()
                ? Exceptions::visible()->whereKeyNot($exception->id)->where('status', '!=', 'duplicate')
                    ->when($exception->resource_id !== null, fn (Builder $q) => $q->where('resource_id', $exception->resource_id))
                    ->latest('created_at')->limit(50)->get(['id', 'reference', 'title'])
                    ->map(fn (LogException $e) => ['value' => $e->id, 'label' => "{$e->reference} · {$e->title}"])->values()
                : [],
            'maintenance' => MaintenanceWork::visible()->whereIn('id', MaintenanceIssue::query()->where('exception_id', $exception->id)->select('maintenance_id'))
                ->orderBy('created_at')->get(['id', 'reference', 'title', 'status'])
                ->map(fn (Maintenance $m) => ['id' => $m->id, 'reference' => $m->reference, 'title' => $m->title, 'status' => Maintenance::STATUSES[$m->status]])->values(),
            'tasks' => Tasks::visible()->where('exception_id', $exception->id)->with(['assignee:id,name', 'creator:id,name', 'logbook:id,name', 'sheet:id,name,code', 'resource:id,code,name'])
                ->orderBy('created_at')->get()->map(fn (Task $t) => self::taskRow($t))->values(),
            'history' => self::history('exception', $exception->id),
            'can' => [
                'manage' => $manages,
                'assign' => $manages && $exception->isOpen(),
                'work' => ($mine || $works) && $exception->isOpen(),
                'start' => ($mine || $works) && (($exception->status === 'open' && $exception->assignee_id !== null) || in_array($exception->status, ['awaiting_parts', 'deferred'], true)),
                'awaitParts' => ($mine || $works) && in_array($exception->status, ['open', 'in_progress'], true),
                'defer' => $manages && $exception->isOpen() && ! ($exception->restricts() && $exception->restriction === 'out_of_service'),
                'duplicate' => $manages && $exception->isOpen(),
                'clear' => $exception->restricts() && in_array($exception->status, ['resolved', 'closed'], true) && Exceptions::clears($exception, $member)
                    && ! ($exception->restriction === 'out_of_service' && $exception->resolved_by === $member->id),
                'requestMaintenance' => $exception->resource_id !== null && $exception->isOpen() && MaintenanceWork::requests($member),
                'close' => $manages && $exception->status === 'resolved' && $exception->resolved_by !== $member->id && ! $exception->restricts(),
                'reopen' => $manages && ! $exception->isOpen(),
                'task' => $manages && $exception->isOpen(),
            ],
            'members' => $manages ? WorkspaceMember::options() : [],
            'taskOptions' => $manages ? TaskController::options() : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Gate::any(['logbook.entries.create', 'logbook.entries.review', Tasks::MANAGE]), 403);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'severity' => ['required', Rule::in(LogException::SEVERITIES)],
            'log_entry_id' => ['nullable', 'uuid'],
            'logbook_id' => ['nullable', 'uuid'],
            'resource_id' => ['nullable', 'uuid'],
            'field' => ['nullable', 'string', 'max:64'],
            'assignee_id' => ['nullable', 'uuid'],
            'due_at' => ['nullable', 'date'],
            'category' => ['nullable', Rule::in(array_keys(LogException::CATEGORIES))],
            'impact' => ['nullable', Rule::in(array_keys(LogException::IMPACTS))],
            'restriction' => ['nullable', Rule::in(array_keys(LogException::RESTRICTIONS))],
        ]);
        $exception = Exceptions::report($data, $this->user());

        return to_route('exceptions.show', $exception->id)->with('success', "{$exception->reference} reported.");
    }

    public function assign(Request $request, string $exception): RedirectResponse
    {
        $exception = $this->managed($exception);
        $data = $request->validate(['assignee_id' => ['required', 'uuid'], 'due_at' => ['nullable', 'date']]);
        $exception = Exceptions::assign($exception, $data['assignee_id'], $data['due_at'] ?? null, $this->user(), $this->revision($request));

        return back()->with('success', "{$exception->reference} assigned.");
    }

    public function start(Request $request, string $exception): RedirectResponse
    {
        $exception = Exceptions::start(Exceptions::find($exception), $this->user(), $this->revision($request));

        return back()->with('success', "{$exception->reference} in progress.");
    }

    public function resolve(Request $request, string $exception): RedirectResponse
    {
        $data = $request->validate(['resolution_notes' => ['required', 'string', 'max:5000']]);
        $exception = Exceptions::resolve(Exceptions::find($exception), $this->user(), $data['resolution_notes'], $this->revision($request));

        return back()->with('success', "{$exception->reference} resolved.");
    }

    public function close(Request $request, string $exception): RedirectResponse
    {
        $exception = Exceptions::close($this->managed($exception), $this->user(), $this->revision($request));

        return back()->with('success', "{$exception->reference} closed.");
    }

    public function reopen(Request $request, string $exception): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $exception = Exceptions::reopen($this->managed($exception), $this->user(), $data['reason'], $this->revision($request));

        return back()->with('success', "{$exception->reference} reopened.");
    }

    public function awaitParts(Request $request, string $exception): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        $exception = Exceptions::awaitParts(Exceptions::find($exception), $this->user(), $data['reason'] ?? null, $this->revision($request));

        return back()->with('success', "{$exception->reference} is waiting for parts.");
    }

    public function defer(Request $request, string $exception): RedirectResponse
    {
        $data = $request->validate(['deferred_until' => ['required', 'date'], 'reason' => ['required', 'string', 'max:2000']]);
        $exception = Exceptions::defer($this->managed($exception), $this->user(), $data['deferred_until'], $data['reason'], $this->revision($request));

        return back()->with('success', "{$exception->reference} deferred.");
    }

    public function duplicate(Request $request, string $exception): RedirectResponse
    {
        $data = $request->validate(['duplicate_of_id' => ['required', 'uuid']]);
        $exception = Exceptions::markDuplicate($this->managed($exception), $data['duplicate_of_id'], $this->user(), $this->revision($request));

        return back()->with('success', "{$exception->reference} marked as a duplicate.");
    }

    public function clear(Request $request, string $exception): RedirectResponse
    {
        $exception = Exceptions::find($exception);
        abort_unless(Exceptions::clears($exception), 403, 'Only issue resolvers and asset managers clear an asset for use.');
        // The page's reason box sends `reason`.
        if (! $request->filled('clearance_note') && $request->filled('reason')) {
            $request->merge(['clearance_note' => $request->input('reason')]);
        }
        $data = $request->validate(['clearance_note' => ['required', 'string', 'max:2000']]);
        $exception = Exceptions::clear($exception, $this->user(), $data['clearance_note'], $this->revision($request));

        return back()->with('success', "Asset cleared for use ({$exception->reference}).");
    }

    /** @return array{categories: array<string, string>, impacts: array<string, string>, restrictions: array<string, string>, statuses: array<string, string>} */
    public static function issueLabels(): array
    {
        return ['categories' => LogException::CATEGORIES, 'impacts' => LogException::IMPACTS, 'restrictions' => LogException::RESTRICTIONS, 'statuses' => Exceptions::STATUS_LABELS];
    }

    public function upload(Request $request, string $exception): RedirectResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:'.Attachments::MAX_KILOBYTES, 'mimes:'.Attachments::MIMES]]);
        WorkFiles::add(Exceptions::find($exception), 'evidence', $data['file'], $this->user());

        return back()->with('success', 'File added.');
    }

    public function removeFile(string $file): RedirectResponse
    {
        $file = WorkFile::query()->whereNotNull('exception_id')->findOrFail($file);
        Exceptions::find((string) $file->exception_id);
        WorkFiles::remove($file, $this->user());

        return back()->with('success', 'File removed.');
    }

    private function managed(string $id): LogException
    {
        $exception = Exceptions::find($id);
        abort_unless(Exceptions::manages($exception), 403, 'You do not follow up this exception.');

        return $exception;
    }

    private function revision(Request $request): ?int
    {
        $revision = $request->input('revision');

        return is_numeric($revision) ? (int) $revision : null;
    }
}
