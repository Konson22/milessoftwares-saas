<?php

use App\Logbook\Exceptions;
use App\Logbook\MaintenancePlans;
use App\Logbook\Models\Entry;
use App\Logbook\Models\ExceptionEntry;
use App\Logbook\Models\Logbook;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Notification;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\RentalParty;
use App\Logbook\Models\Schedule;
use App\Logbook\Models\ScheduleOccurrence;
use App\Logbook\Models\SessionEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * ADR-0037 phase 6: the brief's mandatory end-to-end acceptance scenarios
 * (§45, A to K), each driven through the same routes people use. One test
 * per scenario, named after it.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 00:05:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
});

/** A sheet in a new logbook, published with these fields and recording settings. */
function accSheet(string $code, array $fields, array $recording = ['mode' => 'on_demand'], bool $review = false, string $logbook = 'Operations'): LogSheet
{
    as_(test()->team['manager'], 'logbook_manager');
    $book = inTenant(fn () => Logbook::query()->where('name', $logbook)->first()) ?? logbook($logbook);
    test()->post(p("logbooks/{$book->id}/sheets"), ['name' => "{$code} sheet", 'code' => $code, 'review_required' => $review])->assertSessionHasNoErrors();
    $sheet = inTenant(fn () => LogSheet::query()->where('code', $code)->sole());
    test()->post(p("sheets/{$sheet->id}/publish"), ['fields' => $fields, 'recording' => $recording])->assertSessionHasNoErrors();
    foreach (['writer', 'other'] as $who) {
        addMember($book, test()->team[$who]);
    }
    addMember($book, test()->team['reviewer'], 'reviewer');

    return inTenant(fn () => $sheet->fresh());
}

function accAsset(string $code, string $type): LogResource
{
    as_(test()->team['manager'], 'logbook_manager');
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} unit", 'type' => $type])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

/** Writes and submits an entry as someone; returns it. */
function accWrite(LogSheet $sheet, array $values, string $at, string $who = 'writer', array $more = []): Entry
{
    as_(test()->team[$who], 'logbook_contributor');
    $key = (string) Str::uuid7();
    test()->post(p('entries'), ['sheet_id' => $sheet->id, 'occurred_at' => $at, 'values' => $values, 'idempotency_key' => $key, 'submit' => true, ...$more])
        ->assertSessionHasNoErrors();
    as_(test()->team['manager'], 'logbook_manager');

    return inTenant(fn () => Entry::query()->where('idempotency_key', $key)->sole());
}

function accSchedule(LogSheet $sheet, array $data): Schedule
{
    as_(test()->team['manager'], 'logbook_manager');
    test()->post(p("sheets/{$sheet->id}/schedules"), [
        'frequency' => 'daily', 'late_minutes' => 60, 'timezone' => 'UTC', 'starts_on' => '2026-12-01', 'completion' => 'submitted', ...$data,
    ])->assertSessionHasNoErrors();

    return inTenant(fn () => Schedule::query()->where('log_sheet_id', $sheet->id)->latest('created_at')->firstOrFail());
}

it('A: a general-purpose logbook works without any asset: assigned, submitted, reviewed', function () {
    $sheet = accSheet('ACT', [
        ['name' => 'activity_date', 'label' => 'Activity date', 'type' => 'date', 'required' => true],
        ['name' => 'description', 'label' => 'What was done', 'type' => 'textarea', 'required' => true],
    ], ['mode' => 'scheduled'], review: true);
    $this->post(p("sheets/{$sheet->id}/assignments"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
    $schedule = accSchedule($sheet, ['opens_time' => '08:00', 'due_time' => '17:00']);
    $this->artisan('logbook:operations')->assertSuccessful();

    $this->travelTo('2026-12-01 10:00:00');
    $entry = accWrite($sheet, ['activity_date' => '2026-12-01', 'description' => 'Cleared the store room'], '2026-12-01T10:00');
    expect($entry->status)->toBe('submitted')->and($entry->resource_id)->toBeNull();

    as_($this->team['reviewer'], 'logbook_reviewer');
    $this->post(p("entries/{$entry->id}/review"), ['decision' => 'reviewed', 'revision' => 1])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $entry->fresh()->status))->toBe('reviewed')
        ->and(inTenant(fn () => ScheduleOccurrence::query()->where('schedule_id', $schedule->id)->sole()->status))->toBe('completed')
        ->and(inTenant(fn () => LogResource::query()->count()))->toBe(0);
});

