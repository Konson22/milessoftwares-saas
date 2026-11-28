<?php

use App\Logbook\Models\LogCategory;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\OccurrenceAssignee;
use App\Logbook\Models\Person;
use App\Logbook\Models\Schedule;
use App\Logbook\Models\ScheduleOccurrence;
use App\Logbook\Models\SheetAssignment;
use App\Logbook\Models\Shift;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/*
 * ADR-0037 phase 1: log sheet assignments, responsibility models on one
 * occurrence generator, effective days and logbook categories. A schedule
 * without assignments behaves exactly as before.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 00:05:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->logbook = logbook('Equipment operations');
    $this->sheet = publishedSheet($this->logbook, 'GOP', review: false);
});

function saAssign(string $type, ?string $id = null, array $extra = []): void
{
    as_(test()->team['manager'], 'logbook_manager');
    test()->post(p('sheets/'.test()->sheet->id.'/assignments'), ['target_type' => $type, 'target_id' => $id, ...$extra])->assertSessionHasNoErrors();
}

function saSchedule(string $responsibility, array $extra = []): Schedule
{
    as_(test()->team['manager'], 'logbook_manager');
    test()->post(p('sheets/'.test()->sheet->id.'/schedules'), [
        'frequency' => 'daily', 'late_minutes' => 60, 'timezone' => 'UTC', 'starts_on' => '2026-12-01', 'completion' => 'submitted',
        'opens_time' => '07:00', 'due_time' => '09:00', 'responsibility' => $responsibility, ...$extra,
    ])->assertSessionHasNoErrors();

    return inTenant(fn () => Schedule::query()->latest('created_at')->firstOrFail());
}

/** @return Collection<int, ScheduleOccurrence> */
function saToday(Schedule $schedule): Collection
{
    test()->artisan('logbook:operations')->assertSuccessful();

    return inTenant(fn () => ScheduleOccurrence::query()->where('schedule_id', $schedule->id)->whereDate('occurs_on', '2026-12-01')->orderBy('subject_key')->get());
}

function saWrite(string $who, string $at = '2026-12-01T08:00', array $extra = []): void
{
    as_(test()->team[$who], 'logbook_contributor');
    test()->post(p('entries'), [
        'sheet_id' => test()->sheet->id, 'occurred_at' => $at, 'values' => generatorValues(),
        'idempotency_key' => (string) Str::uuid7(), 'submit' => true, ...$extra,
    ])->assertSessionHasNoErrors();
}

it('keeps a schedule without assignments as it was: one shared reading, anyone completes it', function () {
    $schedule = saSchedule('shared');
    $today = saToday($schedule);
    expect($today)->toHaveCount(1)->and($today[0]->subject_key)->toBe('')
        ->and(inTenant(fn () => OccurrenceAssignee::query()->count()))->toBe(0);

    saWrite('other');
    expect(inTenant(fn () => $today[0]->fresh())->status)->toBe('completed');
});

it('makes a shared reading for assigned people only, completed once by one of them', function () {
    saAssign('user', (string) $this->team['writer']->id);
    $schedule = saSchedule('shared');
    $today = saToday($schedule);
    expect($today)->toHaveCount(1)
        ->and(inTenant(fn () => OccurrenceAssignee::query()->where('occurrence_id', $today[0]->id)->pluck('user_id')->all()))->toBe([(string) $this->team['writer']->id]);

    // Someone not assigned writes: it does not count for the expected reading.
    saWrite('other', '2026-12-01T08:10');
    expect(inTenant(fn () => $today[0]->fresh())->status)->toBe('open');

    saWrite('writer', '2026-12-01T08:20');
    expect(inTenant(fn () => $today[0]->fresh())->status)->toBe('completed')
        ->and(saToday($schedule))->toHaveCount(1);
});

it('expects one reading from each assigned person, each completed by their own entry', function () {
    saAssign('user', (string) $this->team['writer']->id);
    saAssign('user', (string) $this->team['other']->id);
    $schedule = saSchedule('individual');
    $today = saToday($schedule);
    expect($today)->toHaveCount(2)
        ->and($today->pluck('responsible_id')->sort()->values()->all())
        ->toBe(collect([(string) $this->team['writer']->id, (string) $this->team['other']->id])->sort()->values()->all());

    saWrite('writer');
    $fresh = inTenant(fn () => ScheduleOccurrence::query()->whereIn('id', $today->pluck('id'))->get()->keyBy('responsible_id'));
    expect($fresh[(string) $this->team['writer']->id]->status)->toBe('completed')
        ->and($fresh[(string) $this->team['other']->id]->status)->toBe('open');

    // Retrying generation never doubles.
    expect(saToday($schedule))->toHaveCount(2);
});

