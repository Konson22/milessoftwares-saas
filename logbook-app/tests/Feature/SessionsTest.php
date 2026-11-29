<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Entry;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\SessionEvent;
use App\Logbook\Models\Track;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * ADR-0037 phase 3 (A10, D3): a session is an event-mode entry with
 * events beside it (pause, resume, readings, notes), handed over only when
 * the receiver accepts, one at a time on an exclusive asset, with paused
 * time left out of its duration.
 */

beforeEach(function () {
    $this->travelTo('2026-12-02 08:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'PMP-01', 'name' => 'Water pump', 'type' => 'Pump'])->assertSessionHasNoErrors();
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->pump = inTenant(fn () => LogResource::query()->where('code', 'PMP-01')->sole());
    $this->logbook = logbook('Operations');
    $this->post(p('logbooks/'.$this->logbook->id.'/sheets'), ['name' => 'Equipment use', 'code' => 'USE', 'review_required' => true])->assertSessionHasNoErrors();
    $this->sheet = inTenant(fn () => LogSheet::query()->where('code', 'USE')->sole());
    $this->post(p("sheets/{$this->sheet->id}/publish"), [
        'fields' => [
            ['name' => 'asset', 'label' => 'Asset', 'type' => 'resource', 'required' => true],
            ['name' => 'meter', 'label' => 'Meter', 'type' => 'decimal', 'required' => false],
            ['name' => 'remarks', 'label' => 'Remarks', 'type' => 'text', 'required' => false],
        ],
        'recording' => ['mode' => 'event', 'subject' => 'asset', 'activity' => ['measure' => 'duration', 'resource_field' => 'asset']],
    ])->assertSessionHasNoErrors();
    addMember($this->logbook, $this->team['writer']);
    addMember($this->logbook, $this->team['other']);
    addMember($this->logbook, $this->team['reviewer'], 'reviewer');
});

function sesApi(string $path): string
{
    return test()->workspaceUrl('acme', 'api/v1/'.ltrim($path, '/'));
}

function sesPhone(User $user, string $role): void
{
    test()->actingAsAppMember('acme', rolePermissions($role), user: $user);
    Cache::flush();
}

/** Opens a session on the web: a draft with a start and no end. */
function sesOpen(LogResource $asset, string $start = '2026-12-02T07:00'): Entry
{
    test()->post(p('entries'), [
        'sheet_id' => test()->sheet->id, 'occurred_at' => $start, 'activity_started_at' => $start,
        'values' => ['asset' => $asset->id], 'idempotency_key' => (string) Str::uuid7(), 'submit' => false,
    ])->assertSessionHasNoErrors();

    return inTenant(fn () => Entry::query()->latest('created_at')->firstOrFail());
}

function sesEvent(Entry $entry, array $data)
{
    return test()->post(p("entries/{$entry->id}/session-events"), $data);
}

/** Ends and submits the session at a local time. */
function sesFinish(Entry $entry, string $end, array $values = [])
{
    test()->put(p("entries/{$entry->id}"), [
        'occurred_at' => $entry->occurred_at->toIso8601String(), 'activity_ended_at' => $end,
        'values' => ['asset' => $entry->values['asset'], ...$values],
    ])->assertSessionHasNoErrors();

    return test()->post(p("entries/{$entry->id}/submit"));
}

it('records pauses, readings and notes, and leaves paused time out of the duration', function () {
    as_($this->team['writer'], 'logbook_contributor');
    $entry = sesOpen($this->pump);

    $this->travelTo('2026-12-02 08:00:00');
    sesEvent($entry, ['type' => 'resume'])->assertSessionHasErrors('type');
    sesEvent($entry, ['type' => 'pause', 'note' => 'Lunch'])->assertSessionHasNoErrors();
    sesEvent($entry, ['type' => 'pause'])->assertSessionHasErrors('type');
    $this->travelTo('2026-12-02 08:30:00');
    sesEvent($entry, ['type' => 'resume'])->assertSessionHasNoErrors();
    sesEvent($entry, ['type' => 'reading', 'field' => 'remarks', 'value' => '3'])->assertSessionHasErrors('type.value');
    sesEvent($entry, ['type' => 'reading', 'field' => 'meter', 'value' => '1204.50'])->assertSessionHasNoErrors();
    sesEvent($entry, ['type' => 'note'])->assertSessionHasErrors('type.note');
    sesEvent($entry, ['type' => 'note', 'note' => 'Hose replaced'])->assertSessionHasNoErrors();

    $this->get(p("entries/{$entry->id}"))->assertInertia(fn ($page) => $page
        ->where('entry.session.state', 'running')
        ->where('entry.session.pausedSeconds', 1800)
        ->where('entry.session.events.2.value', '1204.5')
        ->where('entry.session.events.2.fieldLabel', 'Meter'));

    $this->travelTo('2026-12-02 10:00:00');
    sesFinish($entry, '2026-12-02T10:00')->assertSessionHasNoErrors();
    $entry = inTenant(fn () => $entry->fresh());
    // Three hours from start to end, half an hour paused: 2.5 hours worked.
    expect($entry->status)->toBe('submitted')
        ->and($entry->paused_seconds)->toBe(1800)
        ->and($entry->calculation['quantity'] ?? null)->toEqual(2.5)
        ->and(inTenant(fn () => AuditEvent::query()->where('subject_id', $entry->id)->where('action', 'like', 'entry.session.%')->pluck('action')->all()))
        ->toBe(['entry.session.pause', 'entry.session.resume', 'entry.session.reading', 'entry.session.note']);
    // Nothing is recorded on a finished session.
    sesEvent($entry, ['type' => 'note', 'note' => 'Late'])->assertSessionHasErrors('type');
});

it('hands a session over only when the receiver accepts, and keeps every holder from reviewing it', function () {
    as_($this->team['writer'], 'logbook_contributor');
    $entry = sesOpen($this->pump);
    sesEvent($entry, ['type' => 'handover', 'to_user_id' => $this->team['viewer']->id])->assertSessionHasErrors('type.to_user_id');
    sesEvent($entry, ['type' => 'handover', 'to_user_id' => $this->team['other']->id, 'note' => 'Shift change'])->assertSessionHasNoErrors();
    $handover = inTenant(fn () => SessionEvent::query()->where('type', 'handover')->sole());

    // Waiting: nobody changes it, the author included.
    $this->put(p("entries/{$entry->id}"), ['occurred_at' => '2026-12-02T07:00', 'values' => ['asset' => $this->pump->id]])->assertSessionHasErrors('entry');
    $this->get(p("entries/{$entry->id}"))->assertInertia(fn ($page) => $page->where('entry.session.state', 'waiting')->where('can.edit', false));

    // The receiver sees it, declines; it stays the author's.
    as_($this->team['other'], 'logbook_contributor');
    $this->get(p("entries/{$entry->id}"))->assertOk()->assertInertia(fn ($page) => $page->where('entry.session.canAnswer', true));
    $this->post(p("session-events/{$handover->id}/answer"), ['answer' => 'declined'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $entry->fresh()->held_by))->toBeNull();

    // Again, accepted: the receiver carries it on and finishes it.
    as_($this->team['writer'], 'logbook_contributor');
    sesEvent($entry, ['type' => 'handover', 'to_user_id' => $this->team['other']->id])->assertSessionHasNoErrors();
    $second = inTenant(fn () => SessionEvent::query()->where('type', 'handover')->whereNull('answer')->sole());
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("session-events/{$second->id}/answer"), ['answer' => 'accepted'])->assertForbidden();
    as_($this->team['other'], 'logbook_contributor');
    $this->post(p("session-events/{$second->id}/answer"), ['answer' => 'accepted'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $entry->fresh()->held_by))->toBe($this->team['other']->id);
    sesEvent($entry, ['type' => 'note', 'note' => 'Took over at the pump house'])->assertSessionHasNoErrors();
    sesFinish($entry, '2026-12-02T08:00')->assertSessionHasNoErrors();

    // The author handed it over: it is no longer theirs to change.
    as_($this->team['writer'], 'logbook_contributor');
    $this->put(p("entries/{$entry->id}"), ['occurred_at' => '2026-12-02T07:00', 'values' => ['asset' => $this->pump->id]])->assertForbidden();

    // A reviewer who held it would review their own work: give them the reviewer role and try.
    as_($this->team['other'], 'logbook_reviewer');
    $this->post(p("entries/{$entry->id}/review"), ['decision' => 'reviewed'])->assertSessionHasErrors(['decision' => 'Nobody reviews their own entry.']);
    as_($this->team['reviewer'], 'logbook_reviewer');
    $this->post(p("entries/{$entry->id}/review"), ['decision' => 'reviewed'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => AuditEvent::query()->where('subject_id', $entry->id)->where('action', 'like', 'entry.session.handover_%')->pluck('action')->all()))
        ->toBe(['entry.session.handover_declined', 'entry.session.handover_accepted']);
});