it('B: cold room readings every two hours, an abnormal one raises its issue, history and gaps are reviewed', function () {
    $room = accAsset('CR-01', 'Cold room');
    $sheet = accSheet('TMP', [
        ['name' => 'unit', 'label' => 'Room', 'type' => 'resource', 'required' => true],
        ['name' => 'temp', 'label' => 'Temperature', 'type' => 'decimal', 'unit' => '°C', 'required' => true],
    ], ['mode' => 'scheduled', 'subject' => 'unit']);
    $this->post(p("sheets/{$sheet->id}/thresholds"), ['field' => 'temp', 'warn_min' => 2, 'warn_max' => 8, 'critical_max' => 12])->assertSessionHasNoErrors();
    $schedule = accSchedule($sheet, ['frequency' => 'hourly', 'interval' => 2, 'opens_time' => '07:30', 'due_time' => '08:00', 'late_minutes' => 30]);
    expect(count($schedule->times))->toBe(12);
    $this->artisan('logbook:operations')->assertSuccessful();

    $this->travelTo('2026-12-01 08:00:00');
    accWrite($sheet, ['unit' => $room->id, 'temp' => '5'], '2026-12-01T07:50');
    $this->travelTo('2026-12-01 10:00:00');
    $abnormal = accWrite($sheet, ['unit' => $room->id, 'temp' => '13.5'], '2026-12-01T09:55');
    $issue = inTenant(fn () => LogException::query()->where('log_entry_id', $abnormal->id)->sole());
    expect($issue->severity)->toBe('critical')->and($issue->band)->toBe('critical')->and($issue->resource_id)->toBe($room->id);

    // Nothing more that day: the rest are missed once their windows close.
    $this->travelTo('2026-12-02 01:00:00');
    $this->artisan('logbook:operations')->assertSuccessful();
    $day = inTenant(fn () => ScheduleOccurrence::query()->where('schedule_id', $schedule->id)->whereDate('occurs_on', '2026-12-01')->get());
    expect($day->where('status', 'completed')->count())->toBe(2)->and($day->where('status', 'missed')->count())->toBe(10);

    $this->get(p('reports')."?view=calendar&month=2026-12&sheet={$sheet->id}")->assertInertia(fn ($page) => $page
        ->where('calendar.days.0.entries', 2)->where('calendar.days.0.exceptions', 1)->where('calendar.days.0.missed', 10));
    $this->get(p('reports')."?view=measurement&field=temp&sheet={$sheet->id}")->assertInertia(fn ($page) => $page
        ->has('measurement.points', 2)->where('measurement.points.1.band', 'critical'));
});