it('expects one reading per assigned department, met by any member of it', function () {
    $maintenance = $this->platform()->department('acme', 'Maintenance');
    $security = $this->platform()->department('acme', 'Security');
    inTenant(function () use ($maintenance, $security) {
        Person::query()->create(['name' => 'Writer', 'user_id' => $this->team['writer']->id, 'department_id' => $maintenance, 'employment_status' => 'active']);
        Person::query()->create(['name' => 'Other', 'user_id' => $this->team['other']->id, 'department_id' => $security, 'employment_status' => 'active']);
    });
    saAssign('department', $maintenance);
    saAssign('department', $security);
    $schedule = saSchedule('department');
    $today = saToday($schedule);
    expect($today)->toHaveCount(2)->and($today->pluck('department_id')->sort()->values()->all())->toBe(collect([$maintenance, $security])->sort()->values()->all());

    saWrite('writer');
    $byDept = inTenant(fn () => ScheduleOccurrence::query()->whereIn('id', $today->pluck('id'))->get()->keyBy('department_id'));
    expect($byDept[$maintenance]->status)->toBe('completed')->and($byDept[$security]->status)->toBe('open');
});

it('expects one reading per linked asset, met only by an entry about that asset', function () {
    [$a, $b] = inTenant(fn () => [
        LogResource::query()->create(['code' => 'GEN-01', 'name' => 'Generator 1', 'type' => 'Diesel generator']),
        LogResource::query()->create(['code' => 'GEN-02', 'name' => 'Generator 2', 'type' => 'Diesel generator']),
    ]);
    saAssign('asset', $a->id);
    saAssign('asset', $b->id);
    $schedule = saSchedule('asset');
    $today = saToday($schedule);
    expect($today)->toHaveCount(2)->and($today->pluck('resource_id')->sort()->values()->all())->toBe(collect([$a->id, $b->id])->sort()->values()->all());
});

it('expects one reading per shift, met by an entry recorded in that shift', function () {
    [$morning, $night] = inTenant(fn () => [
        Shift::query()->create(['name' => 'Morning', 'starts_time' => '06:00', 'ends_time' => '14:00', 'active' => true, 'created_by' => $this->team['manager']->id]),
        Shift::query()->create(['name' => 'Night', 'starts_time' => '22:00', 'ends_time' => '06:00', 'active' => true, 'created_by' => $this->team['manager']->id]),
    ]);
    // Entries on this sheet say which shift they were recorded in.
    $this->post(p('sheets/'.$this->sheet->id.'/publish'), ['fields' => generatorFields(), 'recording' => ['mode' => 'scheduled', 'shifts' => 'optional']])->assertSessionHasNoErrors();
    $schedule = saSchedule('shift');
    $today = saToday($schedule);
    expect($today)->toHaveCount(2);

    saWrite('writer', extra: ['shift_id' => $morning->id]);
    $byShift = inTenant(fn () => ScheduleOccurrence::query()->whereIn('id', $today->pluck('id'))->get()->keyBy('shift_id'));
    expect($byShift[$morning->id]->status)->toBe('completed')->and($byShift[$night->id]->status)->toBe('open');
});

it('expects nothing outside the sheet effective days and refuses entries for them', function () {
    as_($this->team['manager'], 'logbook_manager');
    $this->put(p('sheets/'.$this->sheet->id), ['name' => 'GOP log', 'code' => 'GOP', 'review_required' => false, 'effective_from' => '2026-12-02'])
        ->assertSessionHasNoErrors();
    $schedule = saSchedule('shared');
    expect(saToday($schedule))->toHaveCount(0);

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p('entries'), [
        'sheet_id' => $this->sheet->id, 'occurred_at' => '2026-12-01T08:00', 'values' => generatorValues(),
        'idempotency_key' => (string) Str::uuid7(), 'submit' => true,
    ])->assertSessionHasErrors('occurred_at');
});

it('ends assignments without deleting them and refuses overlaps and strangers', function () {
    saAssign('user', (string) $this->team['writer']->id);
    $this->post(p('sheets/'.$this->sheet->id.'/assignments'), ['target_type' => 'user', 'target_id' => (string) $this->team['writer']->id])
        ->assertSessionHasErrors('target_id');
    $this->post(p('sheets/'.$this->sheet->id.'/assignments'), ['target_type' => 'user', 'target_id' => (string) Str::uuid()])
        ->assertSessionHasErrors('target_id');

    $row = inTenant(fn () => SheetAssignment::query()->firstOrFail());
    $this->post(p('assignments/'.$row->id.'/end'))->assertSessionHasNoErrors();
    $ended = inTenant(fn () => $row->fresh());
    expect($ended->ended_at)->not->toBeNull()->and(inTenant(fn () => SheetAssignment::query()->count()))->toBe(1);

    // Contributors cannot assign.
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p('sheets/'.$this->sheet->id.'/assignments'), ['target_type' => 'user', 'target_id' => (string) $this->team['other']->id])->assertForbidden();
});

it('starts every workspace with the brief categories and lets managers add and file logbooks under them', function () {
    $this->get(p('assignments'))->assertOk()->assertInertia(fn ($page) => $page->component('assignments/index')->has('categories', 16));
    $this->post(p('categories'), ['name' => 'Laboratory'])->assertSessionHasNoErrors();
    $this->post(p('categories'), ['name' => 'laboratory'])->assertSessionHasErrors('name');
    $lab = inTenant(fn () => LogCategory::query()->where('name', 'Laboratory')->firstOrFail());

    $this->put(p('logbooks/'.$this->logbook->id), ['name' => 'Equipment operations', 'category_id' => $lab->id])->assertSessionHasNoErrors();
    $this->get(p('logbooks?category='.$lab->id))->assertInertia(fn ($page) => $page->has('logbooks', 1)->where('logbooks.0.category', 'Laboratory'));
});
