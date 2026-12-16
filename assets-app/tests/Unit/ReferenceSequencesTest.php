<?php

use App\Logbook\References;

/*
 * log_sequences.code is varchar(40). SQLite (the tests) ignores the
 * length, PostgreSQL refuses a longer code: check every sequence here.
 */
test('every reference sequence code fits log_sequences.code', function () {
    $codes = collect((new ReflectionClass(References::class))->getConstants())
        ->filter(fn ($v) => is_array($v) && isset($v['sequence']))->pluck('sequence');

    expect($codes)->not->toBeEmpty();
    foreach ($codes as $code) {
        expect(mb_strlen($code))->toBeLessThanOrEqual(40, "Sequence code {$code} is too long");
    }
});
