<?php

namespace App\Petrol;

use App\Support\Money;
use App\Support\Volume;
use Illuminate\Validation\ValidationException;

/**
 * How big a difference a station accepts before it becomes an exception.
 * A difference inside the tolerance is still recorded and shown; only an
 * exception needs someone to resolve it. Stored on stations.tolerances.
 *
 * Litres are millilitres, percentages are basis points (50 = 0.50 %), cash
 * is minor units per currency.
 */
final class Tolerances
{
    public const DEFAULTS = [
        'fuel_milli' => 2_000,
        'fuel_bps' => 50,
        'meter_gap_milli' => 0,
        'dip_milli' => 20_000,
        'dip_bps' => 50,
        'delivery_milli' => 20_000,
        'delivery_bps' => 50,
        'cash_minor' => [],
        'reversals_per_shift' => 3,
        // How much cash an attendant carries before the phone asks them to hand it in.
        'bag_minor' => [],
    ];

    /**
     * @param  array<string, mixed>  $values
     */
    private function __construct(private readonly array $values) {}

    /**
     * @param  array<string, mixed>|null  $stored
     */
    public static function from(?array $stored): self
    {
        return new self(array_replace(self::DEFAULTS, array_intersect_key($stored ?? [], self::DEFAULTS)));
    }

    /**
     * The settings form: litres and percentages as typed, cash per currency.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function fromInput(array $input): array
    {
        $milli = fn (string $key) => Volume::toMilli((string) ($input[$key] ?? '0'));
        $bps = function (string $key) use ($input): int {
            $value = (string) ($input[$key] ?? '0');
            if (preg_match('/^\d{1,2}(\.\d{1,2})?$/', $value) !== 1) {
                throw ValidationException::withMessages([$key => 'Enter a percentage up to two decimals.']);
            }

            return (int) round(((float) $value) * 100);
        };
        $perCurrency = function (string $key) use ($input): array {
            $values = [];
            foreach ((array) ($input[$key] ?? []) as $code => $amount) {
                $code = strtoupper((string) $code);
                if ($amount === null || $amount === '') {
                    continue;
                }
                $values[$code] = Money::toMinor((string) $amount, $code);
            }

            return $values;
        };
        $cash = $perCurrency('cash');

        return [
            'fuel_milli' => $milli('fuel_litres'),
            'fuel_bps' => $bps('fuel_percent'),
            'meter_gap_milli' => $milli('meter_gap_litres'),
            'dip_milli' => $milli('dip_litres'),
            'dip_bps' => $bps('dip_percent'),
            'delivery_milli' => $milli('delivery_litres'),
            'delivery_bps' => $bps('delivery_percent'),
            'cash_minor' => $cash,
            'reversals_per_shift' => max(0, (int) ($input['reversals_per_shift'] ?? 0)),
            'bag_minor' => $perCurrency('bag'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    /** Largest metered-vs-accounted difference a nozzle may show on a shift. */
    public function fuel(int $dispensedMilli): int
    {
        return max((int) $this->values['fuel_milli'], intdiv(abs($dispensedMilli) * (int) $this->values['fuel_bps'], 10_000));
    }

    public function meterGap(): int
    {
        return (int) $this->values['meter_gap_milli'];
    }

    public function dip(int $bookMilli): int
    {
        return max((int) $this->values['dip_milli'], intdiv(abs($bookMilli) * (int) $this->values['dip_bps'], 10_000));
    }

    public function delivery(int $declaredMilli): int
    {
        return max((int) $this->values['delivery_milli'], intdiv(abs($declaredMilli) * (int) $this->values['delivery_bps'], 10_000));
    }

    public function cash(string $currency): int
    {
        return (int) ($this->values['cash_minor'][strtoupper($currency)] ?? 0);
    }

    /** Cash an attendant may carry in this currency before handing it in; 0 = no limit. */
    public function bag(string $currency): int
    {
        return (int) ($this->values['bag_minor'][strtoupper($currency)] ?? 0);
    }

    public function reversalsPerShift(): int
    {
        return (int) $this->values['reversals_per_shift'];
    }
}