it('C: a generator session with readings and observations gives its duration and usage, and its maintenance falls due', function () {
    $gen = accAsset('GEN-01', 'Generator');
    $sheet = accSheet('GOP', [
        ['name' => 'generator', 'label' => 'Generator', 'type' => 'resource', 'required' => true],
        ['name' => 'hours_start', 'label' => 'Hours at start', 'type' => 'decimal', 'required' => true],
        ['name' => 'hours_end', 'label' => 'Hours at end', 'type' => 'decimal', 'required' => false],
    ], ['mode' => 'event', 'subject' => 'generator', 'activity' => ['measure' => 'hour_meter', 'resource_field' => 'generator', 'start_field' => 'hours_start', 'end_field' => 'hours_end']]);
    $this->post(p("resources/{$gen->id}/maintenance-plans"), ['title' => '250 h service', 'interval_usage' => 250, 'usage_measure' => 'hour_meter', 'last_done_reading' => 0])
        ->assertSessionHasNoErrors();

    // The operator starts with the opening reading.
    $this->travelTo('2026-12-01 06:00:00');
    as_($this->team['writer'], 'logbook_contributor');
    $key = (string) Str::uuid7();
    $this->post(p('entries'), ['sheet_id' => $sheet->id, 'occurred_at' => '2026-12-01T06:00', 'activity_started_at' => '2026-12-01T06:00',
        'values' => ['generator' => $gen->id, 'hours_start' => '245'], 'idempotency_key' => $key, 'submit' => false])->assertSessionHasNoErrors();
    $session = inTenant(fn () => Entry::query()->where('idempotency_key', $key)->sole());
    $this->travelTo('2026-12-01 08:00:00');
    $this->post(p("entries/{$session->id}/session-events"), ['type' => 'note', 'note' => 'Load steady, no smoke'])->assertSessionHasNoErrors();
    $this->post(p("entries/{$session->id}/session-events"), ['type' => 'reading', 'field' => 'hours_start', 'value' => '247'])->assertSessionHasNoErrors();

    // And completes it with the closing reading.
    $this->travelTo('2026-12-01 12:00:00');
    $this->put(p("entries/{$session->id}"), ['occurred_at' => '2026-12-01T06:00', 'activity_started_at' => '2026-12-01T06:00', 'activity_ended_at' => '2026-12-01T12:00',
        'values' => ['generator' => $gen->id, 'hours_start' => '245', 'hours_end' => '251'], 'submit' => true, 'base_revision' => 0])->assertSessionHasNoErrors();
    $done = inTenant(fn () => $session->fresh());
    expect($done->status)->toBe('finalized')
        ->and((float) $done->calculation['quantity'])->toBe(6.0)->and($done->calculation['unit'])->toBe('h')
        ->and(inTenant(fn () => SessionEvent::query()->where('log_entry_id', $session->id)->count()))->toBe(2);

    // 251 h on the meter is past the 250 h service: the plan opens its record.
    as_($this->team['manager'], 'logbook_manager');
    expect(inTenant(fn () => MaintenancePlans::generate()))->toBe(1)
        ->and(inTenant(fn () => Maintenance::query()->sole()->resource_id))->toBe($gen->id);
});

