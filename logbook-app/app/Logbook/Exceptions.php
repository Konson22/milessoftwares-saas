<?php

namespace App\Logbook;

use App\Logbook\Models\Entry;
use App\Logbook\Models\ExceptionEntry;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Reminder;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Exceptions and their follow-up (ADR-0026 §2.7): open, in progress,
 * resolved, closed; reopened when needed.
 *
 * - Raised on submission when a field asks for it (a number outside its
 *   normal range with raise_exception, or a yes/no or single choice
 *   answer listed in exception_values), once per entry and field; or
 *   reported by hand, from an entry or alone.
 * - Assigned and closed by holders of logbook.tasks.manage; worked on and
 *   resolved by the assignee (or a manager). Whoever resolved it does not
 *   close it.
 * - The entry and its reading never change. Corrective action is a task
 *   linked to the exception.
 */
final class Exceptions
{
    /** Technicians and supervisors who fix issues they reach (catalog 1.5.0). */
    public const RESOLVE = 'logbook.issues.resolve';

    public const STATUS_LABELS = [
        'open' => 'Open', 'in_progress' => 'In progress', 'awaiting_parts' => 'Awaiting parts', 'deferred' => 'Deferred',
        'resolved' => 'Resolved', 'closed' => 'Closed', 'duplicate' => 'Duplicate',
    ];

    /**
     * Exceptions a member may see: about an entry they can read, a logbook
     * they reach, or none (for task managers); and always the ones they
     * raised or hold.
     *
     * @return Builder<LogException>
     */
    public static function visible(?Member $member = null): Builder
    {
        $member ??= Member::current();

        return LogException::query()->where(function (Builder $q) use ($member) {
            $q->where('assignee_id', $member->id)->orWhere('raised_by', $member->id)
                ->orWhere(fn (Builder $e) => $e->whereNotNull('log_entry_id')->whereIn('log_entry_id', Access::entries($member)->select('id')))
                ->orWhere(fn (Builder $l) => $l->whereNull('log_entry_id')->whereNotNull('logbook_id')->whereIn('logbook_id', Access::logbooks($member)->select('id')));
            // Exceptions about no logbook belong to the whole workspace.
            if ($member->everywhere(Tasks::MANAGE)) {
                $q->orWhereNull('logbook_id');
            }
        });
    }

    public static function find(string $id): LogException
    {
        return self::visible()->findOrFail($id);
    }

    public static function manages(LogException $exception, ?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(Tasks::MANAGE) && ($exception->logbook_id === null
            ? $member->everywhere(Tasks::MANAGE)
            : Access::reachesLogbook($exception->logbook_id, $member));
    }

    public static function reaches(LogException $exception, Member $member): bool
    {
        // About an entry: whoever reads it, or works in its logbook (a contributor
        // following up a colleague's reading does not read the entry itself).
        if ($exception->log_entry_id !== null && Access::entries($member)->whereKey($exception->log_entry_id)->exists()) {
            return true;
        }

        return $exception->logbook_id === null
            ? $member->everywhere(Tasks::MANAGE) || $exception->log_entry_id === null
            : Access::reachesLogbook($exception->logbook_id, $member);
    }