it('allows one session at a time on an exclusive asset', function () {
    as_($this->team['writer'], 'logbook_contributor');
    $first = sesOpen($this->car);

    // Vehicles are exclusive: a second open session on the same car is refused.
    as_($this->team['other'], 'logbook_contributor');
    $this->post(p('entries'), [
        'sheet_id' => $this->sheet->id, 'occurred_at' => '2026-12-02T07:30', 'activity_started_at' => '2026-12-02T07:30',
        'values' => ['asset' => $this->car->id], 'idempotency_key' => (string) Str::uuid7(), 'submit' => false,
    ])->assertSessionHasErrors(['activity_started_at' => 'VEH-01 is in use in an open Equipment use session by Writer from 2 Dec 07:00. One session at a time on this asset: end that one first, or correct the times.']);

    // Other assets are not exclusive unless their booking rule says so.
    sesOpen($this->pump, '2026-12-02T07:30');
    sesOpen($this->pump, '2026-12-02T07:45');
    as_($this->team['manager'], 'logbook_manager');
    $this->put(p("resources/{$this->pump->id}/booking"), ['usage' => 'shared', 'approval_required' => false, 'exclusive_use' => true])->assertSessionHasNoErrors();
    as_($this->team['other'], 'logbook_contributor');
    $this->post(p('entries'), [
        'sheet_id' => $this->sheet->id, 'occurred_at' => '2026-12-02T07:50', 'activity_started_at' => '2026-12-02T07:50',
        'values' => ['asset' => $this->pump->id], 'idempotency_key' => (string) Str::uuid7(), 'submit' => false,
    ])->assertSessionHasErrors('activity_started_at');

    // Once the first car session ended, a later one is fine; an overlapping finished one is not.
    as_($this->team['writer'], 'logbook_contributor');
    sesFinish($first, '2026-12-02T08:00')->assertSessionHasNoErrors();
    as_($this->team['other'], 'logbook_contributor');
    $this->post(p('entries'), [
        'sheet_id' => $this->sheet->id, 'occurred_at' => '2026-12-02T07:30', 'activity_started_at' => '2026-12-02T07:30', 'activity_ended_at' => '2026-12-02T07:40',
        'values' => ['asset' => $this->car->id], 'idempotency_key' => (string) Str::uuid7(), 'submit' => true,
    ])->assertSessionHasErrors('activity_started_at');
    sesOpen($this->car, '2026-12-02T08:05');

    // A trip someone else is recording with a vehicle right now counts too.
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'VEH-02', 'name' => 'Pickup', 'type' => 'Car'])->assertSessionHasNoErrors();
    $pickup = inTenant(fn () => LogResource::query()->where('code', 'VEH-02')->sole());
    inTenant(fn () => Track::query()->create([
        'user_id' => $this->team['writer']->id, 'logbook_id' => $this->logbook->id, 'log_sheet_id' => $this->sheet->id,
        'log_resource_id' => $pickup->id, 'source' => 'phone', 'status' => 'recording', 'started_at' => now()->subMinutes(5),
    ]));
    as_($this->team['other'], 'logbook_contributor');
    $this->post(p('entries'), [
        'sheet_id' => $this->sheet->id, 'occurred_at' => '2026-12-02T08:00', 'activity_started_at' => '2026-12-02T08:00',
        'values' => ['asset' => $pickup->id], 'idempotency_key' => (string) Str::uuid7(), 'submit' => false,
    ])->assertSessionHasErrors(['activity_started_at' => 'VEH-02 is on a trip Writer is recording since 2 Dec 07:55. One session at a time on this asset.']);
});