it('D: a driver\'s daily vehicle report reads the day\'s trips and fuel, and links the defect already open', function () {
    $car = accAsset('VEH-01', 'Vehicle');
    $trips = accSheet('TRP', [
        ['name' => 'vehicle', 'label' => 'Vehicle', 'type' => 'resource', 'required' => true],
        ['name' => 'odo_start', 'label' => 'Odometer at start', 'type' => 'decimal', 'required' => true],
        ['name' => 'odo_end', 'label' => 'Odometer at end', 'type' => 'decimal', 'required' => false],
        ['name' => 'refill', 'label' => 'Fuel added (L)', 'type' => 'decimal', 'required' => false],
    ], ['mode' => 'event', 'subject' => 'vehicle', 'activity' => ['measure' => 'odometer', 'resource_field' => 'vehicle', 'start_field' => 'odo_start', 'end_field' => 'odo_end', 'refill_field' => 'refill']]);
    $brakes = ['name' => 'brakes', 'label' => 'Brakes', 'type' => 'select_one', 'required' => true,
        'choices' => [['value' => 'good', 'label' => 'Good'], ['value' => 'defective', 'label' => 'Defective']], 'exception_values' => ['defective']];
    $inspection = accSheet('INS', [['name' => 'vehicle', 'label' => 'Vehicle', 'type' => 'resource', 'required' => true], $brakes], ['mode' => 'on_demand', 'subject' => 'vehicle']);
    $daily = accSheet('DRV', [
        ['name' => 'vehicle', 'label' => 'Vehicle', 'type' => 'resource', 'required' => true],
        ['name' => 'brake_check', ...array_diff_key($brakes, ['name' => 1]), 'exception_restriction' => 'out_of_service'],
        ['name' => 'remarks', 'label' => 'Remarks', 'type' => 'textarea', 'required' => false],
    ], ['mode' => 'on_demand', 'subject' => 'vehicle', 'day_summary' => true]);

    // Morning: the inspection notes soft brakes; two trips, one refuel.
    $morning = accWrite($inspection, ['vehicle' => $car->id, 'brakes' => 'defective'], '2026-12-01T06:30');
    $issue = inTenant(fn () => LogException::query()->where('log_entry_id', $morning->id)->sole());
    expect($issue->restriction)->toBe('none');
    $this->travelTo('2026-12-01 18:00:00');
    accWrite($trips, ['vehicle' => $car->id, 'odo_start' => '10000', 'odo_end' => '10085', 'refill' => '40'], '2026-12-01T07:00',
        more: ['activity_started_at' => '2026-12-01T07:00', 'activity_ended_at' => '2026-12-01T09:00']);
    accWrite($trips, ['vehicle' => $car->id, 'odo_start' => '10085', 'odo_end' => '10120'], '2026-12-01T13:00',
        more: ['activity_started_at' => '2026-12-01T13:00', 'activity_ended_at' => '2026-12-01T15:00']);

    // Evening: the driver's daily report, brakes still defective.
    $report = accWrite($daily, ['vehicle' => $car->id, 'brake_check' => 'defective', 'remarks' => 'Brakes soft all day'], '2026-12-01T18:00');
    $day = $report->calculation['day'];
    expect($day['date'])->toBe('2026-12-01')->and($day['trips'])->toBe(2)->and($day['km'])->toEqual(120)
        ->and($day['odometer_start'])->toEqual(10000)->and($day['odometer_end'])->toEqual(10120)
        ->and($day['refill_l'])->toEqual(40)->and($day['records'])->toHaveCount(2)
        ->and(collect($day['open_issues'])->pluck('reference')->all())->toBe([$issue->reference]);

    // No second trip, fuel or issue record: the defect is linked to the open issue, which now takes the vehicle off the road.
    expect(inTenant(fn () => Entry::query()->where('log_sheet_id', $trips->id)->count()))->toBe(2)
        ->and(inTenant(fn () => LogException::query()->count()))->toBe(1)
        ->and(inTenant(fn () => ExceptionEntry::query()->where('exception_id', $issue->id)->pluck('log_entry_id')->all()))->toBe([$report->id])
        ->and(inTenant(fn () => $issue->fresh()->restriction))->toBe('out_of_service')
        ->and(inTenant(fn () => $car->fresh()->operational_status))->toBe('out_of_service');
    // Those who manage the issue hear of it, by email: it now takes the vehicle off the road.
    $again = inTenant(fn () => Notification::query()->where('event', 'exception.reported_again')->get());
    expect($again->pluck('user_id')->map(fn ($u) => (string) $u)->all())->toContain((string) $this->team['manager']->id)
        ->and($again->first()->title)->toBe("{$issue->reference} reported again: Out of service");
    // Sent again (a resubmission): still one link.
    inTenant(fn () => Exceptions::fromSubmission($report->fresh()));
    expect(inTenant(fn () => ExceptionEntry::query()->count()))->toBe(1);

    $this->get(p("exceptions/{$issue->id}"))->assertInertia(fn ($page) => $page->where('exception.reportedAgain.0.id', $report->id));
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("entries/{$report->id}"))->assertInertia(fn ($page) => $page->where('entry.day.trips', 2));
    // The phone reads it too, online.
    $this->actingAsAppMember('acme', rolePermissions('logbook_contributor'), user: $this->team['writer']);
    Cache::flush();
    $this->getJson($this->workspaceUrl('acme', "api/v1/entries/{$report->id}"))->assertOk()->assertJsonPath('day.trips', 2)->assertJsonPath('day.km', 120);
});

