<?php

use App\Logbook\Models\Entry;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Notification;
use App\Logbook\Models\SheetThreshold;
use Illuminate\Support\Str;

/*
 * ADR-0037 phase 4 (A7): warning and critical bands per sheet field, for
 * one asset, a type of asset or the whole sheet (most specific first), in
 * place of the field's normal range; and their automatic actions.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'FRZ-01', 'name' => 'Vaccine freezer', 'type' => 'Freezer'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'FRZ-02', 'name' => 'Food freezer', 'type' => 'Freezer'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'FRG-01', 'name' => 'Fridge', 'type' => 'Fridge'])->assertSessionHasNoErrors();
    [$this->vaccine, $this->food, $this->fridge] = inTenant(fn () => [
        LogResource::query()->where('code', 'FRZ-01')->sole(), LogResource::query()->where('code', 'FRZ-02')->sole(), LogResource::query()->where('code', 'FRG-01')->sole(),
    ]);
    $this->logbook = logbook('Cold chain');
    $this->post(p('logbooks/'.$this->logbook->id.'/sheets'), ['name' => 'Temperatures', 'code' => 'TMP', 'review_required' => false])->assertSessionHasNoErrors();
    $this->sheet = inTenant(fn () => LogSheet::query()->where('code', 'TMP')->sole());
    $this->post(p("sheets/{$this->sheet->id}/publish"), [
        'fields' => [
            ['name' => 'unit', 'label' => 'Unit', 'type' => 'resource', 'required' => true],
            // The field's own normal range: used where no threshold applies.
            ['name' => 'temp', 'label' => 'Temperature', 'type' => 'decimal', 'unit' => '°C', 'required' => true, 'expected_min' => 0, 'expected_max' => 8, 'raise_exception' => true],
        ],
        'recording' => ['mode' => 'on_demand', 'subject' => 'unit'],
    ])->assertSessionHasNoErrors();
    addMember($this->logbook, $this->team['writer']);
});

function tmpReading(LogResource $unit, string $temp)
{
    as_(test()->team['writer'], 'logbook_contributor');
    $key = (string) Str::uuid7();
    test()->post(p('entries'), [
        'sheet_id' => test()->sheet->id, 'occurred_at' => '2026-12-03T08:00', 'values' => ['unit' => $unit->id, 'temp' => $temp],
        'idempotency_key' => $key, 'submit' => true,
    ])->assertSessionHasNoErrors();

    return inTenant(fn () => LogException::query()->where('log_entry_id', Entry::query()->where('idempotency_key', $key)->value('id'))->first());
}

it('applies the most specific threshold, in place of the normal range', function () {
    // Freezers: -25 to -15 normal, critical above -10; the vaccine freezer is stricter.
    $this->post(p("sheets/{$this->sheet->id}/thresholds"), ['field' => 'temp', 'resource_type' => 'Freezer', 'warn_min' => -25, 'warn_max' => -15, 'critical_max' => -10])->assertSessionHasNoErrors();
    $this->post(p("sheets/{$this->sheet->id}/thresholds"), ['field' => 'temp', 'resource_id' => $this->vaccine->id, 'warn_min' => -25, 'warn_max' => -20, 'critical_max' => -18])->assertSessionHasNoErrors();
    $this->get(p("sheets/{$this->sheet->id}"))->assertInertia(fn ($page) => $page->has('thresholds', 2)->where('numberFields.0.value', 'temp'));

    // -20 on the food freezer is normal (its type's band), though outside the field's 0..8.
    expect(tmpReading($this->food, '-20'))->toBeNull();
    // -19 on the vaccine freezer is in its warning band: medium, no action.
    $warn = tmpReading($this->vaccine, '-19');
    expect($warn->band)->toBe('warning')->and($warn->severity)->toBe('medium')->and($warn->expected)->toBe('Normal band -25 to -20');
    // -17 is past its critical limit.
    $critical = tmpReading($this->vaccine, '-17');
    expect($critical->band)->toBe('critical')->and($critical->severity)->toBe('critical')->and($critical->title)->toBe('Critical reading: Temperature');
    // The fridge has no threshold: the field's normal range still applies.
    $fridge = tmpReading($this->fridge, '12');
    expect($fridge->band)->toBeNull()->and($fridge->expected)->toContain('Normal range');
});

it('takes the asset out of service, requests maintenance and tells people past a critical limit', function () {
    $this->post(p("sheets/{$this->sheet->id}/thresholds"), [
        'field' => 'temp', 'warn_max' => -15, 'critical_max' => -10, 'restrict' => 'out_of_service', 'maintenance' => true,
        'notify' => [$this->team['reviewer']->id],
    ])->assertSessionHasNoErrors();

    // Warning only: the actions wait for a critical reading.
    expect(tmpReading($this->vaccine, '-12')->restriction)->toBe('none');
    expect(inTenant(fn () => Maintenance::query()->count()))->toBe(0);

    $issue = tmpReading($this->vaccine, '-5');
    expect($issue->restriction)->toBe('out_of_service')
        ->and(inTenant(fn () => LogResource::query()->find($this->vaccine->id)->operational_status))->toBe('out_of_service');
    $record = inTenant(fn () => Maintenance::query()->sole());
    expect($record->resource_id)->toBe($this->vaccine->id)->and($record->priority)->toBe('urgent')
        ->and($record->description)->toContain($issue->reference);
    expect(inTenant(fn () => Notification::query()->where('user_id', $this->team['reviewer']->id)->where('event', 'exception.threshold')->count()))->toBe(1);
});

it('checks the bands and who may keep thresholds', function () {
    $post = fn (array $data) => $this->post(p("sheets/{$this->sheet->id}/thresholds"), ['field' => 'temp', ...$data]);
    $post([])->assertSessionHasErrors('warn_min');
    $post(['warn_min' => 5, 'warn_max' => 2])->assertSessionHasErrors('warn_max');
    $post(['warn_max' => 8, 'critical_max' => 6])->assertSessionHasErrors('critical_max');
    $this->post(p("sheets/{$this->sheet->id}/thresholds"), ['field' => 'unit', 'warn_max' => 1])->assertSessionHasErrors('field');
    $post(['warn_max' => 8])->assertSessionHasNoErrors();
    $id = inTenant(fn () => SheetThreshold::query()->sole()->id);
    $this->put(p("sheets/{$this->sheet->id}/thresholds/{$id}"), ['field' => 'temp', 'warn_max' => 9, 'active' => false])->assertSessionHasNoErrors();
    expect(inTenant(fn () => SheetThreshold::query()->sole()->active))->toBeFalse();

    as_($this->team['writer'], 'logbook_contributor');
    $this->delete(p("sheets/{$this->sheet->id}/thresholds/{$id}"))->assertForbidden();
});