it('takes the phone\'s offline session events once, and hands over online', function () {
    sesPhone($this->team['writer'], 'logbook_contributor');
    $version = $this->sheet->fresh()->published_version_id;
    $events = [
        ['id' => 'ev-1', 'type' => 'pause', 'at' => '2026-12-02T07:20:00+00:00'],
        ['id' => 'ev-2', 'type' => 'resume', 'at' => '2026-12-02T07:35:00+00:00'],
        ['id' => 'ev-3', 'type' => 'reading', 'at' => '2026-12-02T07:40:00+00:00', 'field' => 'meter', 'value' => '88'],
    ];
    $body = [
        'id' => (string) Str::uuid7(), 'sheet_id' => $this->sheet->id, 'version_id' => $version,
        'occurred_at' => '2026-12-02T07:00:00+00:00', 'activity_started_at' => '2026-12-02T07:00:00+00:00',
        'values' => ['asset' => $this->pump->id], 'submit' => false, 'session_events' => array_reverse($events),
    ];
    $created = $this->postJson(sesApi('entries'), $body)->assertCreated()->json();
    expect($created['session']['pausedSeconds'])->toBe(900)
        ->and($created['heldByMe'])->toBeTrue();

    // Resent with the same events: nothing is added.
    $this->putJson(sesApi("entries/{$created['id']}"), [
        'base_revision' => 0, 'occurred_at' => '2026-12-02T07:00:00+00:00', 'values' => ['asset' => $this->pump->id], 'session_events' => $events,
    ])->assertOk();
    expect(inTenant(fn () => SessionEvent::query()->count()))->toBe(3);
    // A handover is never sent offline.
    $this->putJson(sesApi("entries/{$created['id']}"), [
        'base_revision' => 0, 'occurred_at' => '2026-12-02T07:00:00+00:00', 'values' => ['asset' => $this->pump->id],
        'session_events' => [['id' => 'ev-4', 'type' => 'handover', 'at' => '2026-12-02T07:50:00+00:00']],
    ])->assertUnprocessable()->assertJsonValidationErrors('session_events.0');

    $receivers = $this->getJson(sesApi("entries/{$created['id']}/receivers"))->assertOk()->json('receivers');
    expect(collect($receivers)->pluck('label')->all())->toContain('Other')->not->toContain('Writer', 'Viewer');
    $this->postJson(sesApi("entries/{$created['id']}/handover"), ['to_user_id' => $this->team['other']->id])->assertOk()
        ->assertJsonPath('session.state', 'waiting');

    sesPhone($this->team['other'], 'logbook_contributor');
    $waiting = $this->getJson(sesApi('handovers'))->assertOk()->json('handovers');
    expect($waiting)->toHaveCount(1)->and($waiting[0]['from'])->toBe('Writer');
    $this->postJson(sesApi("handovers/{$waiting[0]['id']}/answer"), ['answer' => 'accepted'])->assertOk()
        ->assertJsonPath('heldByMe', true)->assertJsonPath('status', 'draft');
    // The receiver's phone now lists it, and may finish it.
    expect(collect($this->getJson(sesApi('entries'))->json('entries'))->pluck('id'))->toContain($created['id']);
    $this->putJson(sesApi("entries/{$created['id']}"), [
        'base_revision' => 0, 'occurred_at' => '2026-12-02T07:00:00+00:00', 'activity_ended_at' => '2026-12-02T07:55:00+00:00', 'values' => ['asset' => $this->pump->id],
    ])->assertOk();
    $this->postJson(sesApi("entries/{$created['id']}/submit"), ['revision' => 1])->assertOk()->assertJsonPath('status', 'submitted');
});