it('E: repeating rows are checked row by row, totalled, and printed as a table', function () {
    $sheet = accSheet('RUN', [
        ['name' => 'intervals', 'label' => 'Operating intervals', 'type' => 'table', 'min_rows' => 1, 'max_rows' => 20, 'columns' => [
            ['name' => 'equipment', 'label' => 'Equipment', 'type' => 'text', 'required' => true],
            ['name' => 'hours', 'label' => 'Hours', 'type' => 'decimal', 'min' => '0', 'max' => '24'],
        ]],
        ['name' => 'total', 'label' => 'Total hours', 'type' => 'calculated', 'unit' => 'h', 'calc' => ['op' => 'sum', 'column' => ['table' => 'intervals', 'column' => 'hours'], 'decimals' => 1]],
    ]);
    $rows = [['id' => 'r1', 'equipment' => 'Pump A', 'hours' => '3.5'], ['id' => 'r2', 'equipment' => 'Pump B', 'hours' => '30']];

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p('entries'), ['sheet_id' => $sheet->id, 'occurred_at' => '2026-12-01T09:00', 'values' => ['intervals' => $rows],
        'idempotency_key' => (string) Str::uuid7(), 'submit' => true])->assertSessionHasErrors();

    $rows[1]['hours'] = '4';
    $rows[] = ['id' => 'r3', 'equipment' => 'Pump C', 'hours' => '2.25'];
    // A total sent by the client is ignored: the server works it out.
    $entry = accWrite($sheet, ['intervals' => $rows, 'total' => '999'], '2026-12-01T09:00');
    expect($entry->values['total'])->toBe('9.8')->and($entry->values['intervals'])->toHaveCount(3);

    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("entries/{$entry->id}/pdf"))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get(p("entries/{$entry->id}"))->assertInertia(fn ($page) => $page->where('entry.answers.0.table.rows.2.cells.0', 'Pump C'));
});

it('F: five people share one departmental inspection: one completes it, nobody else is missing it', function () {
    $sheet = accSheet('DIN', [['name' => 'ok', 'label' => 'Area safe', 'type' => 'yes_no', 'required' => true]], ['mode' => 'scheduled']);
    $book = inTenant(fn () => Logbook::query()->where('name', 'Operations')->sole());
    foreach (['viewer', 'auditor'] as $who) {
        addMember($book, $this->team[$who]);
    }
    foreach (['writer', 'other', 'reviewer', 'viewer', 'auditor'] as $who) {
        $this->post(p("sheets/{$sheet->id}/assignments"), ['target_type' => 'user', 'target_id' => $this->team[$who]->id])->assertSessionHasNoErrors();
    }
    $schedule = accSchedule($sheet, ['opens_time' => '07:00', 'due_time' => '09:00', 'responsibility' => 'shared']);
    $this->artisan('logbook:operations')->assertSuccessful();
    expect(inTenant(fn () => ScheduleOccurrence::query()->where('schedule_id', $schedule->id)->count()))->toBe(1);

    $this->travelTo('2026-12-01 08:00:00');
    accWrite($sheet, ['ok' => 'yes'], '2026-12-01T08:00', 'other');
    $this->travelTo('2026-12-01 12:00:00');
    $this->artisan('logbook:operations')->assertSuccessful();
    $occurrences = inTenant(fn () => ScheduleOccurrence::query()->where('schedule_id', $schedule->id)->whereDate('occurs_on', '2026-12-01')->get());
    expect($occurrences)->toHaveCount(1)->and($occurrences[0]->status)->toBe('completed')
        ->and(inTenant(fn () => Notification::query()->where('event', 'schedule.missed')->count()))->toBe(0);
});

