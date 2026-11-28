<?php

namespace App\Logbook;

use App\Logbook\Models\Attachment;
use App\Logbook\Models\Entry;
use App\Logbook\Models\EntryReview;
use App\Logbook\Models\EntryRevision;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\LogSheetVersion;
use App\Logbook\Models\ScheduleOccurrence;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Entries and their lifecycle (ADR-0025 §2.6), every transition checked
 * here with the entry row locked:
 *
 * - draft, returned: editable by their author only;
 * - submit: values checked in full against the entry's template version,
 *   a revision kept, a reference drawn the first time; submitted when the
 *   sheet requires review, finalized when it does not;
 * - review: submitted only, never by the author; returning needs a comment.
 *
 * Finalized and reviewed entries never change.
 */
final class Entries
{
    /**
     * A new entry, saved as a draft or submitted. Repeating a request with
     * the same idempotency key returns the entry the first one made.
     *
     * $version is the template version the entry was written on: the
     * sheet's current one by default. The phone app, which may have written
     * offline on a version since replaced, names it; any version the sheet
     * has published is accepted, since published versions never change.
     *
     * @param  array<string, mixed>  $input
     * @param  array{location?: array<string, mixed>|null, track_id?: string|null, source?: string}  $place  GPS (ADR-0028): kept only on sheets that take it
     * @param  'named'|'extra'|null  $scheduleLink  ADR-0030 §4.3: for the occurrence named, an extra reading, or (older clients) not said
     * @param  array{shift_id?: string|null, activity_started_at?: string|null, activity_ended_at?: string|null, activity_entry_id?: string|null, phone_calculation?: array<string, mixed>|null}  $more  ADR-0030: the shift, the activity's start and end, the activity it belongs to, the phone's own estimate
     */
    public static function create(LogSheet $sheet, User $by, array $input, string $occurredAt, ?string $key, bool $submit, ?LogSheetVersion $version = null, ?string $occurrenceId = null, array $place = [], ?string $scheduleLink = null, array $more = []): Entry
    {
        if ($key !== null && ($existing = self::byKey($by, $key)) !== null) {
            return $existing;
        }

        self::open($sheet);
        if ($version !== null && ($version->log_sheet_id !== $sheet->id || $version->status !== 'published')) {
            throw ValidationException::withMessages(['version_id' => 'This template version is not published on this log sheet.']);
        }
        $version ??= $sheet->publishedVersion;
        assert($version instanceof LogSheetVersion);
        // Submitting at once: everything is checked first, so a refusal leaves nothing behind.
        $values = self::clean($version, $input, [], requireAll: $submit);
        $gps = Tracks::forEntry($version, $by, $place['location'] ?? null, $place['track_id'] ?? null, $place['source'] ?? 'phone');
        $shiftId = Shifts::forEntry(Recording::settings($version)['shifts'] ?? 'off', $sheet->logbook_id, $more['shift_id'] ?? null);
        $activity = self::activityInput($more, $sheet->logbook_id, null);
        $dispatchId = is_string($more['dispatch_id'] ?? null) && $more['dispatch_id'] !== '' ? $more['dispatch_id'] : null;
        // ADR-0032 §5: kept only on sheets that record stops.
        $stops = Stops::setting($version) === 'off' ? null : (($more['stops'] ?? []) ?: null);

        try {
            // The expected entry it was written for (opened from a reminder): kept only if it is
            // this sheet's, so a stale one from an offline phone is simply dropped.
            $occurrenceId = $occurrenceId !== null && ScheduleOccurrence::query()->whereKey($occurrenceId)->where('log_sheet_id', $sheet->id)->exists()
                ? $occurrenceId : null;
            $scheduleLink = in_array($scheduleLink, ['named', 'extra'], true) ? $scheduleLink : null;

            return DB::transaction(function () use ($sheet, $version, $by, $values, $occurredAt, $key, $submit, $occurrenceId, $gps, $scheduleLink, $shiftId, $activity, $dispatchId, $stops) {
                // ADR-0032 §4: the planned trip this entry records (the driver's own, still open).
                $dispatch = $dispatchId !== null ? Dispatches::forNewEntry($dispatchId, $sheet, $by) : null;
                $entry = Entry::query()->create([
                    'logbook_id' => $sheet->logbook_id,
                    'log_sheet_id' => $sheet->id,
                    'log_sheet_version_id' => $version->id,
                    'status' => 'draft',
                    'occurred_at' => CarbonImmutable::parse($occurredAt),
                    'values' => $values,
                    'resource_id' => self::subjectOf($version, $values),
                    'created_by' => $by->id,
                    'idempotency_key' => $key,
                    'schedule_occurrence_id' => $scheduleLink === 'extra' ? null : $occurrenceId,
                    'schedule_link' => $scheduleLink,
                    'shift_id' => $shiftId,
                    ...$activity,
                    'location' => $gps['location'],
                    'log_track_id' => $gps['log_track_id'],
                    'dispatch_id' => $dispatch?->id,
                    'stops' => $stops,
                ]);
                AuditTrail::record('entry.created', $entry, $by, ['version' => $version->version]);
                if ($dispatch !== null) {
                    Dispatches::started($dispatch, $entry);
                }

                return $submit ? self::submit($entry, $by) : $entry;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same key raced in at the same moment: the first one won.
            $existing = $key !== null ? self::byKey($by, $key) : null;
            if ($existing === null) {
                throw $e;
            }

            return $existing;
        }
    }

    /**
     * Saves a draft or returned entry's values (not its files, which are
     * added and removed one by one).
     *
     * @param  array<string, mixed>  $input
     * @param  array{location?: array<string, mixed>|null, track_id?: string|null, source?: string}|null  $place  null: the location stays as it is
     * @param  array{shift_id?: string|null, activity_started_at?: string|null, activity_ended_at?: string|null, activity_entry_id?: string|null, phone_calculation?: array<string, mixed>|null}  $more  a key left out keeps what the entry has
     */
    public static function update(Entry $entry, User $by, array $input, string $occurredAt, ?array $place = null, array $more = []): Entry
    {
        return DB::transaction(function () use ($entry, $by, $input, $occurredAt, $place, $more) {
            $entry = self::lockForAuthor($entry, $by);
            $values = self::clean($entry->version, $input, self::files($entry), requireAll: false);
            $entry->forceFill(['values' => $values, 'resource_id' => self::subjectOf($entry->version, $values), 'occurred_at' => CarbonImmutable::parse($occurredAt)]);
            if ($place !== null) {
                $gps = Tracks::forEntry($entry->version, $by, $place['location'] ?? null, $place['track_id'] ?? null, $place['source'] ?? 'phone');
                $entry->forceFill(['location' => $gps['location'], 'log_track_id' => $gps['log_track_id']]);
            }
            if (array_key_exists('shift_id', $more)) {
                $entry->forceFill(['shift_id' => Shifts::forEntry(Shifts::setting($entry), $entry->logbook_id, $more['shift_id'])]);
            }
            $entry->forceFill(self::activityInput($more, $entry->logbook_id, $entry));
            // ADR-0032 §5: sent only by forms that show stops; otherwise kept as they are.
            if (array_key_exists('stops', $more) && Stops::setting($entry->version) !== 'off') {
                $entry->forceFill(['stops' => $more['stops'] ?: null]);
            }
            $entry->save();

            return $entry;
        });
    }

    /**
     * The activity fields sent (ADR-0030 §4.4): checked, as columns. A key
     * left out is left as it is.
     *
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private static function activityInput(array $more, string $logbookId, ?Entry $entry): array
    {
        $out = [];
        foreach (['activity_started_at', 'activity_ended_at'] as $key) {
            if (array_key_exists($key, $more)) {
                $out[$key] = is_string($more[$key]) && $more[$key] !== '' ? CarbonImmutable::parse($more[$key]) : null;
            }
        }
        $started = array_key_exists('activity_started_at', $out) ? $out['activity_started_at'] : $entry?->activity_started_at;
        $ended = array_key_exists('activity_ended_at', $out) ? $out['activity_ended_at'] : $entry?->activity_ended_at;
        if ($started !== null && $ended !== null && $ended->lessThan($started)) {
            throw ValidationException::withMessages(['activity_ended_at' => 'The end is before the start.']);
        }
        if (array_key_exists('activity_entry_id', $more)) {
            $id = $more['activity_entry_id'];
            if ($id !== null && $id !== '' && ($id === $entry?->id || ! is_string($id) || ! Entry::query()->whereKey($id)->where('logbook_id', $logbookId)->exists())) {
                throw ValidationException::withMessages(['activity_entry_id' => 'Choose an activity of this logbook.']);
            }
            $out['activity_entry_id'] = $id === '' ? null : $id;
        }
        if (array_key_exists('phone_calculation', $more) && is_array($more['phone_calculation'])) {
            $p = $more['phone_calculation'];
            $out['calculation'] = ['phone' => [
                'estimated_l' => is_numeric($p['estimated_l'] ?? null) ? (float) $p['estimated_l'] : null,
                'rate_id' => is_string($p['rate_id'] ?? null) ? $p['rate_id'] : null,
                'rate' => is_numeric($p['rate'] ?? null) ? (float) $p['rate'] : null,
                'quantity' => is_numeric($p['quantity'] ?? null) ? (float) $p['quantity'] : null,
            ]];
        }

        return $out;
    }

    public static function submit(Entry $entry, User $by): Entry
    {
        return DB::transaction(function () use ($entry, $by) {
            $entry = self::lockForAuthor($entry, $by);
            $sheet = $entry->sheet;
            self::open($sheet);
            if (! Access::reachesSheet($sheet, 'contribute')) {
                abort(403, 'You can no longer write entries on this sheet.');
            }

            $version = $entry->version;
            $values = self::clean($version, $entry->values, self::files($entry), requireAll: true);
            Tracks::checkRequired($entry);
            Tracks::checkCar($entry);
            Shifts::checkRequired($entry);
            // ADR-0037: a sheet takes entries for the days it is in effect.
            $day = Assignments::localDay($entry->activity_started_at ?? $entry->occurred_at);
            if (! $sheet->effectiveOn($day)) {
                throw ValidationException::withMessages(['occurred_at' => $sheet->name.' takes entries '.self::effectiveWords($sheet).'.']);
            }
            // ADR-0032: on an "assigned only" sheet the asset must be the author's on the day it started.
            Assignments::check($version, $values, $entry->created_by, $entry->activity_started_at ?? $entry->occurred_at);
            Dispatches::check($entry, $values);
            Stops::check($entry, $values);
            // ADR-0030: an event is recorded once it has ended; its fuel estimate is worked out now.
            // Clients that send no start (phone builds from before) record as they always did.
            if (Recording::mode($sheet, $version) === 'event' && $entry->activity_started_at !== null && $entry->activity_ended_at === null) {
                throw ValidationException::withMessages(['activity_ended_at' => 'Give the time the activity ended before recording it.']);
            }
            $entry->values = $values;
            if (Recording::activity($version) !== null || Recording::mode($sheet, $version) === 'event') {
                $entry->activity_started_at ??= $entry->occurred_at;
            }
            $calculated = Calculations::atSubmit($entry);
            $first = $entry->revision === 0;
            $reference = $entry->reference ?? References::next($sheet->code);
            $revision = $entry->revision + 1;
            $reviewRequired = $first ? $sheet->review_required : $entry->review_required;

            $entry->forceFill([
                'reference' => $reference,
                'values' => $values,
                'resource_id' => self::subjectOf($version, $values),
                'revision' => $revision,
                'review_required' => $reviewRequired,
                'status' => $reviewRequired ? 'submitted' : 'finalized',
                'submitted_at' => now(),
                'search_text' => Fields::searchText($reference, $version->fields, $values, self::people($version->fields, $values)),
                'calculation' => $calculated['calculation'] ?? ($entry->calculation === null ? null : ['phone' => $entry->calculation['phone'] ?? null]),
                ...$calculated['meter'],
            ])->save();

            EntryRevision::query()->create([
                'log_entry_id' => $entry->id,
                'revision' => $revision,
                'log_sheet_version_id' => $version->id,
                'occurred_at' => $entry->occurred_at,
                'values' => $values,
                'location' => $entry->location,
                'shift_id' => $entry->shift_id,
                'activity_started_at' => $entry->activity_started_at,
                'activity_ended_at' => $entry->activity_ended_at,
                'activity_entry_id' => $entry->activity_entry_id,
                'calculation' => $entry->calculation,
                'stops' => $entry->stops,
                'submitted_by' => $by->id,
                'submitted_at' => now(),
            ]);

            AuditTrail::record($first ? 'entry.submitted' : 'entry.resubmitted', $entry, $by, [
                'revision' => $revision,
                'status' => $entry->status,
            ]);

            // Operations (ADR-0026): the schedule it meets, the exceptions its answers raise, who to tell.
            Schedules::entrySubmitted($entry);
            Dispatches::finished($entry);
            Exceptions::fromSubmission($entry);
            Notifications::later(self::class, 'notifySubmitted', [$entry->id, $by->id]);

            return $entry;
        });
    }

    /**
     * Marks a submitted entry reviewed, or returns it for correction.
     */
    public static function review(Entry $entry, User $by, string $decision, ?string $comment): Entry
    {
        return DB::transaction(function () use ($entry, $by, $decision, $comment) {
            $entry = Entry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($entry->status !== 'submitted') {
                throw ValidationException::withMessages(['decision' => 'Only submitted entries are reviewed. This one is '.$entry->status.'.']);
            }
            if ($entry->created_by === $by->id) {
                throw ValidationException::withMessages(['decision' => 'Nobody reviews their own entry.']);
            }
            if (! Access::reachesSheet($entry->sheet, 'review')) {
                abort(403, 'You do not review this log sheet.');
            }
            $comment = $comment !== null ? trim($comment) : null;
            if ($decision === 'returned' && ($comment === null || $comment === '')) {
                throw ValidationException::withMessages(['comment' => 'Say what needs correcting.']);
            }

            EntryReview::query()->create([
                'log_entry_id' => $entry->id,
                'revision' => $entry->revision,
                'decision' => $decision,
                'comment' => $comment ?: null,
                'reviewer_id' => $by->id,
                'reviewer_name' => $by->name,
                'decided_at' => now(),
            ]);

            $entry->forceFill($decision === 'reviewed'
                ? ['status' => 'reviewed', 'reviewed_at' => now(), 'reviewed_by' => $by->id]
                : ['status' => 'returned'])->save();

            AuditTrail::record($decision === 'reviewed' ? 'entry.reviewed' : 'entry.returned', $entry, $by, ['revision' => $entry->revision]);
            Schedules::entryReviewed($entry);
            Notifications::later(self::class, 'notifyDecided', [$entry->id, $by->id]);

            return $entry;
        });
    }

    /**
     * Discards a draft that was never submitted, with its files.
     */
    public static function discard(Entry $entry, User $by): void
    {
        $paths = DB::transaction(function () use ($entry, $by) {
            $entry = self::lockForAuthor($entry, $by);
            if ($entry->status !== 'draft' || $entry->revision > 0) {
                throw ValidationException::withMessages(['entry' => 'Only a draft that was never submitted can be discarded.']);
            }
            $paths = array_values(array_map(strval(...), $entry->attachments()->pluck('path')->all()));
            AuditTrail::record('entry.discarded', $entry, $by);
            Dispatches::reopened($entry);
            $entry->attachments()->delete();
            $entry->delete();

            return $paths;
        });

        Attachments::deleteFiles($paths);
    }

    /**
     * The entry, locked, when $by is its author and it may still change.
     */
    public static function lockForAuthor(Entry $entry, User $by): Entry
    {
        $entry = Entry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
        if ($entry->created_by !== $by->id) {
            abort(403, 'Only the author changes an entry.');
        }
        if (! $entry->editable()) {
            throw ValidationException::withMessages(['entry' => 'This entry is '.$entry->status.' and can no longer be changed.']);
        }

        return $entry;
    }

    /**
     * The entry's live attachment ids, by field.
     *
     * @return array<string, list<string>>
     */
    public static function files(Entry $entry): array
    {
        $out = [];
        foreach ($entry->attachments()->whereNull('removed_at')->get(['id', 'field']) as $file) {
            /** @var Attachment $file */
            $out[$file->field][] = $file->id;
        }

        return $out;
    }

    /**
     * Names of people referenced in values, by id.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    public static function people(array $fields, array $values): array
    {
        $ids = [];
        $resources = [];
        foreach ($fields as $field) {
            if ($field['type'] === 'user' && is_string($values[$field['name']] ?? null)) {
                $ids[] = $values[$field['name']];
            }
            if ($field['type'] === 'resource' && is_string($values[$field['name']] ?? null)) {
                $resources[] = $values[$field['name']];
            }
        }

        $names = $ids === [] ? [] : User::query()->whereIn('id', array_unique($ids))->pluck('name', 'id')->all();
        foreach ($resources === [] ? [] : LogResource::query()->whereIn('id', array_unique($resources))->get() as $resource) {
            $names[$resource->id] = $resource->label();
        }

        return $names;
    }

    /**
     * The asset an entry is about (ADR-0031): the value of its version's
     * main resource field.
     *
     * @param  array<string, mixed>  $values
     */
    public static function subjectOf(LogSheetVersion $version, array $values): ?string
    {
        $field = Recording::subjectField($version);
        $id = $field === null ? null : ($values[$field] ?? null);

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** "from 1 Dec 2026", "until 31 Mar 2027", "from 1 Dec 2026 to 31 Mar 2027". */
    public static function effectiveWords(LogSheet $sheet): string
    {
        $from = $sheet->effective_from?->format('j M Y');
        $to = $sheet->effective_to?->format('j M Y');

        return match (true) {
            $from !== null && $to !== null => "from {$from} to {$to}",
            $from !== null => "from {$from}",
            $to !== null => "until {$to}",
            default => 'every day',
        };
    }

    private static function open(LogSheet $sheet): void
    {
        if (! $sheet->open()) {
            throw ValidationException::withMessages(['entry' => 'This log sheet is not accepting entries (unpublished or archived).']);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, list<string>>  $files
     * @return array<string, mixed>
     */
    private static function clean(LogSheetVersion $version, array $input, array $files, bool $requireAll): array
    {
        // ADR-0031: the main resource field takes only the assets the sheet is linked to (any, when none).
        $subject = Recording::subjectField($version);
        $linked = $subject === null ? [] : SheetAssets::linkedIds($version->log_sheet_id);
        $result = Fields::clean(
            $version->fields,
            $input,
            $files,
            fn (string $id) => WorkspaceMember::query()->ofUser($id)->exists(),
            $requireAll,
            fn (string $id, ?string $type, string $field) => SheetAssets::allows($id, $type, $field === $subject, $linked),
        );

        if ($result['errors'] !== []) {
            throw ValidationException::withMessages(collect($result['errors'])->mapWithKeys(fn ($m, $k) => ["values.{$k}" => $m])->all());
        }

        return $result['values'];
    }

    // ---- Notifications (run by Notifications::later) ----

    /**
     * A submission waiting on review tells the sheet's reviewers; readings
     * outside their normal range are named in it (and, without review, told
     * to the reviewers on their own).
     */
    public static function notifySubmitted(string $entryId, ?string $actorId): void
    {
        $entry = Entry::query()->with(['sheet', 'version'])->find($entryId);
        if ($entry === null || $entry->reference === null) {
            return;
        }
        $deviations = Fields::deviations($entry->version->fields, $entry->values);
        $abnormal = $deviations === [] ? '' : ' '.count($deviations).' '.(count($deviations) === 1 ? 'reading' : 'readings').' outside the normal range.';
        if ($entry->status !== 'submitted' && $abnormal === '') {
            return;
        }
        $sheet = $entry->sheet;
        $notice = $entry->status === 'submitted'
            ? ['event' => 'entry.submitted', 'title' => "{$entry->reference} waits for review", 'body' => $sheet->name.' · '.Tasks::name($entry->created_by).'.'.$abnormal]
            : ['event' => 'entry.abnormal', 'title' => "Abnormal reading in {$entry->reference}", 'body' => $sheet->name.'.'.$abnormal];
        foreach (Notifications::holders('logbook.entries.review', fn (Member $m) => Access::reachesSheet($sheet, 'review', $m)) as $userId) {
            Notifications::tell($userId, [
                ...$notice, 'category' => 'entry', 'subject_type' => 'entry', 'subject_id' => $entry->id,
                'link' => "entries/{$entry->id}", 'dedupe' => "entry:{$entry->id}:{$notice['event']}:{$entry->revision}",
            ], null, $entry->created_by);
        }
    }

    public static function notifyDecided(string $entryId, ?string $actorId): void
    {
        $entry = Entry::query()->with('sheet')->find($entryId);
        if ($entry === null || ! in_array($entry->status, ['reviewed', 'returned'], true)) {
            return;
        }
        $review = EntryReview::query()->where('log_entry_id', $entry->id)->latest('decided_at')->first();
        Notifications::tell($entry->created_by, [
            'category' => 'entry',
            'event' => 'entry.'.$entry->status,
            'title' => $entry->status === 'reviewed' ? "{$entry->reference} reviewed" : "{$entry->reference} returned for correction",
            'body' => $entry->status === 'returned' ? $review?->comment : $entry->sheet->name.' · '.($review !== null ? $review->reviewer_name : ''),
            'subject_type' => 'entry', 'subject_id' => $entry->id, 'link' => "entries/{$entry->id}",
            'dedupe' => "entry:{$entry->id}:{$entry->status}:{$entry->revision}",
            'email' => $entry->status === 'returned',
        ], null, $actorId);
    }

    public static function byKey(User $by, string $key): ?Entry
    {
        return Entry::query()->where('created_by', $by->id)->where('idempotency_key', $key)->first();
    }
}
