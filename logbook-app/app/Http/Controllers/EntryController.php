<?php

namespace App\Http\Controllers;

use App\Logbook\Access;
use App\Logbook\Assignments;
use App\Logbook\Attachments;
use App\Logbook\Calculations;
use App\Logbook\Dispatches;
use App\Logbook\Entries;
use App\Logbook\EntryContexts;
use App\Logbook\Fields;
use App\Logbook\Models\Attachment;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Dispatch;
use App\Logbook\Models\Entry;
use App\Logbook\Models\EntryCorrection;
use App\Logbook\Models\EntryReview;
use App\Logbook\Models\EntryRevision;
use App\Logbook\Models\FuelRate;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\LogSheetVersion;
use App\Logbook\Models\ScheduleOccurrence;
use App\Logbook\Models\SessionEvent;
use App\Logbook\Recording;
use App\Logbook\Reports;
use App\Logbook\Schedules;
use App\Logbook\Sessions;
use App\Logbook\SheetAssets;
use App\Logbook\Shifts;
use App\Logbook\Stops;
use App\Logbook\Tasks;
use App\Logbook\Tracks;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EntryController extends Controller
{
    /**
     * Entries: the member's own by default ("My entries"), or everything
     * they may read, with filters and keyword search.
     */
    public function index(Request $request): Response
    {
        $filters = $request->validate(Reports::rules());
        $scope = $request->input('scope') === 'all' ? 'all' : 'mine';
        $query = Reports::query([...$filters, 'mine' => $scope === 'mine'], includeDrafts: $scope === 'mine');

        $page = $query->with(['logbook:id,name', 'sheet:id,name,code', 'creator:id,name', 'version:id,fields'])
            ->orderByRaw("case status when 'returned' then 0 when 'draft' then 1 else 2 end")
            ->latest('occurred_at')->paginate(25)->withQueryString();

        return Inertia::render('entries/index', [
            'scope' => $scope,
            'filters' => $filters,
            'entries' => $page->through(fn (Entry $e) => self::entryRow($e)),
            'options' => self::filterOptions(),
            'writableSheets' => self::writableSheets(),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $sheetId = $request->string('sheet')->toString();
        // ADR-0037 A12: started from a check-out, booking, rental item or trip ("checkout:<id>").
        [$contextType, $contextId] = array_pad(explode(':', $request->string('context')->toString(), 2), 2, '');
        $context = $contextType !== '' ? EntryContexts::resolve($contextType, $contextId, $this->user()) : null;
        if (! Str::isUuid($sheetId)) {
            $sheets = self::writableSheets();
            if ($context !== null) {
                $resource = LogResource::query()->findOrFail($context['resource_id']);
                $sheets = array_values(array_filter($sheets, fn (array $s) => ($found = LogSheet::query()->find($s['id'])) !== null
                    && SheetAssets::refusal($found, $resource) === null
                    && (($linked = SheetAssets::linkedIds($found->id)) === [] || in_array($resource->id, $linked, true))));
                if (count($sheets) === 1) {
                    return to_route('entries.create', ['sheet' => $sheets[0]['id'], 'context' => "{$context['type']}:{$context['id']}"]);
                }
            }

            return Inertia::render('entries/pick', ['sheets' => $sheets, 'context' => $context === null ? null : ['key' => "{$context['type']}:{$context['id']}", 'label' => $context['label']]]);
        }
        $sheet = Access::writableSheets()->findOrFail($sheetId);
        $version = $sheet->publishedVersion;
        abort_if($version === null, 404);
        // ADR-0032: started from a planned trip, the driver's own and still open.
        $dispatchId = $request->string('dispatch')->toString();
        $dispatch = Str::isUuid($dispatchId)
            ? Dispatch::query()->with('resource:id,code,name')->whereKey($dispatchId)->where('log_sheet_id', $sheet->id)
                ->where('user_id', $this->user()->id)->whereIn('status', ['planned'])->first()
            : null;
        // Opened from a reminder: the expected entry this one is for.
        $occurrenceId = $request->string('occurrence')->toString();
        $occurrence = Str::isUuid($occurrenceId)
            ? Schedules::visible()->whereKey($occurrenceId)->where('log_sheet_id', $sheet->id)->first()
            : null;
        $scheduled = Recording::mode($sheet, $version) === 'scheduled';

        return Inertia::render('entries/form', [
            // ADR-0030 §4.3: on a scheduled sheet the author says which reading this is, or that it is an extra one.
            'scheduled' => $scheduled,
            'readings' => $scheduled ? self::openReadings($sheet, $this->user()->id) : [],
            ...self::shiftProps($sheet->logbook_id, Recording::settings($version)['shifts'] ?? 'off', null, $this->user()->id),
            ...self::activityProps($sheet, $version, null, $request->string('activity')->toString()),
            'sheet' => $this->sheetData($sheet),
            'fields' => self::formFields($version, $this->user()->id),
            'version' => $version->version,
            'entry' => null,
            // ADR-0031: a reading expected for one asset opens with that asset chosen.
            'values' => (object) [
                ...Fields::defaults($version->fields),
                ...($occurrence?->resource_id !== null && ($subject = Recording::subjectField($version)) !== null ? [$subject => $occurrence->resource_id] : []),
                ...($dispatch !== null && ($subject = Recording::subjectField($version)) !== null ? [$subject => $dispatch->log_resource_id] : []),
                ...($context !== null ? EntryContexts::prefill($version, $context) : []),
            ],
            'context' => $context === null ? null : ['type' => $context['type'], 'id' => $context['id'], 'label' => $context['label']],
            'referenceOptions' => (object) EntryContexts::options($version->fields),
            'dispatch' => $dispatch === null ? null : Dispatches::row($dispatch),
            'occurredAt' => now(Workspace::current()->timezone ?? 'UTC')->format('Y-m-d\TH:i'),
            // One key per opened form: a double click or a resent request makes one entry.
            'idempotencyKey' => (string) Str::uuid7(),
            'members' => WorkspaceMember::options(),
            'resources' => self::resourceOptions(),
            'files' => (object) [],
            // GPS (ADR-0028): what this version takes; the browser asks before giving a location.
            'locationSettings' => Tracks::settings($version),
            'location' => null,
            'occurrence' => $occurrence === null ? null : [
                'id' => $occurrence->id,
                'dueAt' => $occurrence->due_at->toIso8601String(),
                'closesAt' => $occurrence->closes_at->toIso8601String(),
                'status' => $occurrence->status,
                'taken' => $occurrence->log_entry_id !== null,
            ],
        ]);
    }

    /**
     * The activity part of the form (ADR-0030 §4.4, §4.7): the mode, what
     * is measured, the rates for a live estimate (the server works it out
     * again at submission), the start and end, and the activity it belongs to.
     *
     * @return array<string, mixed>
     */
    private static function activityProps(LogSheet $sheet, LogSheetVersion $version, ?Entry $entry, ?string $parentId): array
    {
        $tz = Workspace::current()->timezone ?? 'UTC';
        $activity = Recording::activity($version);
        $parentId = ($entry !== null ? $entry->activity_entry_id : null) ?? (Str::isUuid((string) $parentId) ? $parentId : null);
        $parent = $parentId !== null ? Access::entries()->whereKey($parentId)->where('logbook_id', $sheet->logbook_id)->with('sheet:id,code,name')->first() : null;

        return [
            'recordingMode' => Recording::mode($sheet, $version),
            'activity' => $activity,
            'fuelRates' => $activity === null ? (object) [] : (object) FuelRate::query()->orderBy('effective_from')->orderBy('created_at')->get()
                ->groupBy('log_resource_id')->map(fn ($rows) => $rows->map(fn (FuelRate $f) => Calculations::rateSnapshot($f) + ['method' => $f->method])->values())->all(),
            'activityEndedAt' => $entry?->activity_ended_at?->setTimezone($tz)->format('Y-m-d\TH:i'),
            'activityEntry' => $parent === null ? null : ['id' => $parent->id, 'label' => ($parent->reference ?? 'Draft').' · '.$parent->sheet->name],
            // ADR-0032 §5: the trip's stops, as the form edits them.
            'stopsSetting' => Stops::setting($version),
            'stops' => Stops::forForm($entry?->stops),
        ];
    }

    /**
     * The shift choice on the form (ADR-0030 §4.5): the setting, the
     * logbook's shifts, and the current choice.
     *
     * @return array{shiftSetting: string, shifts: list<array<string, mixed>>, shiftId: string|null}
     */
    private static function shiftProps(string $logbookId, string $setting, ?string $current, string $me): array
    {
        $options = $setting === 'off' ? [] : Shifts::options($logbookId);

        return [
            'shiftSetting' => $setting,
            // Whether the person is linked to it: a suggestion when the time fits no shift.
            'shifts' => array_map(fn (array $o) => [...array_diff_key($o, ['members' => 1]), 'mine' => in_array($me, $o['members'], true)], $options),
            'shiftId' => $current,
        ];
    }

    /**
     * Readings of this sheet the person may still write for: not yet
     * answered, theirs or anyone's, opened and not closed long ago.
     *
     * @return list<array{id: string, opensAt: string, dueAt: string, closesAt: string, status: string}>
     */
    private static function openReadings(LogSheet $sheet, string $userId): array
    {
        $now = now();

        return array_values(Schedules::visible()->where('log_sheet_id', $sheet->id)
            ->whereIn('status', ['open', 'missed'])->whereNull('log_entry_id')
            ->where(fn ($q) => $q->whereNull('responsible_id')->orWhere('responsible_id', $userId))
            ->where('opens_at', '<=', $now->copy()->addHours(2))
            ->where('closes_at', '>=', $now->copy()->subDay())
            ->orderBy('due_at')->limit(12)->get()
            ->map(fn (ScheduleOccurrence $o) => [
                'id' => $o->id, 'opensAt' => $o->opens_at->toIso8601String(), 'dueAt' => $o->due_at->toIso8601String(),
                'closesAt' => $o->closes_at->toIso8601String(), 'status' => $o->status,
            ])->all());
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sheet_id' => ['required', 'uuid'],
            'occurred_at' => ['required', 'date'],
            'values' => ['present', 'array'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'submit' => ['boolean'],
            'schedule_occurrence_id' => ['nullable', 'uuid'],
            // ADR-0030: the form always says, for a reading or an extra one.
            'schedule_link' => ['nullable', Rule::in(['named', 'extra'])],
            'shift_id' => ['nullable', 'uuid'],
            'activity_started_at' => ['nullable', 'date'],
            'activity_ended_at' => ['nullable', 'date'],
            'activity_entry_id' => ['nullable', 'uuid'],
            'dispatch_id' => ['nullable', 'uuid'],
            'context_type' => ['nullable', 'string', Rule::in(EntryContexts::TYPES)],
            'context_id' => ['nullable', 'required_with:context_type', 'uuid'],
            'stops' => ['nullable', 'array'],
            'location' => ['nullable', 'array'],
            'location.lat' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.lng' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.accuracy_m' => ['nullable', 'numeric', 'min:0'],
            'location.captured_at' => ['required_with:location', 'date'],
        ]);
        $sheet = Access::writableSheets()->whereKey((string) $data['sheet_id'])->firstOrFail();
        $entry = Entries::create($sheet, $this->user(), $data['values'], $this->occurredAt($data['occurred_at']), $data['idempotency_key'] ?? null, (bool) ($data['submit'] ?? false), occurrenceId: $data['schedule_occurrence_id'] ?? null, place: ['location' => $data['location'] ?? null, 'source' => 'browser'], scheduleLink: $data['schedule_link'] ?? null, more: ['shift_id' => $data['shift_id'] ?? null, 'dispatch_id' => $data['dispatch_id'] ?? null, 'context_type' => $data['context_type'] ?? null, 'context_id' => $data['context_id'] ?? null, ...$this->activityMore($request, $data)]);

        return $entry->status === 'draft'
            ? to_route('entries.edit', $entry->id)->with('success', 'Draft saved. Add files or finish it later.')
            : to_route('entries.show', $entry->id)->with('success', self::submittedMessage($entry));
    }

    public function show(string $entry): Response
    {
        $entry = Access::entry($entry);
        $entry->load(['logbook:id,name', 'sheet', 'version', 'creator:id,name', 'reviewer:id,name']);
        $files = $entry->attachments()->get();
        $me = $this->user();

        $revisions = $entry->revisions()->with(['version', 'submitter:id,name'])->get();
        $previous = null;
        $revisionRows = [];
        foreach ($revisions->reverse() as $revision) {
            /** @var EntryRevision $revision */
            // Fields whose answer differs from the previous submission.
            $changed = [];
            if ($previous !== null) {
                foreach (array_unique([...array_keys($revision->values), ...array_keys($previous->values)]) as $name) {
                    if (($revision->values[$name] ?? null) !== ($previous->values[$name] ?? null)) {
                        $changed[] = $name;
                    }
                }
            }
            $revisionRows[] = [
                'revision' => $revision->revision,
                'version' => $revision->version->version,
                'submittedAt' => self::time($revision->submitted_at),
                'submittedBy' => $revision->submitter->name,
                'occurredAt' => self::time($revision->occurred_at),
                'answers' => self::answers($revision->version->fields, $revision->values, $files),
                'changed' => $changed,
            ];
            $previous = $revision;
        }

        $canReview = $entry->status === 'submitted' && ! in_array($me->id, Sessions::hands($entry), true)
            && Gate::allows('logbook.entries.review') && Access::reachesSheet($entry->sheet, 'review');

        return Inertia::render('entries/show', [
            // ADR-0032 §5: the points the trip stopped at, with the distance of each leg.
            'stops' => Stops::display($entry->stops, ($a = Recording::activity($entry->version)) !== null && $a['measure'] === 'odometer' && is_numeric($entry->values[$a['start_field']] ?? null) ? (float) $entry->values[$a['start_field']] : null),
            // ADR-0037 A12: the record it was started from.
            'context' => EntryContexts::present($entry),
            // ADR-0032: the planned trip it records.
            'dispatch' => $entry->dispatch_id === null ? null
                : (($d = Dispatch::query()->with(['resource:id,code,name', 'sheet:id,name,code'])->find($entry->dispatch_id)) !== null ? Dispatches::row($d) : null),
            'entry' => [
                ...self::entryRow($entry),
                'version' => $entry->version->version,
                'latestVersion' => $entry->sheet->publishedVersion?->version,
                'revision' => $entry->revision,
                'reviewedAt' => self::time($entry->reviewed_at),
                'reviewer' => $entry->reviewer?->name,
                'isMine' => $entry->created_by === $me->id,
                // ADR-0037 A10: the session's events, state and handover.
                'session' => Sessions::present($entry, $me),
                'heldBy' => $entry->held_by !== null ? Tasks::name($entry->held_by) : null,
                'answers' => self::answers($entry->version->fields, $entry->values, $files),
                'location' => $entry->location,
                'shift' => $entry->shift?->label(),
                // ADR-0030: the activity, what it belongs to, and the calculation it was recorded with.
                'activityStartedAt' => self::time($entry->activity_started_at),
                'activityEndedAt' => self::time($entry->activity_ended_at),
                'activityEntry' => ($parent = $entry->activity_entry_id !== null ? Access::entries()->with('sheet:id,name')->find($entry->activity_entry_id) : null) === null
                    ? null : ['id' => $parent->id, 'label' => ($parent->reference ?? 'Draft').' · '.$parent->sheet->name],
                'related' => Access::entries()->where('activity_entry_id', $entry->id)->with('sheet:id,name')->orderBy('occurred_at')->limit(50)->get()
                    ->map(fn (Entry $e) => ['id' => $e->id, 'label' => ($e->reference ?? 'Draft').' · '.$e->sheet->name, 'occurredAt' => self::time($e->occurred_at), 'status' => $e->status])->values(),
                'calculation' => self::calculationRow($entry->calculation),
                // Brief §45 D: the asset's day as it stood when the report was sent.
                'day' => is_array($entry->calculation['day'] ?? null) ? $entry->calculation['day'] : null,
                // The route it was written on, when the viewer may see that route.
                'track' => $entry->log_track_id !== null && Tracks::visible()->whereKey($entry->log_track_id)->exists() ? $entry->log_track_id : null,
            ],
            'revisions' => array_reverse($revisionRows),
            'reviews' => $entry->reviews()->get()->map(fn (EntryReview $r) => [
                'id' => $r->id, 'revision' => $r->revision, 'decision' => $r->decision, 'comment' => $r->comment,
                'reviewer' => $r->reviewer_name, 'decidedAt' => self::time($r->decided_at),
            ]),
            'history' => AuditEvent::query()->where('subject_type', 'entry')->where('subject_id', $entry->id)->orderBy('created_at')->get()
                ->map(fn (AuditEvent $e) => ['id' => $e->id, 'action' => $e->action, 'user' => $e->user_name, 'details' => $e->details, 'at' => self::time($e->created_at)]),
            // ADR-0037 A11: corrections asked for, oldest first.
            'corrections' => EntryCorrection::query()->where('log_entry_id', $entry->id)->orderBy('requested_at')->get()->map(fn (EntryCorrection $c) => [
                'id' => $c->id, 'revision' => $c->revision, 'reason' => $c->reason, 'by' => $c->requested_by_name,
                'at' => self::time($c->requested_at), 'correctedRevision' => $c->corrected_revision,
            ])->values(),
            'receivers' => Sessions::isOpen($entry) && Sessions::holder($entry) === $me->id ? Sessions::receivers($entry) : [],
            'can' => [
                'edit' => $entry->editable() && Sessions::holder($entry) === $me->id && Sessions::pending($entry) === null,
                'discard' => $entry->status === 'draft' && $entry->revision === 0 && $entry->created_by === $me->id && $entry->held_by === null && Sessions::pending($entry) === null,
                'review' => $canReview,
                'requestCorrection' => in_array($entry->status, ['reviewed', 'finalized'], true)
                    && (Sessions::holder($entry) === $me->id || Access::managesLogbook($entry->logbook)),
            ],
        ]);
    }

    /** ADR-0037 A11: a correction of a reviewed or finalized entry, with the reason. */
    public function requestCorrection(Request $request, string $entry): RedirectResponse
    {
        $entry = Access::entry($entry);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $entry = Entries::requestCorrection($entry, $this->user(), $data['reason']);

        return Sessions::holder($entry) === $this->user()->id
            ? redirect()->to(self::entryEditUrl($entry))->with('success', 'Correct the entry and submit it again: it will be reviewed again.')
            : back()->with('success', 'Sent back to '.Tasks::name(Sessions::holder($entry)).' for correction.');
    }

    private static function entryEditUrl(Entry $entry): string
    {
        return route('entries.edit', ['entry' => $entry->id], false);
    }

    /** ADR-0037 A10: pause, resume, a reading, a note or a handover on an open session. */
    public function sessionEvent(Request $request, string $entry): RedirectResponse
    {
        $entry = Access::entry($entry);
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(Sessions::TYPES)],
            'note' => ['nullable', 'string', 'max:500'],
            'field' => ['nullable', 'string', 'max:64'],
            'value' => ['nullable', 'string', 'max:40'],
            'to_user_id' => ['nullable', 'uuid'],
        ]);
        $event = Sessions::record($entry, $this->user(), $data);

        return back()->with('success', $event->type === 'handover' ? 'Handover sent. It moves when they accept it.' : Sessions::LABELS[$event->type].' recorded.');
    }

    /** ADR-0037 A10: accept, decline or withdraw a handover. */
    public function answerHandover(Request $request, string $event): RedirectResponse
    {
        $data = $request->validate(['answer' => ['required', Rule::in(['accepted', 'declined', 'cancelled'])]]);
        $handover = SessionEvent::query()->whereKey($event)->where('type', 'handover')->firstOrFail();
        Access::entry($handover->log_entry_id);
        Sessions::answer($handover, $this->user(), $data['answer']);

        return back()->with('success', match ($data['answer']) {
            'accepted' => 'The session is yours now.',
            'declined' => 'Handover declined.',
            default => 'Handover withdrawn.',
        });
    }

    public function edit(string $entry): Response
    {
        $entry = Access::entry($entry);
        abort_unless(Sessions::holder($entry) === $this->user()->id, 403, 'Only the author changes an entry.');
        abort_unless($entry->editable(), 409, 'This entry can no longer be changed.');
        $files = $entry->attachments()->whereNull('removed_at')->get();
        $lastReturn = $entry->status === 'returned' ? $entry->reviews()->where('decision', 'returned')->first() : null;
        // ADR-0037 A11: sent back by a correction request rather than a review.
        $correction = $entry->status === 'returned' ? Entries::openCorrection($entry) : null;
        if ($correction !== null && ($lastReturn === null || $correction->requested_at->greaterThan($lastReturn->decided_at))) {
            $lastReturn = new EntryReview(['comment' => 'Correction: '.$correction->reason, 'reviewer_name' => $correction->requested_by_name]);
        }

        return Inertia::render('entries/form', [
            'sheet' => $this->sheetData($entry->sheet),
            'fields' => self::formFields($entry->version, $this->user()->id, Assignments::localDay($entry->activity_started_at ?? $entry->occurred_at)),
            'referenceOptions' => (object) EntryContexts::options($entry->version->fields),
            'context' => EntryContexts::present($entry),
            'version' => $entry->version->version,
            'entry' => [
                'id' => $entry->id, 'reference' => $entry->reference, 'status' => $entry->status, 'revision' => $entry->revision,
                'returnComment' => $lastReturn?->comment, 'returnedBy' => $lastReturn?->reviewer_name,
            ],
            'values' => (object) $entry->values,
            'occurredAt' => $entry->occurred_at->setTimezone(Workspace::current()->timezone ?? 'UTC')->format('Y-m-d\TH:i'),
            'idempotencyKey' => null,
            'locationSettings' => Tracks::settings($entry->version),
            'location' => $entry->location,
            ...self::shiftProps($entry->logbook_id, Shifts::setting($entry), $entry->shift_id, $this->user()->id),
            ...self::activityProps($entry->sheet, $entry->version, $entry, null),
            'members' => WorkspaceMember::options(),
            'resources' => self::resourceOptions(),
            'files' => (object) $files->groupBy('field')->map(fn ($group) => $group->map(fn (Attachment $a) => [
                'id' => $a->id, 'name' => $a->name, 'size' => $a->size, 'mime' => $a->mime, 'removed' => false,
            ])->values())->all(),
        ]);
    }

    public function update(Request $request, string $entry): RedirectResponse
    {
        $entry = Access::entry($entry);
        $data = $request->validate([
            'occurred_at' => ['required', 'date'],
            'values' => ['present', 'array'],
            'submit' => ['boolean'],
            'shift_id' => ['nullable', 'uuid'],
            'activity_started_at' => ['nullable', 'date'],
            'activity_ended_at' => ['nullable', 'date'],
            'activity_entry_id' => ['nullable', 'uuid'],
            'stops' => ['nullable', 'array'],
            'location' => ['nullable', 'array'],
            'location.lat' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.lng' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.accuracy_m' => ['nullable', 'numeric', 'min:0'],
            'location.captured_at' => ['required_with:location', 'date'],
        ]);
        // Sent only when the form shows location: otherwise the entry keeps what it has.
        $place = $request->has('location') ? ['location' => $data['location'] ?? null, 'track_id' => $entry->log_track_id, 'source' => $entry->location['source'] ?? 'browser'] : null;
        $entry = Entries::update($entry, $this->user(), $data['values'], $this->occurredAt($data['occurred_at']), $place, [...($request->has('shift_id') ? ['shift_id' => $data['shift_id'] ?? null] : []), ...$this->activityMore($request, $data)]);

        if ($data['submit'] ?? false) {
            $entry = Entries::submit($entry, $this->user());

            return to_route('entries.show', $entry->id)->with('success', self::submittedMessage($entry));
        }

        return back()->with('success', 'Draft saved.');
    }

    public function submit(string $entry): RedirectResponse
    {
        $entry = Entries::submit(Access::entry($entry), $this->user());

        return to_route('entries.show', $entry->id)->with('success', self::submittedMessage($entry));
    }

    public function destroy(string $entry): RedirectResponse
    {
        Entries::discard(Access::entry($entry), $this->user());

        return to_route('entries.index')->with('success', 'Draft discarded.');
    }

    public function attach(Request $request, string $entry): RedirectResponse
    {
        $entry = Access::entry($entry);
        $data = $request->validate([
            'field' => ['required', 'string', 'max:64'],
            'file' => ['required', 'file', 'max:'.Attachments::MAX_KILOBYTES, 'mimes:'.Attachments::MIMES],
        ]);
        Attachments::add($entry, $data['field'], $data['file'], $this->user());

        return back()->with('success', 'File attached.');
    }

    public function detach(string $attachment): RedirectResponse
    {
        $attachment = Attachment::query()->findOrFail($attachment);
        Access::entry($attachment->log_entry_id);
        Attachments::remove($attachment, $this->user());

        return back()->with('success', 'File removed.');
    }

    /** A file, to someone who can read its entry (404 otherwise); never a public URL. */
    public function download(Request $request, string $attachment): StreamedResponse
    {
        $attachment = Attachment::query()->findOrFail($attachment);
        Access::entry($attachment->log_entry_id);
        abort_unless(Storage::disk(Attachments::DISK)->exists($attachment->path), 404);

        $inline = $request->boolean('inline') && in_array($attachment->mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true);
        $headers = ['Content-Type' => $attachment->mime ?? 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];

        return $inline
            ? Storage::disk(Attachments::DISK)->response($attachment->path, $attachment->name, $headers)
            : Storage::disk(Attachments::DISK)->download($attachment->path, $attachment->name, $headers);
    }

    /** One entry, its answers, revisions and reviews, as a PDF. */
    public function pdf(string $entry): HttpResponse
    {
        $entry = Access::entry($entry);
        abort_if($entry->status === 'draft', 404);
        $entry->load(['logbook:id,name', 'sheet', 'version', 'creator:id,name']);
        $files = $entry->attachments()->get();

        return Pdf::loadView('logbook.entry-pdf', [
            'organization' => Workspace::current()?->display_name,
            'entry' => $entry,
            'answers' => self::answers($entry->version->fields, $entry->values, $files),
            'reviews' => $entry->reviews()->get(),
            'timezone' => Workspace::current()->timezone ?? 'UTC',
            'printedBy' => $this->user()->name,
        ])->download(Str::slug(($entry->reference ?? 'entry').' '.$entry->sheet->name).'.pdf');
    }

    /**
     * @return array<string, mixed>
     */
    private function sheetData(LogSheet $sheet): array
    {
        return [
            'id' => $sheet->id, 'name' => $sheet->name, 'code' => $sheet->code, 'instructions' => $sheet->instructions,
            'reviewRequired' => $sheet->review_required, 'logbook' => ['id' => $sheet->logbook_id, 'name' => $sheet->logbook->name],
        ];
    }

    /**
     * The activity fields the form sent (ADR-0030 §4.4), times in UTC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private function activityMore(Request $request, array $data): array
    {
        $out = [];
        foreach (['activity_started_at', 'activity_ended_at'] as $key) {
            if ($request->has($key)) {
                $out[$key] = ($data[$key] ?? null) ? $this->occurredAt($data[$key]) : null;
            }
        }
        if ($request->has('activity_entry_id')) {
            $out['activity_entry_id'] = $data['activity_entry_id'] ?? null;
        }
        // ADR-0032 §5: the form sends workspace-local times.
        if ($request->has('stops')) {
            $out['stops'] = Stops::input($request->input('stops'), localTimes: true);
        }

        return $out;
    }

    /** A local date-time from the form, in the workspace time zone. */
    private function occurredAt(string $value): string
    {
        return CarbonImmutable::parse($value, Workspace::current()->timezone ?? 'UTC')->utc()->toIso8601String();
    }

    private static function submittedMessage(Entry $entry): string
    {
        return $entry->status === 'finalized'
            ? "Entry {$entry->reference} recorded. This sheet has no review step."
            : "Entry {$entry->reference} submitted for review.";
    }
}