it('G: a new version leaves earlier entries on theirs, and reports still read both', function () {
    $sheet = accSheet('VER', [['name' => 'litres', 'label' => 'Litres', 'type' => 'decimal', 'required' => true]]);
    $first = accWrite($sheet, ['litres' => '40'], '2026-12-01T08:00');

    $this->post(p("sheets/{$sheet->id}/publish"), ['fields' => [
        ['name' => 'litres', 'label' => 'Fuel added', 'type' => 'decimal', 'required' => true],
        ['name' => 'pump', 'label' => 'Pump used', 'type' => 'text', 'required' => false],
    ], 'recording' => ['mode' => 'on_demand']])->assertSessionHasNoErrors();
    $second = accWrite($sheet, ['litres' => '25', 'pump' => 'P2'], '2026-12-01T09:00');

    [$v1, $v2] = inTenant(fn () => [$first->fresh()->version->version, $second->fresh()->version->version]);
    expect($v1)->toBe(1)->and($v2)->toBe(2);
    $this->get(p('reports')."?view=overview&sheet={$sheet->id}")->assertInertia(fn ($page) => $page
        ->where('numbers.0.name', 'litres')->where('numbers.0.label', 'Fuel added')->where('numbers.0.count', 2));
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("entries/{$first->id}"))->assertInertia(fn ($page) => $page->where('entry.answers.0.label', 'Litres'));
});

it('H: an entry written offline keeps its rules and calculations, syncs, and is never made twice', function () {
    $sheet = accSheet('OFF', [
        ['name' => 'opening', 'label' => 'Opening km', 'type' => 'decimal', 'unit' => 'km', 'required' => true],
        ['name' => 'closing', 'label' => 'Closing km', 'type' => 'decimal', 'unit' => 'km', 'required' => true],
        ['name' => 'driven', 'label' => 'Driven', 'type' => 'calculated', 'unit' => 'km', 'calc' => ['op' => 'difference', 'fields' => ['closing', 'opening'], 'decimals' => 1]],
        ['name' => 'fault', 'label' => 'Fault found', 'type' => 'yes_no', 'required' => true],
        ['name' => 'what', 'label' => 'What fault', 'type' => 'text', 'required' => false,
            'rules' => [['when' => ['all' => [['field' => 'fault', 'op' => 'eq', 'value' => 'yes']]], 'then' => 'show']]],
    ]);
    $this->actingAsAppMember('acme', rolePermissions('logbook_contributor'), user: $this->team['writer']);
    Cache::flush();
    $body = [
        'id' => (string) Str::uuid7(), 'sheet_id' => $sheet->id, 'version_id' => $sheet->published_version_id,
        'occurred_at' => '2026-12-01T07:00:00+00:00', 'submit' => true,
        // Hidden by its rule (no fault): its answer is dropped. The phone's figure is checked again.
        'values' => ['opening' => '10250.4', 'closing' => '10388.25', 'driven' => '1', 'fault' => 'no', 'what' => 'stale answer'],
    ];
    $url = $this->workspaceUrl('acme', 'api/v1/entries');
    $first = $this->postJson($url, $body)->assertCreated()->json();
    // The connection dropped before the answer came: the phone sends it again.
    $again = $this->postJson($url, $body)->assertSuccessful()->json();
    expect($again['id'])->toBe($first['id'])
        ->and(inTenant(fn () => Entry::query()->where('log_sheet_id', $sheet->id)->count()))->toBe(1);
    $entry = inTenant(fn () => Entry::query()->findOrFail($first['id']));
    expect($entry->values['driven'])->toBe('137.9')->and($entry->values)->not->toHaveKey('what')->and($entry->status)->toBe('finalized');
});

