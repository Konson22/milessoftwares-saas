<?php

namespace App\Logbook;

use App\Logbook\Models\Entry;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\SessionEvent;
use App\Logbook\Models\Track;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sessions (ADR-0037 A10, D3). A session is an event-mode entry with a
 * start and, once finished, an end (ADR-0030); nothing else holds it.
 * Beside it:
 *
 * - events: pause, resume, an intermediate reading, a note. On the web
 *   they are saved as they happen; the phone keeps them with the entry,
 *   offline, and sends them with it (each with its own id, so a resend
 *   adds nothing).
 * - handover: the holder hands the open session to another member who
 *   may write on the sheet; it moves only when they accept. Until then
 *   nobody changes the entry. Everyone who held it is kept as its hands,
 *   and none of them reviews it.
 * - one session at a time on an exclusive asset (vehicles, and the
 *   assets of a booking policy that says so): a session overlapping
 *   another on it, or a live trip by someone else, is refused.
 *
 * Paused time is left out of the duration, and fixed at submission.
 */
final class Sessions
{
    public const TYPES = ['pause', 'resume', 'reading', 'note', 'handover'];

    /** What the phone may send with an entry: handovers are always online. */
    public const OFFLINE_TYPES = ['pause', 'resume', 'reading', 'note'];

    public const LABELS = [
        'pause' => 'Paused',
        'resume' => 'Resumed',
        'reading' => 'Reading',
        'note' => 'Note',
        'handover' => 'Handover',
    ];

    /** A phone clock a little ahead of the server's is not "the future". */
    private const SKEW_SECONDS = 300;

    public static function isSession(Entry $entry): bool
    {
        return $entry->activity_started_at !== null && Recording::mode($entry->sheet, $entry->version) === 'event';
    }

    public static function isOpen(Entry $entry): bool
    {
        return self::isSession($entry) && $entry->activity_ended_at === null && $entry->editable();
    }

    /** Who carries the entry on: the receiver of an accepted handover, else its author. */
    public static function holder(Entry $entry): string
    {
        return $entry->held_by ?? $entry->created_by;
    }

    /** The handover waiting for an answer, if any. */
    public static function pending(Entry $entry): ?SessionEvent
    {
        return SessionEvent::query()->where('log_entry_id', $entry->id)->where('type', 'handover')->whereNull('answer')->first();
    }

    /**
     * Everyone who held the entry: its author and every accepted receiver.
     * None of them reviews it.
     *
     * @return list<string>
     */
    public static function hands(Entry $entry): array
    {
        $received = SessionEvent::query()->where('log_entry_id', $entry->id)->where('type', 'handover')
            ->where('answer', 'accepted')->pluck('to_user_id')->all();

        return array_values(array_unique([$entry->created_by, ...array_map(strval(...), array_filter($received))]));
    }

    /**
     * Records one event on an open session, as it happens (the web).
     *
     * @param  array<string, mixed>  $input  type, at?, note?, field?, value?, to_user_id?
     */
    public static function record(Entry $entry, User $by, array $input): SessionEvent
    {
        return DB::transaction(function () use ($entry, $by, $input) {
            $entry = self::lockOpen($entry, $by);
            $type = $input['type'] ?? null;
            if (! in_array($type, self::TYPES, true)) {
                throw ValidationException::withMessages(['type' => 'Choose pause, resume, a reading, a note or a handover.']);
            }
            $event = self::add($entry, $by, $input + ['at' => now()->toIso8601String()], null);
            if ($type === 'handover') {
                Notifications::later(self::class, 'notifyHandover', [$event->id]);
            }

            return $event;
        });
    }

