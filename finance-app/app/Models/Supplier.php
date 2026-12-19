<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Someone the organization buys from. Created here, or from a product's
 * supplier bill (then keyed by the product's own supplier id).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $source_app
 * @property string|null $source_supplier_id
 * @property string|null $email
 * @property string|null $phone
 * @property int|null $payment_terms_days a bill without a due date is due this many days after its date
 * @property array{bank?: string, account_name?: string, account_number?: string}|null $bank_details where the supplier is paid; encrypted
 */
class Supplier extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    /** The account number with all but its last four characters hidden, for screens. */
    public function maskedAccountNumber(): ?string
    {
        $number = $this->bank_details['account_number'] ?? null;

        return $number === null ? null : str_repeat('•', max(strlen($number) - 4, 0)).substr($number, -4);
    }

    protected function casts(): array
    {
        return ['payment_terms_days' => 'integer', 'bank_details' => 'encrypted:array'];
    }

    /**
     * @return HasMany<Bill, $this>
     */
    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    /**
     * @return HasMany<SupplierPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }
}