it('I: a critical braking defect takes the vehicle out of service; a correction cannot lift it, clearance can', function () {
    $car = accAsset('VEH-01', 'Vehicle');
    $sheet = accSheet('VIN', [
        ['name' => 'vehicle', 'label' => 'Vehicle', 'type' => 'resource', 'required' => true],
        ['name' => 'brakes', 'label' => 'Brakes', 'type' => 'select_one', 'required' => true,
            'choices' => [['value' => 'good', 'label' => 'Good'], ['value' => 'defective', 'label' => 'Defective']],
            'exception_values' => ['defective'], 'exception_severity' => 'critical', 'exception_restriction' => 'out_of_service'],
    ], ['mode' => 'on_demand', 'subject' => 'vehicle'], review: true);
    $inspection = accWrite($sheet, ['vehicle' => $car->id, 'brakes' => 'defective'], '2026-12-01T07:00');
    $defect = inTenant(fn () => LogException::query()->where('log_entry_id', $inspection->id)->sole());
    expect($defect->severity)->toBe('critical')->and($defect->restriction)->toBe('out_of_service')
        ->and(inTenant(fn () => $car->fresh()->operational_status))->toBe('out_of_service');

    // The driver asks to correct the inspection to "good": the restriction stays.
    as_($this->team['reviewer'], 'logbook_reviewer');
    $this->post(p("entries/{$inspection->id}/review"), ['decision' => 'reviewed', 'revision' => 1])->assertSessionHasNoErrors();
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("entries/{$inspection->id}/correction"), ['reason' => 'Wrong answer picked'])->assertSessionHasNoErrors();
    $this->put(p("entries/{$inspection->id}"), ['occurred_at' => '2026-12-01T07:00', 'values' => ['vehicle' => $car->id, 'brakes' => 'good'], 'submit' => true,
        'base_revision' => inTenant(fn () => $inspection->fresh()->revision)])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $car->fresh()->operational_status))->toBe('out_of_service')
        ->and(inTenant(fn () => $defect->fresh()->restricts()))->toBeTrue();

    // Only an authorised clearance after the fix brings it back: resolved by one person, cleared by another.
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("exceptions/{$defect->id}/clear"), ['clearance_note' => 'Looks fine'])->assertForbidden();
    as_($this->team['reviewer'], 'logbook_supervisor');
    $this->post(p("exceptions/{$defect->id}/resolve"), ['resolution_notes' => 'Pads and discs replaced'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $car->fresh()->operational_status))->toBe('out_of_service');
    $this->post(p("exceptions/{$defect->id}/clear"), ['clearance_note' => 'I fixed it'])->assertSessionHasErrors();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("exceptions/{$defect->id}/clear"), ['clearance_note' => 'Pads and discs replaced, road-tested'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $car->fresh()->operational_status))->toBe('available');
});