    /**
     * The phone's events, sent with the entry (offline-first): added in
     * time order; one already received (same client id) is skipped.
     *
     * @param  list<mixed>  $events
     */
    public static function fromPhone(Entry $entry, User $by, array $events): void
    {
        if ($events === []) {
            return;
        }
        if (! self::isSession($entry)) {
            throw ValidationException::withMessages(['session_events' => 'Only an event-based entry with a start has session events.']);
        }
        $known = array_flip(SessionEvent::query()->where('log_entry_id', $entry->id)->whereNotNull('client_id')->pluck('client_id')->all());
        $rows = array_values(array_filter($events, 'is_array'));
        usort($rows, fn (array $a, array $b) => strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? '')));
        foreach ($rows as $i => $row) {
            $clientId = is_string($row['id'] ?? null) ? mb_substr($row['id'], 0, 64) : null;
            if ($clientId === null || $clientId === '') {
                throw ValidationException::withMessages(["session_events.{$i}" => 'Each session event needs its id.']);
            }
            if (isset($known[$clientId])) {
                continue;
            }
            if (! in_array($row['type'] ?? null, self::OFFLINE_TYPES, true)) {
                throw ValidationException::withMessages(["session_events.{$i}" => 'Hand a session over when online.']);
            }
            self::add($entry, $by, $row, $clientId, "session_events.{$i}");
            $known[$clientId] = true;
        }
    }

    /**
     * The receiver accepts or declines a handover; the person who asked
     * may withdraw it while it waits.
     */
    public static function answer(SessionEvent $event, User $by, string $answer): SessionEvent
    {
        return DB::transaction(function () use ($event, $by, $answer) {
            $event = SessionEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $entry = Entry::query()->whereKey($event->log_entry_id)->lockForUpdate()->firstOrFail();
            if ($event->type !== 'handover' || $event->answer !== null) {
                throw ValidationException::withMessages(['answer' => 'This handover has been answered already.']);
            }
            $allowed = $answer === 'cancelled' ? $event->recorded_by === $by->id : $event->to_user_id === $by->id;
            if (! in_array($answer, ['accepted', 'declined', 'cancelled'], true) || ! $allowed) {
                abort(403, $answer === 'cancelled' ? 'Only the person who handed it over withdraws a handover.' : 'This handover is for someone else.');
            }
            if ($answer === 'accepted' && ! self::isOpen($entry)) {
                throw ValidationException::withMessages(['answer' => 'The session is no longer open.']);
            }
            $event->forceFill(['answer' => $answer, 'answered_at' => now()])->save();
            if ($answer === 'accepted') {
                $entry->forceFill(['held_by' => $by->id])->save();
            }
            AuditTrail::record('entry.session.handover_'.$answer, $entry, $by, ['to' => $event->to_user_id, 'from' => $event->recorded_by]);
            if ($answer !== 'cancelled') {
                Notifications::later(self::class, 'notifyAnswer', [$event->id]);
            }

            return $event;
        });
    }

    /**
     * Paused time up to the end (or $until, or now): a pause not resumed
     * runs until then.
     */
    public static function pausedSeconds(Entry $entry, ?CarbonImmutable $until = null): int
    {
        $until ??= $entry->activity_ended_at ?? CarbonImmutable::now();
        $total = 0;
        $since = null;
        foreach (self::events($entry) as $event) {
            if ($event->type === 'pause' && $since === null) {
                $since = $event->at;
            } elseif ($event->type === 'resume' && $since !== null) {
                $total += max(0, (int) $since->diffInSeconds($event->at));
                $since = null;
            }
        }
        if ($since !== null && $until->greaterThan($since)) {
            $total += (int) $since->diffInSeconds($until);
        }

        return $total;
    }

    /** running, paused, waiting (a handover), ended, or null when not a session. */
    public static function state(Entry $entry): ?string
    {
        if (! self::isSession($entry)) {
            return null;
        }
        if ($entry->activity_ended_at !== null || ! $entry->editable()) {
            return 'ended';
        }
        if (self::pending($entry) !== null) {
            return 'waiting';
        }
        $last = SessionEvent::query()->where('log_entry_id', $entry->id)->whereIn('type', ['pause', 'resume'])->orderByDesc('at')->orderByDesc('created_at')->value('type');

        return $last === 'pause' ? 'paused' : 'running';
    }

    /** @return list<SessionEvent> */
    public static function events(Entry $entry): array
    {
        return SessionEvent::query()->where('log_entry_id', $entry->id)->orderBy('at')->orderBy('created_at')->get()->values()->all();
    }

    /**
     * The session as pages and the phone show it.
     *
     * @return array<string, mixed>|null
     */
    public static function present(Entry $entry, ?User $viewer = null): ?array
    {
        $state = self::state($entry);
        if ($state === null) {
            return null;
        }
        $events = self::events($entry);
        $names = User::query()->whereIn('id', array_unique(array_filter([
            ...array_map(fn (SessionEvent $e) => $e->recorded_by, $events),
            ...array_map(fn (SessionEvent $e) => $e->to_user_id, $events),
            self::holder($entry),
        ])))->pluck('name', 'id')->all();
        $labels = collect($entry->version->fields)->mapWithKeys(fn (array $f) => [$f['name'] => $f['label']])->all();
        $pending = collect($events)->first(fn (SessionEvent $e) => $e->type === 'handover' && $e->answer === null);
        $end = $entry->activity_ended_at ?? CarbonImmutable::now();
        $paused = $entry->activity_ended_at !== null && ! $entry->editable() ? $entry->paused_seconds : self::pausedSeconds($entry);
        $started = $entry->activity_started_at;
        assert($started !== null);

        return [
            'state' => $state,
            'startedAt' => $started->toIso8601String(),
            'endedAt' => $entry->activity_ended_at?->toIso8601String(),
            'pausedSeconds' => $paused,
            'workedSeconds' => max(0, (int) $started->diffInSeconds($end) - $paused),
            'holder' => ['id' => self::holder($entry), 'name' => $names[self::holder($entry)] ?? 'Someone'],
            'pending' => $pending === null ? null : [
                'id' => $pending->id, 'to' => $pending->to_user_id, 'toName' => $names[$pending->to_user_id] ?? 'Someone',
                'from' => $pending->recorded_by, 'fromName' => $names[$pending->recorded_by] ?? 'Someone', 'note' => $pending->note,
            ],
            'canRecord' => $viewer !== null && $state !== 'ended' && $state !== 'waiting' && self::holder($entry) === $viewer->id,
            'canAnswer' => $viewer !== null && $pending !== null && $pending->to_user_id === $viewer->id,
            'canWithdraw' => $viewer !== null && $pending !== null && $pending->recorded_by === $viewer->id,
            'events' => array_map(fn (SessionEvent $e) => [
                'id' => $e->id,
                'type' => $e->type,
                'label' => self::LABELS[$e->type],
                'at' => $e->at->toIso8601String(),
                'by' => $names[$e->recorded_by] ?? 'Someone',
                'note' => $e->note,
                'field' => $e->field,
                'fieldLabel' => $e->field !== null ? ($labels[$e->field] ?? $e->field) : null,
                'value' => $e->value,
                'to' => $e->to_user_id !== null ? ($names[$e->to_user_id] ?? 'Someone') : null,
                'answer' => $e->answer,
            ], $events),
        ];
    }

    /**
     * Members a holder may hand the session to: those who may write on its
     * sheet, the holder left out.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function receivers(Entry $entry): array
    {
        $out = [];
        $ids = WorkspaceMember::query()->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        $names = User::query()->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id')->all();
        foreach ($names as $id => $name) {
            $member = $id === self::holder($entry) ? null : Member::of((string) $id);
            if ($member !== null && $member->can('logbook.entries.create') && Access::reachesSheet($entry->sheet, 'contribute', $member)) {
                $out[] = ['value' => (string) $id, 'label' => (string) $name];
            }
        }

        return $out;
    }

    /**
     * One session at a time on an exclusive asset: refuses an entry whose
     * activity overlaps another session on it (open or finished), or a
     * trip someone else is recording with it now.
     */
    public static function checkExclusive(Entry $entry): void
    {
        if ($entry->resource_id === null || ! self::isSession($entry)) {
            return;
        }
        // Serializes two sessions starting on the same asset at the same moment.
        $resource = LogResource::query()->whereKey($entry->resource_id)->lockForUpdate()->first();
        if ($resource === null || ! self::exclusive($resource)) {
            return;
        }
        $start = $entry->activity_started_at;
        assert($start !== null);
        $end = $entry->activity_ended_at;
        $holder = self::holder($entry);

        $other = Entry::query()
            ->where('resource_id', $resource->id)
            ->whereKeyNot($entry->id)
            ->whereNotNull('activity_started_at')
            ->where(fn ($q) => $q->whereNotNull('activity_ended_at')->orWhereIn('status', ['draft', 'returned']))
            ->when($end !== null, fn ($q) => $q->where('activity_started_at', '<', $end))
            ->where(fn ($q) => $q->whereNull('activity_ended_at')->orWhere('activity_ended_at', '>', $start))
            ->with('sheet:id,name')
            ->orderBy('activity_started_at')
            ->first();
        if ($other !== null) {
            $who = Tasks::name(self::holder($other));
            $what = $other->reference ?? 'an open '.$other->sheet->name.' session';
            throw ValidationException::withMessages(['activity_started_at' => "{$resource->code} is in use in {$what} by {$who} from ".self::time($other->activity_started_at).'. One session at a time on this asset: end that one first, or correct the times.']);
        }

        $trip = Track::query()
            ->where('log_resource_id', $resource->id)
            ->where('status', '!=', 'ended')
            ->where('user_id', '!=', $holder)
            ->when($entry->log_track_id !== null, fn ($q) => $q->whereKeyNot($entry->log_track_id))
            ->when($end !== null, fn ($q) => $q->where('started_at', '<', $end))
            ->first();
        if ($trip !== null) {
            throw ValidationException::withMessages(['activity_started_at' => "{$resource->code} is on a trip {$trip->user->name} is recording since ".self::time($trip->started_at).'. One session at a time on this asset.']);
        }
    }

    /** Vehicles, and the assets of a booking policy that says one at a time. */
    public static function exclusive(LogResource $resource): bool
    {
        return Vehicles::isVehicle($resource) || BookingPolicies::for($resource)?->exclusive_use === true;
    }

    // ---- Internals ----

    private static function lockOpen(Entry $entry, User $by): Entry
    {
        $entry = Entry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
        if (self::holder($entry) !== $by->id) {
            abort(403, 'Only the person holding this session records on it.');
        }
        if (! self::isOpen($entry)) {
            throw ValidationException::withMessages(['type' => 'This session is not open.']);
        }
        if (($pending = self::pending($entry)) !== null) {
            throw ValidationException::withMessages(['type' => 'Waiting for '.Tasks::name((string) $pending->to_user_id).' to accept the handover.']);
        }

        return $entry;
    }

    /** @param  array<string, mixed>  $input */
    private static function add(Entry $entry, User $by, array $input, ?string $clientId, string $key = 'type'): SessionEvent
    {
        $type = (string) $input['type'];
        $at = self::at($entry, $input['at'] ?? null, $key);
        $note = is_string($input['note'] ?? null) ? trim(mb_substr($input['note'], 0, 500)) : '';
        $data = ['type' => $type, 'at' => $at, 'note' => $note === '' ? null : $note];

        $state = self::stateAt($entry, $at);
        match ($type) {
            'pause' => $state === 'paused' ? throw ValidationException::withMessages([$key => 'The session is paused already.']) : null,
            'resume' => $state !== 'paused' ? throw ValidationException::withMessages([$key => 'The session is not paused.']) : null,
            'note' => $note === '' ? throw ValidationException::withMessages(["{$key}.note" => 'Write the note.']) : null,
            default => null,
        };
        if ($type === 'reading') {
            $field = collect($entry->version->fields)->first(fn (array $f) => $f['name'] === ($input['field'] ?? null) && in_array($f['type'], ['integer', 'decimal'], true));
            $value = $field === null ? null : Fields::number($field['type'], $input['value'] ?? null);
            if ($field === null || $value === null) {
                throw ValidationException::withMessages(["{$key}.value" => 'Choose a number field of this sheet and give the reading.']);
            }
            $data += ['field' => $field['name'], 'value' => (string) $value];
        }
        if ($type === 'handover') {
            $to = is_string($input['to_user_id'] ?? null) ? $input['to_user_id'] : '';
            if (! in_array($to, array_column(self::receivers($entry), 'value'), true)) {
                throw ValidationException::withMessages(["{$key}.to_user_id" => 'Choose a member who writes on this sheet.']);
            }
            $data['to_user_id'] = $to;
        }

        $event = SessionEvent::query()->create([...$data, 'log_entry_id' => $entry->id, 'client_id' => $clientId, 'recorded_by' => $by->id]);
        AuditTrail::record('entry.session.'.$type, $entry, $by, array_filter(['at' => $at->toIso8601String(), 'field' => $data['field'] ?? null, 'value' => $data['value'] ?? null, 'to' => $data['to_user_id'] ?? null]));

        return $event;
    }

    /** Paused or running just before a moment. */
    private static function stateAt(Entry $entry, CarbonImmutable $at): string
    {
        $last = SessionEvent::query()->where('log_entry_id', $entry->id)->whereIn('type', ['pause', 'resume'])
            ->where('at', '<=', $at)->orderByDesc('at')->orderByDesc('created_at')->value('type');

        return $last === 'pause' ? 'paused' : 'running';
    }

    private static function at(Entry $entry, mixed $raw, string $key): CarbonImmutable
    {
        try {
            $at = is_string($raw) && $raw !== '' ? CarbonImmutable::parse($raw) : CarbonImmutable::now();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$key => 'Give the time of the event.']);
        }
        $start = $entry->activity_started_at;
        if ($start !== null && $at->lessThan($start)) {
            throw ValidationException::withMessages([$key => 'An event cannot come before the session started.']);
        }
        if ($entry->activity_ended_at !== null && $at->greaterThan($entry->activity_ended_at)) {
            throw ValidationException::withMessages([$key => 'An event cannot come after the session ended.']);
        }
        if ($at->greaterThan(CarbonImmutable::now()->addSeconds(self::SKEW_SECONDS))) {
            throw ValidationException::withMessages([$key => 'An event cannot be in the future.']);
        }

        return $at;
    }

    private static function time(?CarbonImmutable $at): string
    {
        return $at === null ? 'an unknown time' : $at->setTimezone(Assignments::timezone())->format('j M H:i');
    }

    // ---- Notifications (run by Notifications::later) ----

    public static function notifyHandover(string $eventId): void
    {
        $event = SessionEvent::query()->with('entry.sheet')->find($eventId);
        if ($event === null || $event->answer !== null || $event->to_user_id === null) {
            return;
        }
        $entry = $event->entry;
        Notifications::tell($event->to_user_id, [
            'category' => 'entry', 'event' => 'session.handover',
            'title' => Tasks::name($event->recorded_by).' hands you a session',
            'body' => $entry->sheet->name.($event->note !== null ? ' · '.$event->note : '').'. Accept it to carry it on.',
            'subject_type' => 'entry', 'subject_id' => $entry->id, 'link' => "entries/{$entry->id}",
            'dedupe' => "handover:{$event->id}",
        ], null, $event->recorded_by);
    }

    public static function notifyAnswer(string $eventId): void
    {
        $event = SessionEvent::query()->with('entry.sheet')->find($eventId);
        if ($event === null || ! in_array($event->answer, ['accepted', 'declined'], true)) {
            return;
        }
        $entry = $event->entry;
        Notifications::tell($event->recorded_by, [
            'category' => 'entry', 'event' => 'session.handover_'.$event->answer,
            'title' => Tasks::name((string) $event->to_user_id).($event->answer === 'accepted' ? ' took over your session' : ' declined your handover'),
            'body' => $entry->sheet->name.($event->answer === 'declined' ? '. It is yours again.' : '.'),
            'subject_type' => 'entry', 'subject_id' => $entry->id, 'link' => "entries/{$entry->id}",
            'dedupe' => "handover:{$event->id}:{$event->answer}",
        ], null, $event->to_user_id);
    }
}
