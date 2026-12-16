<?php

namespace App\Procurement;

use App\Procurement\Models\Quotation;
use App\Procurement\Models\QuotationLine;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Sealed bid prices at rest (ADR-0044 Phase 4, the owner's choice: a
 * dedicated application key). While an event is sealed and unopened, an
 * offer's prices live only in quotations.sealed_payload, encrypted with the
 * procurement sealing key (config/procurement.php, outside the database);
 * the price columns hold 0. Opening the bids decrypts them back.
 *
 * This keeps prices from anyone holding only the database (a copy, a
 * backup, a reporting login). Someone with the server's environment can
 * still decrypt: that is the limit of an application key, stated, not hidden.
 */
final class SealedBids
{
    private const MONEY = ['subtotal_minor', 'discount_minor', 'tax_minor', 'delivery_minor', 'total_minor', 'total_base_minor'];

    public static function encrypter(): Encrypter
    {
        $key = (string) config('procurement.sealing_key');
        if ($key === '') {
            throw new RuntimeException('PROCUREMENT_SEALING_KEY is not set, so sealed bids cannot be stored. Make one with: php artisan key:generate --show');
        }
        $raw = fn (string $k) => str_starts_with($k, 'base64:') ? (string) base64_decode(substr($k, 7), true) : $k;

        return (new Encrypter($raw($key), 'aes-256-gcm'))
            ->previousKeys(array_map($raw, (array) config('procurement.sealing_previous_keys')));
    }

    /**
     * The prices of an offer as they stand.
     *
     * @return array{money: array<string, int>, lines: array<string, array{0: int, 1: int}>}
     */
    public static function prices(Quotation $quotation): array
    {
        return [
            'money' => array_map('intval', $quotation->only(self::MONEY)),
            'lines' => $quotation->lines()->get()->mapWithKeys(fn (QuotationLine $l) => [$l->id => [(int) $l->unit_price_minor, (int) $l->amount_minor]])->all(),
        ];
    }

    /** Encrypts the offer's prices into its payload and clears the price columns. */
    public static function seal(Quotation $quotation): void
    {
        $payload = self::encrypter()->encryptString((string) json_encode(self::prices($quotation)));
        $quotation->forceFill(['sealed_payload' => $payload, ...array_fill_keys(self::MONEY, 0)])->save();
        $quotation->lines()->update(['unit_price_minor' => 0, 'amount_minor' => 0]);
    }

    /** Restores the prices of a sealed offer (at opening). */
    public static function unseal(Quotation $quotation): void
    {
        if ($quotation->sealed_payload === null) {
            return;
        }
        $prices = self::read($quotation->sealed_payload);
        $quotation->forceFill([...$prices['money'], 'sealed_payload' => null])->save();
        foreach ($prices['lines'] as $lineId => [$unit, $amount]) {
            QuotationLine::query()->whereKey($lineId)->where('quotation_id', $quotation->id)->update(['unit_price_minor' => $unit, 'amount_minor' => $amount]);
        }
    }

    /**
     * @return array{money: array<string, int>, lines: array<string, array{0: int, 1: int}>}
     */
    public static function read(string $payload): array
    {
        $data = json_decode(self::encrypter()->decryptString($payload), true);
        if (! is_array($data) || ! isset($data['money'], $data['lines'])) {
            throw new RuntimeException('A sealed offer could not be read.');
        }

        return $data;
    }
}