it('J: an excavator hired in gets operating readings and daily records linked to the asset and its agreement, with no money', function () {
    $excavator = accAsset('EXC-01', 'Excavator');
    $this->post(p('rental-parties'), ['name' => 'Plant Hire Ltd', 'kind' => 'provider'])->assertSessionHasNoErrors();
    $party = inTenant(fn () => RentalParty::query()->where('name', 'Plant Hire Ltd')->sole());
    $this->post(p('rentals'), ['direction' => 'inbound', 'party_id' => $party->id, 'resource_ids' => [$excavator->id],
        'starts_at' => now()->subHour()->format('Y-m-d\TH:i'), 'ends_at' => now()->addDays(14)->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
    $deal = inTenant(fn () => RentalAgreement::query()->sole());
    $this->post(p("rentals/{$deal->id}/reserve"))->assertSessionHasNoErrors();
    $item = inTenant(fn () => RentalItem::query()->where('agreement_id', $deal->id)->sole());
    $this->post(p("rentals/{$deal->id}/items/{$item->id}/handover"), ['condition' => 'good', 'reading_measure' => 'hour_meter', 'opening_reading' => '3400'])->assertSessionHasNoErrors();

    $sheet = accSheet('EXR', [
        ['name' => 'machine', 'label' => 'Machine', 'type' => 'resource', 'required' => true],
        ['name' => 'hours_start', 'label' => 'Hours at start', 'type' => 'decimal', 'required' => false],
        ['name' => 'hours_end', 'label' => 'Hours at end', 'type' => 'decimal', 'required' => false],
        ['name' => 'agreement', 'label' => 'Agreement', 'type' => 'reference', 'refers_to' => 'rental', 'required' => false],
        ['name' => 'work', 'label' => 'Work done', 'type' => 'textarea', 'required' => false],
    ], ['mode' => 'event', 'subject' => 'machine', 'activity' => ['measure' => 'hour_meter', 'resource_field' => 'machine', 'start_field' => 'hours_start', 'end_field' => 'hours_end']]);

    // Started from the rental item: asset, opening reading and agreement filled in.
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('entries/new')."?context=rental_item:{$item->id}&sheet={$sheet->id}")->assertInertia(fn ($page) => $page
        ->where('values.machine', $excavator->id)->where('values.hours_start', '3400')->where('values.agreement', $deal->reference));
    $entry = accWrite($sheet, ['machine' => $excavator->id, 'hours_start' => '3400', 'hours_end' => '3407.5', 'agreement' => $deal->reference, 'work' => 'Trenching, plot 4'],
        '2026-12-01T07:00', more: ['activity_started_at' => '2026-12-01T07:00', 'activity_ended_at' => '2026-12-01T15:00', 'context_type' => 'rental_item', 'context_id' => $item->id]);
    expect($entry->context_type)->toBe('rental_item')->and($entry->resource_id)->toBe($excavator->id)
        ->and((float) $entry->calculation['quantity'])->toBe(7.5);

    as_($this->team['manager'], 'logbook_manager');
    $this->get(p("rentals/{$deal->id}"))->assertInertia(fn ($page) => $page->where("itemEntries.{$item->id}.0.id", $entry->id));
    $page = json_decode(json_encode($this->get(p("rentals/{$deal->id}"))->viewData('page')), true);
    $keys = [];
    array_walk_recursive($page['props'], function ($v, $k) use (&$keys) {
        $keys[] = (string) $k;
    });
    expect(collect($keys)->filter(fn ($k) => preg_match('/amount|price|charge|deposit|invoice|payment/i', $k))->all())->toBe([]);
});

it('K: a missed reading is notified to its supervisor, and a later entry never erases the lateness', function () {
    $room = accAsset('FRG-01', 'Fridge');
    $sheet = accSheet('FRG', [
        ['name' => 'unit', 'label' => 'Fridge', 'type' => 'resource', 'required' => true],
        ['name' => 'temp', 'label' => 'Temperature', 'type' => 'decimal', 'required' => true],
    ], ['mode' => 'scheduled', 'subject' => 'unit']);
    $schedule = accSchedule($sheet, ['opens_time' => '07:00', 'due_time' => '08:00', 'late_minutes' => 30, 'responsible_id' => $this->team['writer']->id]);
    $this->artisan('logbook:operations')->assertSuccessful();

    $this->travelTo('2026-12-01 09:00:00');
    $this->artisan('logbook:operations')->assertSuccessful();
    $occurrence = inTenant(fn () => ScheduleOccurrence::query()->where('schedule_id', $schedule->id)->whereDate('occurs_on', '2026-12-01')->sole());
    expect($occurrence->status)->toBe('missed');
    $this->artisan('logbook:operations')->assertSuccessful();
    $told = inTenant(fn () => Notification::query()->where('event', 'schedule.missed')->pluck('user_id')->map(fn ($u) => (string) $u)->all());
    // The schedule's manager (who set it) and the person responsible.
    expect($told)->toContain((string) $this->team['manager']->id, (string) $this->team['writer']->id);

    // The reading comes in afterwards, saying 07:45: recorded as written, and the occurrence is late, never on time.
    $late = accWrite($sheet, ['unit' => $room->id, 'temp' => '6'], '2026-12-01T07:45');
    $filled = inTenant(fn () => $occurrence->fresh());
    expect($late->status)->toBe('finalized')->and($late->occurred_at->toIso8601String())->toBe('2026-12-01T07:45:00+00:00')
        ->and($filled->status)->toBe('late')->and($filled->timeliness)->toBe('late')->and($filled->log_entry_id)->toBe($late->id);
    $this->get(p('reports')."?view=calendar&month=2026-12&sheet={$sheet->id}")->assertInertia(fn ($page) => $page->where('calendar.days.0.missed', 0));
});
