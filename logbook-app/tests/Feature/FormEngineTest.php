<?php

use App\Logbook\Fields;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogSheet;
use Illuminate\Support\Str;

/*
 * ADR-0037 phase 2 through the real routes: sections, checklist, rating,
 * signature, location, calculated fields, tables and rules are checked at
 * publish, cleaned on save, recomputed by the server, and raise exceptions.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->logbook = logbook('Fleet');
});

function vehicleFields(): array
{
    return [
        ['name' => 'trip', 'label' => 'Trip', 'type' => 'section'],
        ['name' => 'opening', 'label' => 'Opening km', 'type' => 'decimal', 'unit' => 'km', 'required' => true],
        ['name' => 'closing', 'label' => 'Closing km', 'type' => 'decimal', 'unit' => 'km', 'required' => true],
        ['name' => 'driven', 'label' => 'Distance', 'type' => 'calculated', 'unit' => 'km', 'expected_max' => '400',
            'calc' => ['op' => 'difference', 'fields' => ['closing', 'opening'], 'decimals' => 1]],
        ['name' => 'why', 'label' => 'Why so far', 'type' => 'text', 'rules' => [
            ['when' => ['all' => [['field' => 'driven', 'op' => 'gt', 'value' => '400']]], 'then' => 'require'],
        ]],
        ['name' => 'inspection', 'label' => 'Pre-trip checks', 'type' => 'checklist', 'required' => true, 'raise_exception' => true, 'exception_severity' => 'high',
            'items' => [['label' => 'Brakes'], ['label' => 'Tyres'], ['label' => 'Lights']]],
        ['name' => 'condition', 'label' => 'Condition', 'type' => 'rating', 'scale' => 5],
        ['name' => 'fuel', 'label' => 'Fuel bought', 'type' => 'table', 'max_rows' => 5, 'columns' => [
            ['name' => 'station', 'label' => 'Station', 'type' => 'text', 'required' => true],
            ['name' => 'litres', 'label' => 'Litres', 'type' => 'decimal', 'required' => true],
        ]],
        ['name' => 'litres', 'label' => 'Litres bought', 'type' => 'calculated', 'unit' => 'L', 'calc' => ['op' => 'sum', 'column' => ['table' => 'fuel', 'column' => 'litres'], 'decimals' => 2]],
        ['name' => 'where', 'label' => 'Where parked', 'type' => 'location'],
        ['name' => 'driver', 'label' => 'Driver signature', 'type' => 'signature', 'required' => true],
    ];
}

function vehicleSheet(): LogSheet
{
    return publishedSheet(test()->logbook, 'VEH', review: false, fields: vehicleFields());
}

function vehicleEntry(array $values, bool $submit = true)
{
    as_(test()->team['writer'], 'logbook_contributor');

    return test()->post(p('entries'), [
        'sheet_id' => test()->sheet->id, 'occurred_at' => now()->format('Y-m-d\TH:i'), 'values' => $values,
        'idempotency_key' => (string) Str::uuid7(), 'submit' => $submit,
    ]);
}

function goodTrip(array $overrides = []): array
{
    return [
        'opening' => '10250.4', 'closing' => '10388.25', 'inspection' => ['brakes' => 'pass', 'tyres' => 'pass', 'lights' => 'na'],
        'condition' => 4, 'fuel' => [['id' => 'row-1', 'station' => 'Juba Total', 'litres' => '30'], ['station' => 'Nimule', 'litres' => '12.5'], ['station' => '', 'litres' => '']],
        'where' => ['lat' => '4.8594', 'lng' => '31.5713', 'accuracy' => '8'], 'driver' => 'Grace  Poni', ...$overrides,
    ];
}

it('publishes the new types and marks the version as needing a newer phone', function () {
    $sheet = vehicleSheet();
    $fields = $sheet->publishedVersion->fields;
    expect(array_column($fields, 'type'))->toContain('section', 'calculated', 'checklist', 'rating', 'table', 'location', 'signature')
        ->and($fields[5]['items'][0])->toBe(['value' => 'brakes', 'label' => 'Brakes'])
        ->and(Fields::engine($fields))->toBe(2)
        ->and(Fields::engine(generatorFields()))->toBe(1);
});

it('refuses rules and calculations that read later fields, mix units or cannot compare', function () {
    test()->post(p("logbooks/{$this->logbook->id}/sheets"), ['name' => 'Bad', 'code' => 'BAD', 'review_required' => false])->assertSessionHasNoErrors();
    $sheet = inTenant(fn () => LogSheet::query()->where('code', 'BAD')->firstOrFail());
    $this->post(p("sheets/{$sheet->id}/publish"), ['fields' => [
        ['name' => 'a', 'label' => 'A', 'type' => 'text', 'rules' => [['when' => ['all' => [['field' => 'b', 'op' => 'eq', 'value' => 'x']]], 'then' => 'show']]],
        ['name' => 'b', 'label' => 'B', 'type' => 'text'],
        ['name' => 'km', 'label' => 'Km', 'type' => 'decimal', 'unit' => 'km'],
        ['name' => 'l', 'label' => 'Litres', 'type' => 'decimal', 'unit' => 'L'],
        ['name' => 'mix', 'label' => 'Mix', 'type' => 'calculated', 'calc' => ['op' => 'sum', 'fields' => ['km', 'l']]],
        ['name' => 'later', 'label' => 'Later', 'type' => 'calculated', 'calc' => ['op' => 'difference', 'fields' => ['km', 'z']]],
        ['name' => 'order', 'label' => 'Order', 'type' => 'text', 'rules' => [['when' => ['all' => [['field' => 'b', 'op' => 'gt', 'value' => '3']]], 'then' => 'show']]],
        ['name' => 'warn', 'label' => 'Warn', 'type' => 'text', 'rules' => [['when' => ['all' => [['field' => 'km', 'op' => 'gt', 'value' => '3']]], 'then' => 'warn']]],
        ['name' => 'rows', 'label' => 'Rows', 'type' => 'table', 'columns' => [['name' => 'pic', 'label' => 'Photo', 'type' => 'file']]],
        ['name' => 'z', 'label' => 'Z', 'type' => 'decimal'],
    ]])->assertSessionHasErrors([
        'fields.0.rules.0.when.0', 'fields.4.calc', 'fields.5.calc', 'fields.6.rules.0.when.0', 'fields.7.rules.0.message', 'fields.8.columns.0.type',
    ]);
});

it('saves an entry: calculates on the server, keeps row ids, drops empty rows and normalizes', function () {
    $this->sheet = vehicleSheet();
    // A client's own figure for a calculated field is ignored.
    vehicleEntry([...goodTrip(), 'driven' => '9999', 'litres' => '1'])->assertSessionHasNoErrors();
    $values = latestEntry()->values;
    expect($values['driven'])->toBe('137.9')
        ->and($values['litres'])->toBe('42.5')
        ->and($values['fuel'])->toHaveCount(2)
        ->and($values['fuel'][0])->toBe(['id' => 'row-1', 'station' => 'Juba Total', 'litres' => '30'])
        ->and($values['fuel'][1]['id'])->toBeString()->not->toBe('')
        ->and($values['where'])->toEqual(['lat' => 4.8594, 'lng' => 31.5713, 'accuracy' => 8])
        ->and($values['driver'])->toBe('Grace Poni')
        ->and($values)->not->toHaveKey('why')
        ->and(inTenant(fn () => LogException::query()->count()))->toBe(0);
});

it('requires by rule, every checklist item, and each row its required columns', function () {
    $this->sheet = vehicleSheet();
    vehicleEntry(goodTrip([
        'closing' => '10900', 'inspection' => ['brakes' => 'pass'], 'fuel' => [['station' => 'Juba Total']], 'condition' => 6,
    ]))->assertSessionHasErrors(['values.why', 'values.inspection', 'values.fuel.0.litres', 'values.condition']);
});

it('opens an exception for a failed checklist item, naming it', function () {
    $this->sheet = vehicleSheet();
    vehicleEntry(goodTrip(['inspection' => ['brakes' => 'fail', 'tyres' => 'pass', 'lights' => 'pass']]))->assertSessionHasNoErrors();
    $exception = inTenant(fn () => LogException::query()->firstOrFail());
    expect($exception->title)->toBe('Failed check: Pre-trip checks')
        ->and($exception->severity)->toBe('high')
        ->and($exception->recorded_value)->toBe('2 pass, 1 fail: Brakes');
});

it('flags a calculated value outside its normal range', function () {
    $this->sheet = vehicleSheet();
    vehicleEntry(goodTrip(['closing' => '10700', 'why' => 'Trip to Nimule']))->assertSessionHasNoErrors();
    $deviations = Fields::deviations($this->sheet->publishedVersion->fields, latestEntry()->values);
    expect($deviations)->toHaveCount(1)->and($deviations[0]['name'])->toBe('driven')->and($deviations[0]['direction'])->toBe('high');
});
