<?php

use App\Finance\Payroll\FixedPoint;

it('refuses anything but a decimal with up to two places', function (string $value) {
    expect(fn () => FixedPoint::hundredths($value))->toThrow(InvalidArgumentException::class);
})->with(['1.005', 'abc', '1e3', '.', '-', '1,000']);

it('reads decimals without going through a float, and writes hundredths back', function () {
    expect(FixedPoint::hundredths('0.29'))->toBe(29)
        ->and(FixedPoint::hundredths('1500.5'))->toBe(150_050)
        ->and(FixedPoint::hundredths(0.29))->toBe(29)
        ->and(FixedPoint::hundredths('-3.05'))->toBe(-305)
        ->and(FixedPoint::fromHundredths(725))->toBe('7.25')
        ->and(FixedPoint::fromHundredths(5))->toBe('0.05')
        ->and(FixedPoint::fromHundredths(-1750))->toBe('-17.50');
});

it('shares an amount out in integers, rounding half up', function () {
    expect(FixedPoint::share(3_100_000, 16, 31))->toBe(1_600_000)
        ->and(FixedPoint::share(1, 1, 2))->toBe(1)
        ->and(FixedPoint::share(-1, 1, 2))->toBe(-1)
        ->and(FixedPoint::share(100, 1, 3))->toBe(33);
});