    /**
     * A problem reported by a person, from an entry (that they can read)
     * or about a logbook.
     *
     * @param  array<string, mixed>  $data  title, description, severity, log_entry_id, logbook_id, resource_id, field, assignee_id, due_at, category, impact, restriction
     */
    public static function report(array $data, User $by): LogException
    {
        $errors = [];
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 160) {
            $errors['title'] = 'A title of up to 160 characters.';
        }
        $severity = $data['severity'] ?? 'medium';
        if (! in_array($severity, LogException::SEVERITIES, true)) {
            $errors['severity'] = 'Choose a severity.';
        }
        foreach (['category' => LogException::CATEGORIES, 'impact' => LogException::IMPACTS, 'restriction' => LogException::RESTRICTIONS] as $key => $allowed) {
            if (($data[$key] ?? null) !== null && $data[$key] !== '' && ! array_key_exists((string) $data[$key], $allowed)) {
                $errors[$key] = 'Choose one of the options offered.';
            }
        }
        $restriction = is_string($data['restriction'] ?? null) && $data['restriction'] !== '' ? $data['restriction'] : 'none';
        $entry = null;
        $logbookId = is_string($data['logbook_id'] ?? null) && $data['logbook_id'] !== '' ? $data['logbook_id'] : null;
        if (is_string($data['log_entry_id'] ?? null) && $data['log_entry_id'] !== '') {
            $entry = Access::entries()->where('status', '!=', 'draft')->whereKey($data['log_entry_id'])->first();
            if ($entry === null) {
                $errors['log_entry_id'] = 'Choose a submitted entry you can read.';
            } else {
                $logbookId = $entry->logbook_id;
            }
        }
        if ($logbookId !== null && ! Access::reachesLogbook($logbookId)) {
            $errors['logbook_id'] = 'Choose a logbook you reach.';
        }
        if ($logbookId === null && ! Member::current()->can(Tasks::MANAGE)) {
            $errors['logbook_id'] = 'Choose the logbook this is about.';
        }
        $resourceId = is_string($data['resource_id'] ?? null) && $data['resource_id'] !== '' ? $data['resource_id'] : ($entry?->resource_id);
        if ($resourceId !== null && ! LogResource::query()->whereKey($resourceId)->exists()) {
            $errors['resource_id'] = 'Choose a resource of this workspace.';
        }
        $field = null;
        if ($entry !== null && is_string($data['field'] ?? null) && $data['field'] !== '') {
            $field = Fields::byName($entry->version->fields)[$data['field']] ?? null;
            if ($field === null) {
                $errors['field'] = 'This entry has no such field.';
            }
        }
        if ($restriction !== 'none' && $resourceId === null) {
            $errors['restriction'] = 'Choose the asset the restriction is for.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($data, $by, $title, $severity, $entry, $logbookId, $resourceId, $field, $restriction) {
            $exception = LogException::query()->create([
                'reference' => References::next(References::EXCEPTIONS['sequence'], References::EXCEPTIONS['prefix']),
                'title' => $title,
                'description' => self::text($data['description'] ?? null),
                'source' => 'manual',
                'severity' => $severity,
                'logbook_id' => $logbookId,
                'log_sheet_id' => $entry?->log_sheet_id,
                'log_entry_id' => $entry?->id,
                'resource_id' => $resourceId,
                'field' => $field['name'] ?? null,
                'field_label' => $field['label'] ?? null,
                'recorded_value' => $field !== null ? mb_substr((string) Fields::text($field, $entry->values[$field['name']] ?? null), 0, 500) : null,
                'raised_by' => $by->id,
                'category' => is_string($data['category'] ?? null) && $data['category'] !== '' ? $data['category'] : null,
                'impact' => is_string($data['impact'] ?? null) && $data['impact'] !== '' ? $data['impact'] : null,
                'restriction' => $restriction,
            ]);
            AuditTrail::record('exception.raised', $exception, $by, [
                'severity' => $severity, 'entry' => $entry?->reference,
                'restriction' => $restriction !== 'none' ? LogException::RESTRICTIONS[$restriction] : null,
            ]);
            // Safety first (ADR-0034 §14): whoever reports it takes the asset out of use.
            if ($restriction !== 'none') {
                AssetCondition::settle($exception->resource()->firstOrFail(), $by);
            }
            Notifications::later(self::class, 'notifyRaised', [$exception->id, $by->id]);

            if (is_string($data['assignee_id'] ?? null) && $data['assignee_id'] !== '' && self::manages($exception)) {
                return self::assign($exception, $data['assignee_id'], $data['due_at'] ?? null, $by);
            }

            return $exception;
        });
    }

    /**
     * Exceptions a submission raises by the sheet's rules. Called inside
     * the submitting transaction; one per entry and field, ever (a
     * resubmission with the same problem adds nothing).
     */
    public static function fromSubmission(Entry $entry): void
    {
        $fields = $entry->version->fields;
        $deviations = array_column(Fields::deviations($fields, $entry->values), null, 'name');
        foreach ($fields as $field) {
            $value = $entry->values[$field['name']] ?? null;
            // ADR-0037 A7: a threshold for this field replaces its normal range.
            $threshold = in_array($field['type'], Fields::NUMERIC, true) ? Thresholds::for($entry, $field['name']) : null;
            $band = $threshold !== null && is_numeric($value) ? Thresholds::band($threshold, (float) $value) : null;
            [$source, $expected] = match (true) {
                $threshold !== null => $band !== null ? ['reading', Thresholds::expected($threshold, $band)] : [null, null],
                ($field['raise_exception'] ?? false) === true && isset($deviations[$field['name']]) => ['reading', 'Normal range '.$deviations[$field['name']]['range']],
                is_array($field['exception_values'] ?? null) && $value !== null && self::listed($field, $value) => ['check', 'Not '.self::answers($field, array_values($field['exception_values']))],
                // ADR-0037: a checklist item marked failed.
                $field['type'] === 'checklist' && ($field['raise_exception'] ?? false) === true && is_array($value) && in_array('fail', $value, true) => ['check', 'Every item passes'],
                default => [null, null],
            };
            if ($source === null || ! Fields::visible($field, $entry->values, $fields)) {
                continue;
            }
            $key = "{$entry->id}:{$field['name']}";
            if (LogException::query()->where('auto_key', $key)->exists()) {
                continue;
            }
            // Brief §45 D: a defect already open on this asset is linked, not opened twice.
            if ($source === 'check' && $entry->resource_id !== null && ($open = self::openDefect($entry, $field)) !== null) {
                self::linkRepeat($open, $entry, $field, $value);

                continue;
            }
            try {
                DB::transaction(function () use ($entry, $field, $value, $source, $expected, $key, $threshold, $band) {
                    $acts = $threshold !== null && $band !== null && Thresholds::acts($threshold, $band);
                    // A failed safety check set to restrict its asset (ADR-0037 phase 6).
                    $checkRestricts = $source === 'check' && $entry->resource_id !== null
                        && in_array($field['exception_restriction'] ?? null, ['restricted', 'out_of_service'], true);
                    $exception = LogException::query()->create([
                        'reference' => References::next(References::EXCEPTIONS['sequence'], References::EXCEPTIONS['prefix']),
                        'title' => mb_substr(($band === 'critical' ? 'Critical reading: ' : ($source === 'reading' ? 'Abnormal reading: ' : 'Failed check: ')).$field['label'], 0, 160),
                        'source' => $source,
                        'severity' => $band === 'critical' ? 'critical' : (in_array($field['exception_severity'] ?? null, LogException::SEVERITIES, true) ? $field['exception_severity'] : 'medium'),
                        'threshold_id' => $threshold?->id,
                        'band' => $band,
                        'restriction' => match (true) {
                            $acts && $entry->resource_id !== null => $threshold->restrict,
                            $checkRestricts => $field['exception_restriction'],
                            default => 'none',
                        },
                        'logbook_id' => $entry->logbook_id,
                        'log_sheet_id' => $entry->log_sheet_id,
                        'log_entry_id' => $entry->id,
                        // ADR-0031: the asset the entry is about, so it shows on the asset's page and report.
                        'resource_id' => $entry->resource_id,
                        'field' => $field['name'],
                        'field_label' => mb_substr($field['label'], 0, 160),
                        'recorded_value' => mb_substr((string) Fields::text($field, $value), 0, 500),
                        'expected' => mb_substr((string) $expected, 0, 200),
                        'auto_key' => $key,
                        'raised_by' => $entry->created_by,
                    ]);
                    AuditTrail::record('exception.raised', $exception, null, ['entry' => $entry->reference, 'field' => $field['label'], 'source' => $source, ...($band !== null ? ['band' => $band] : [])]);
                    Notifications::later(self::class, 'notifyRaised', [$exception->id, null]);
                    if ($acts) {
                        Thresholds::act($threshold, $exception, $entry);
                    } elseif ($checkRestricts) {
                        // Safety first (ADR-0034 §14): the asset is out of use until someone clears it.
                        AssetCondition::settle($exception->resource()->firstOrFail(), $entry->creator);
                    }
                });
            } catch (UniqueConstraintViolationException) {
                // Raised meanwhile.
            }
        }
    }

    /**
     * The open issue on the entry's asset for the same check: the same
     * sheet and field, or a field with the same label on another sheet
     * (Brakes on the inspection and on the daily report).
     *
     * @param  array<string, mixed>  $field
     */
    private static function openDefect(Entry $entry, array $field): ?LogException
    {
        $label = mb_strtolower(mb_substr((string) $field['label'], 0, 160));

        return LogException::query()->where('resource_id', $entry->resource_id)->whereIn('status', LogException::OPEN)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('log_sheet_id', $entry->log_sheet_id)->where('field', $field['name']))
                ->orWhereRaw('lower(field_label) = ?', [$label]))
            ->orderBy('created_at')->first();
    }

    /**
     * Links a later report of an open defect to it. A stronger safety
     * restriction asked by the field is applied to the issue at once;
     * nothing is ever lifted this way.
     *
     * @param  array<string, mixed>  $field
     */
    private static function linkRepeat(LogException $exception, Entry $entry, array $field, mixed $value): void
    {
        $link = ExceptionEntry::query()->firstOrCreate(
            ['exception_id' => $exception->id, 'log_entry_id' => $entry->id],
            ['recorded_value' => mb_substr((string) Fields::text($field, $value), 0, 500)],
        );
        if (! $link->wasRecentlyCreated) {
            return;
        }
        AuditTrail::record('exception.reported_again', $exception, null, ['entry' => $entry->reference, 'field' => $field['label']]);

        $rank = ['none' => 0, 'restricted' => 1, 'out_of_service' => 2];
        $asked = in_array($field['exception_restriction'] ?? null, ['restricted', 'out_of_service'], true) ? $field['exception_restriction'] : 'none';
        $current = $exception->restricts() ? $exception->restriction : 'none';
        $escalated = $rank[$asked] > $rank[$current];
        if ($escalated) {
            $exception->forceFill(['restriction' => $asked, 'cleared_at' => null, 'cleared_by' => null])->save();
            AuditTrail::record('exception.restricted', $exception, null, ['entry' => $entry->reference, 'restriction' => LogException::RESTRICTIONS[$asked]]);
            AssetCondition::settle($exception->resource()->firstOrFail(), $entry->creator);
        }
        Notifications::later(self::class, 'notifyReportedAgain', [$exception->id, $entry->id, $escalated]);
    }

    /**
     * A later entry reported an open issue again: its assignee hears of it,
     * or those who manage it when nobody is assigned. A restriction it
     * added goes to the managers too, by email.
     */
    public static function notifyReportedAgain(string $exceptionId, string $entryId, bool $escalated): void
    {
        $exception = LogException::query()->find($exceptionId);
        $entry = Entry::query()->find($entryId);
        if ($exception === null || $entry === null || ! $exception->isOpen()) {
            return;
        }
        $notice = [
            'category' => 'exception', 'event' => 'exception.reported_again',
            'title' => "{$exception->reference} reported again".($escalated ? ': '.LogException::RESTRICTIONS[$exception->restriction] : ''),
            'body' => "{$exception->title} · in {$entry->reference}",
            'subject_type' => 'exception', 'subject_id' => $exception->id, 'link' => "exceptions/{$exception->id}",
            'dedupe' => "exception:{$exception->id}:again:{$entry->id}", 'email' => $escalated,
        ];
        $managers = Notifications::holders(Tasks::MANAGE, fn (Member $m) => self::manages($exception, $m));
        $to = $exception->assignee_id !== null ? [(string) $exception->assignee_id, ...($escalated ? $managers : [])] : $managers;
        foreach (array_unique($to) as $userId) {
            Notifications::tell((string) $userId, $notice, fn (Member $m) => self::reaches($exception, $m) || $m->id === $exception->assignee_id, $entry->created_by);
        }
    }

    public static function assign(LogException $exception, string $assigneeId, mixed $dueAt, User $by, ?int $revision = null): LogException
    {
        return DB::transaction(function () use ($exception, $assigneeId, $dueAt, $by, $revision) {
            $exception = self::lock($exception, $revision);
            if (! $exception->isOpen()) {
                throw ValidationException::withMessages(['assignee_id' => 'Reopen the exception before assigning it.']);
            }
            if (! WorkspaceMember::query()->ofUser($assigneeId)->exists()) {
                throw ValidationException::withMessages(['assignee_id' => 'Choose someone who uses Logbook here.']);
            }
            $member = Member::of($assigneeId);
            if ($member === null || ! self::reaches($exception, $member)) {
                throw ValidationException::withMessages(['assignee_id' => Tasks::name($assigneeId).' does not reach the entry or logbook of this exception.']);
            }
            $due = is_string($dueAt) && $dueAt !== '' ? CarbonImmutable::parse($dueAt, Workspace::current()->timezone ?? 'UTC')->utc() : null;
            $before = ['assignee' => $exception->assignee_id !== null ? Tasks::name($exception->assignee_id) : null, 'due' => $exception->due_at?->toIso8601String()];
            $exception->forceFill(['assignee_id' => $assigneeId, 'due_at' => $due, 'revision' => $exception->revision + 1])->save();
            Reminders::plan('exception', $exception->id, $due !== null ? ['before:1440', 'after:0'] : [], null, $due);
            AuditTrail::record('exception.assigned', $exception, $by, ['from' => $before, 'to' => ['assignee' => Tasks::name($assigneeId), 'due' => $due?->toIso8601String()]]);
            Notifications::later(self::class, 'notifyEvent', [$exception->id, $by->id, 'exception.assigned']);

            return $exception;
        });
    }

    public static function start(LogException $exception, User $by, ?int $revision = null): LogException
    {
        return DB::transaction(function () use ($exception, $by, $revision) {
            $exception = self::lock($exception, $revision);
            self::mustWork($exception, $by);
            if ($exception->status === 'in_progress') {
                return $exception;
            }
            if (! in_array($exception->status, ['open', 'awaiting_parts', 'deferred'], true)) {
                throw ValidationException::withMessages(['exception' => 'This exception is '.self::label($exception->status).'.']);
            }
            $from = $exception->status;
            $exception->forceFill(['status' => 'in_progress', 'deferred_until' => null, 'revision' => $exception->revision + 1])->save();
            AuditTrail::record('exception.started', $exception, $by, $from !== 'open' ? ['from' => self::label($from)] : []);

            return $exception;
        });
    }

    public static function resolve(LogException $exception, User $by, ?string $notes, ?int $revision = null): LogException
    {
        $notes = self::text($notes) ?? throw ValidationException::withMessages(['resolution_notes' => 'Say how it was resolved.']);

        return DB::transaction(function () use ($exception, $by, $notes, $revision) {
            $exception = self::lock($exception, $revision);
            self::mustWork($exception, $by);
            if (! $exception->isOpen()) {
                throw ValidationException::withMessages(['exception' => 'This exception is '.$exception->status.'.']);
            }
            $open = $exception->tasks()->whereIn('status', ['pending', 'in_progress', 'returned', 'awaiting_verification'])->count();
            if ($open > 0) {
                throw ValidationException::withMessages(['resolution_notes' => "{$open} corrective ".($open === 1 ? 'task is' : 'tasks are').' still open. Finish or cancel '.($open === 1 ? 'it' : 'them').' first.']);
            }
            $exception->forceFill(['status' => 'resolved', 'resolution_notes' => $notes, 'resolved_at' => now(), 'resolved_by' => $by->id, 'revision' => $exception->revision + 1])->save();
            Reminders::cancel('exception', $exception->id);
            AuditTrail::record('exception.resolved', $exception, $by);
            Notifications::later(self::class, 'notifyEvent', [$exception->id, $by->id, 'exception.resolved']);

            return $exception;
        });
    }

    public static function close(LogException $exception, User $by, ?int $revision = null): LogException
    {
        return DB::transaction(function () use ($exception, $by, $revision) {
            $exception = self::lock($exception, $revision);
            if ($exception->status !== 'resolved') {
                throw ValidationException::withMessages(['exception' => 'Only a resolved exception is closed.']);
            }
            if ($exception->resolved_by === $by->id) {
                throw ValidationException::withMessages(['exception' => 'Someone other than whoever resolved it closes it.']);
            }
            if ($exception->restricts()) {
                throw ValidationException::withMessages(['exception' => 'Clear the safety restriction first: someone confirms the asset is safe to use.']);
            }
            $exception->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $by->id, 'revision' => $exception->revision + 1])->save();
            AuditTrail::record('exception.closed', $exception, $by);
            Notifications::later(self::class, 'notifyEvent', [$exception->id, $by->id, 'exception.closed']);

            return $exception;
        });
    }

    public static function reopen(LogException $exception, User $by, ?string $reason, ?int $revision = null): LogException
    {
        $reason = self::text($reason) ?? throw ValidationException::withMessages(['reason' => 'Say why it is reopened.']);

        return DB::transaction(function () use ($exception, $by, $reason, $revision) {
            $exception = self::lock($exception, $revision);
            if ($exception->isOpen()) {
                throw ValidationException::withMessages(['exception' => 'This exception is still open.']);
            }
            $from = self::label($exception->status);
            $exception->forceFill([
                'status' => $exception->assignee_id !== null ? 'in_progress' : 'open',
                'reopened_at' => now(), 'closed_at' => null, 'closed_by' => null, 'resolved_at' => null, 'resolved_by' => null,
                'cleared_at' => null, 'cleared_by' => null, 'clearance_note' => null, 'duplicate_of_id' => null,
                'revision' => $exception->revision + 1,
            ])->save();
            if ($exception->restriction !== 'none' && $exception->resource_id !== null) {
                AssetCondition::settle($exception->resource()->firstOrFail(), $by);
            }
            Reminders::plan('exception', $exception->id, $exception->due_at !== null ? ['before:1440', 'after:0'] : [], null, $exception->due_at);
            AuditTrail::record('exception.reopened', $exception, $by, ['from' => $from, 'reason' => $reason]);
            Notifications::later(self::class, 'notifyEvent', [$exception->id, $by->id, 'exception.reopened']);

            return $exception;
        });
    }

    /** Work waits for parts (ADR-0034 §14); start picks it up again. */
    public static function awaitParts(LogException $exception, User $by, ?string $note, ?int $revision = null): LogException
    {
        return DB::transaction(function () use ($exception, $by, $note, $revision) {
            $exception = self::lock($exception, $revision);
            self::mustWork($exception, $by);
            if (! in_array($exception->status, ['open', 'in_progress'], true)) {
                throw ValidationException::withMessages(['exception' => 'This exception is '.self::label($exception->status).'.']);
            }
            $exception->forceFill(['status' => 'awaiting_parts', 'revision' => $exception->revision + 1])->save();
            AuditTrail::record('exception.awaiting_parts', $exception, $by, ['note' => self::text($note)]);

            return $exception;
        });
    }

    /** A manager puts it off until a date, saying why; it stays the asset's open problem. */
    public static function defer(LogException $exception, User $by, mixed $until, ?string $reason, ?int $revision = null): LogException
    {
        $reason = self::text($reason) ?? throw ValidationException::withMessages(['reason' => 'Say why it is deferred.']);
        $date = is_string($until) && $until !== '' ? CarbonImmutable::parse($until)->startOfDay() : null;
        if ($date === null || $date->lte(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['deferred_until' => 'Choose a date after today.']);
        }

        return DB::transaction(function () use ($exception, $by, $date, $reason, $revision) {
            $exception = self::lock($exception, $revision);
            if (! $exception->isOpen()) {
                throw ValidationException::withMessages(['exception' => 'This exception is '.self::label($exception->status).'.']);
            }
            if ($exception->restricts() && $exception->restriction === 'out_of_service') {
                throw ValidationException::withMessages(['deferred_until' => 'An asset out of service for this cannot wait: resolve and clear it instead.']);
            }
            $exception->forceFill(['status' => 'deferred', 'deferred_until' => $date->toDateString(), 'revision' => $exception->revision + 1])->save();
            AuditTrail::record('exception.deferred', $exception, $by, ['until' => $date->toDateString(), 'reason' => $reason]);

            return $exception;
        });
    }

    /** The same problem as another issue: kept, linked, and no longer counted. */
    public static function markDuplicate(LogException $exception, string $originalId, User $by, ?int $revision = null): LogException
    {
        $original = self::visible()->whereKey($originalId)->where('status', '!=', 'duplicate')->first();
        if ($original === null || $original->id === $exception->id) {
            throw ValidationException::withMessages(['duplicate_of_id' => 'Choose another issue you can see.']);
        }

        return DB::transaction(function () use ($exception, $original, $by, $revision) {
            $exception = self::lock($exception, $revision);
            if (! $exception->isOpen()) {
                throw ValidationException::withMessages(['exception' => 'This exception is '.self::label($exception->status).'.']);
            }
            $open = $exception->tasks()->whereIn('status', ['pending', 'in_progress', 'returned', 'awaiting_verification'])->count();
            if ($open > 0) {
                throw ValidationException::withMessages(['duplicate_of_id' => 'Finish or cancel its corrective tasks first.']);
            }
            $exception->forceFill([
                'status' => 'duplicate', 'duplicate_of_id' => $original->id, 'closed_at' => now(), 'closed_by' => $by->id,
                'revision' => $exception->revision + 1,
            ])->save();
            Reminders::cancel('exception', $exception->id);
            AuditTrail::record('exception.duplicate', $exception, $by, ['of' => $original->reference]);
            if ($exception->restriction !== 'none' && $exception->resource_id !== null) {
                AssetCondition::settle($exception->resource()->firstOrFail(), $by);
            }

            return $exception;
        });
    }

    /**
     * Someone confirms the asset is safe to use again (ADR-0034 §14): after
     * the fix, never before. An asset that was out of service is cleared
     * by someone other than whoever resolved the issue.
     */
    public static function clear(LogException $exception, User $by, ?string $note, ?int $revision = null): LogException
    {
        $note = self::text($note) ?? throw ValidationException::withMessages(['clearance_note' => 'Say what was checked.']);

        return DB::transaction(function () use ($exception, $by, $note, $revision) {
            $exception = self::lock($exception, $revision);
            if (! $exception->restricts()) {
                throw ValidationException::withMessages(['exception' => 'Nothing to clear: this issue does not restrict the asset.']);
            }
            if (! in_array($exception->status, ['resolved', 'closed'], true)) {
                throw ValidationException::withMessages(['clearance_note' => 'Resolve the issue first, then clear the asset for use.']);
            }
            if ($exception->restriction === 'out_of_service' && $exception->resolved_by === $by->id) {
                throw ValidationException::withMessages(['clearance_note' => 'Someone other than whoever resolved it clears an asset that was out of service.']);
            }
            $exception->forceFill(['cleared_at' => now(), 'cleared_by' => $by->id, 'clearance_note' => $note, 'revision' => $exception->revision + 1])->save();
            AuditTrail::record('exception.cleared', $exception, $by, ['restriction' => LogException::RESTRICTIONS[$exception->restriction], 'note' => $note]);
            AssetCondition::settle($exception->resource()->firstOrFail(), $by);

            return $exception;
        });
    }

    /** Who may clear a restriction: issue resolvers and asset managers who reach it. */
    public static function clears(LogException $exception, ?Member $member = null): bool
    {
        $member ??= Member::current();

        return self::manages($exception, $member) || $member->can('logbook.assets.manage') || $member->can('logbook.manage')
            || ($member->can(self::RESOLVE) && self::reaches($exception, $member));
    }

    /** Works on it: the assignee, a manager, or an issue resolver who reaches it. */
    public static function works(LogException $exception, ?Member $member = null): bool
    {
        $member ??= Member::current();

        return $exception->assignee_id === $member->id || self::manages($exception, $member)
            || ($member->can(self::RESOLVE) && self::reaches($exception, $member));
    }

    public static function label(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    // ---- Notifications ----

    /**
     * An issue on an asset raised straight from the field: a rental's
     * damage (ADR-0035) or a phone report (ADR-0034 phase 4). No logbook
     * needed; the caller checks who may.
     *
     * @param  array<string, mixed>  $data  title, description, severity, restriction, category
     */
    public static function raiseOnAsset(LogResource $resource, array $data, User $by, ?string $rentalId = null, ?string $prefix = null, ?string $key = null): LogException
    {
        $text = fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, 2000) : null;
        $title = $text($data['title'] ?? null);
        if ($title === null) {
            throw ValidationException::withMessages(['title' => 'Say what is wrong.']);
        }
        $severity = is_string($data['severity'] ?? null) && in_array($data['severity'], LogException::SEVERITIES, true) ? $data['severity'] : 'medium';
        $restriction = is_string($data['restriction'] ?? null) && array_key_exists($data['restriction'], LogException::RESTRICTIONS) ? $data['restriction'] : 'none';
        $category = is_string($data['category'] ?? null) && array_key_exists($data['category'], LogException::CATEGORIES) ? $data['category'] : 'damage';
        $description = $text($data['description'] ?? null);
        $issue = LogException::query()->create([
            'reference' => References::next(References::EXCEPTIONS['sequence'], References::EXCEPTIONS['prefix']),
            'title' => mb_substr($title, 0, 160),
            'description' => $prefix !== null ? trim("{$prefix} · ".($description ?? '')) : $description,
            'source' => 'manual', 'severity' => $severity, 'category' => $category, 'restriction' => $restriction,
            'resource_id' => $resource->id, 'raised_by' => $by->id, 'rental_agreement_id' => $rentalId, 'client_key' => $key,
        ]);
        AuditTrail::record('exception.raised', $issue, $by, array_filter(['rental' => $prefix, 'from' => $key !== null ? 'phone' : null]));
        Notifications::later(self::class, 'notifyRaised', [$issue->id, $by->id]);
        if ($restriction !== 'none') {
            AssetCondition::settle($resource->fresh() ?? $resource, $by);
        }

        return $issue;
    }

    public static function notifyRaised(string $exceptionId, ?string $actorId): void
    {
        $exception = LogException::query()->find($exceptionId);
        if ($exception === null || ! $exception->isOpen()) {
            return;
        }
        $notice = [
            'category' => 'exception', 'event' => 'exception.raised',
            'title' => "{$exception->reference} opened: ".ucfirst($exception->severity).' severity',
            'body' => $exception->title,
            'subject_type' => 'exception', 'subject_id' => $exception->id, 'link' => "exceptions/{$exception->id}",
            'dedupe' => "exception:{$exception->id}:raised", 'email' => in_array($exception->severity, ['high', 'critical'], true),
        ];
        foreach (Notifications::holders(Tasks::MANAGE, fn (Member $m) => self::manages($exception, $m)) as $userId) {
            Notifications::tell($userId, $notice, null, $actorId);
        }
    }

    public static function notifyEvent(string $exceptionId, ?string $actorId, string $event): void
    {
        $exception = LogException::query()->find($exceptionId);
        if ($exception === null) {
            return;
        }
        [$to, $title, $body, $email] = match ($event) {
            'exception.assigned' => [[$exception->assignee_id], "{$exception->reference} assigned to you", $exception->title.($exception->due_at !== null ? ' · due '.$exception->due_at->setTimezone(Workspace::current()->timezone ?? 'UTC')->format('j M Y, H:i') : ''), true],
            'exception.resolved' => [[$exception->raised_by], "{$exception->reference} resolved", $exception->title, false],
            'exception.closed' => [[$exception->assignee_id, $exception->raised_by], "{$exception->reference} closed", $exception->title, false],
            'exception.reopened' => [[$exception->assignee_id], "{$exception->reference} reopened", $exception->title, true],
            default => [[], '', null, false],
        };
        foreach (array_unique(array_filter($to)) as $userId) {
            Notifications::tell((string) $userId, [
                'category' => 'exception', 'event' => $event, 'title' => $title, 'body' => $body,
                'subject_type' => 'exception', 'subject_id' => $exception->id, 'link' => "exceptions/{$exception->id}",
                'dedupe' => "exception:{$exception->id}:{$event}:{$exception->revision}", 'email' => $email,
            ], fn (Member $m) => self::reaches($exception, $m) || $m->id === $exception->assignee_id || $m->id === $exception->raised_by, $actorId);
        }
    }

    public static function remind(Reminder $reminder): string
    {
        $exception = LogException::query()->find($reminder->subject_id);
        if ($exception === null || ! $exception->isOpen() || $exception->assignee_id === null) {
            return 'skipped: done';
        }
        $sent = Notifications::notify($exception->assignee_id, [
            'category' => 'exception', 'event' => 'exception.reminder.'.$reminder->kind,
            'title' => $reminder->kind === 'after' ? "{$exception->reference} is overdue" : "{$exception->reference} is due in ".Reminders::relative($reminder->offset_minutes),
            'body' => $exception->title,
            'subject_type' => 'exception', 'subject_id' => $exception->id, 'link' => "exceptions/{$exception->id}",
            'dedupe' => "reminder:{$reminder->id}", 'email' => $reminder->kind === 'after',
        ], fn (Member $m) => self::reaches($exception, $m));

        return $sent !== null ? 'sent' : 'skipped: no access';
    }

    // ---- Helpers ----

    /** @param array<string, mixed> $field */
    private static function listed(array $field, mixed $value): bool
    {
        $listed = array_map('strval', (array) $field['exception_values']);

        return match ($field['type']) {
            'yes_no' => in_array($value === true ? 'yes' : ($value === false ? 'no' : (string) $value), $listed, true),
            'select_one' => in_array((string) $value, $listed, true),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  list<mixed>  $values
     */
    private static function answers(array $field, array $values): string
    {
        $labels = [];
        foreach ($values as $value) {
            $labels[] = match ($field['type']) {
                'yes_no' => $value === 'yes' ? 'Yes' : 'No',
                default => (array_column($field['choices'] ?? [], 'label', 'value')[$value] ?? (string) $value),
            };
        }

        return implode(' or ', $labels);
    }

    private static function lock(LogException $exception, ?int $revision): LogException
    {
        $exception = LogException::query()->whereKey($exception->id)->lockForUpdate()->firstOrFail();
        if ($revision !== null && $exception->revision !== $revision) {
            throw new StaleRecord($exception->revision, 'This exception was changed since you opened it.');
        }

        return $exception;
    }

    private static function mustWork(LogException $exception, User $by): void
    {
        if ($exception->assignee_id !== $by->id && ! self::works($exception)) {
            abort(403, 'Only the person it is assigned to, an issue resolver or a manager works on this exception.');
        }
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, 5000);
    }
}
