<?php

use App\Logbook\FormLogic;

/*
 * ADR-0037: the shared table of rule and calculation cases. The phone runs
 * the same file (logbook-mobile-app/src/logbook/form-logic.test.ts), so the
 * server and the phone cannot drift apart.
 */

$cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/form-logic.json'), true, flags: JSON_THROW_ON_ERROR)['cases'];

it('agrees with the case table', function (array $case) {
    $result = FormLogic::evaluate($case['fields'], $case['values']);
    foreach (['visible', 'required'] as $key) {
        foreach ($case['expect'][$key] ?? [] as $name => $expected) {
            expect($result[$key][$name] ?? null)->toBe($expected, "{$key}.{$name}");
        }
    }
    foreach ($case['expect']['warnings'] ?? [] as $name => $expected) {
        expect($result['warnings'][$name] ?? null)->toBe($expected, "warnings.{$name}");
    }
    foreach ($case['expect']['errors'] ?? [] as $name => $expected) {
        expect($result['errors'][$name] ?? null)->toBe($expected, "errors.{$name}");
    }
    foreach ($case['expect']['values'] ?? [] as $name => $expected) {
        expect($result['values'][$name] ?? null)->toBe($expected, "values.{$name}");
    }
})->with(array_combine(array_column($cases, 'name'), array_map(fn ($c) => [$c], $cases)));
