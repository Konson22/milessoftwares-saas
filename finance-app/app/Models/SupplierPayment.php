<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Money paid to a supplier, set against their bills.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $number
 * @property string $supplier_id
 * @property CarbonImmutable $paid_on
 * @property int $amount_minor
 * @property string $account_id
 * @property string|null $reference
 * @property string|null $memo
 * @property string $journal_id
 * @property string $created_by
 * @property string|null $currency set when paid in another currency than the books'
 * @property string|null $exchange_rate books-currency units per unit of the currency, on the day
 * @property int|null $currency_amount_minor the amount in the currency
 * @property int $fx_minor realised exchange gain (negative: loss), in the books' currency
 * @property string|null $withholding_rate_id
 * @property int $withheld_minor tax withheld (App\Finance\Withholding); the supplier got amount_minor less this
 * @property-read WithholdingRate|null $withholdingRate
 * @property-read Supplier $supplier
 * @property-read Account $account
 * @property-read Collection<int, BillPayment> $allocations
 */
class SupplierPayment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'paid_on' => 'immutable_date',
            'amount_minor' => 'integer',
            'currency_amount_minor' => 'integer',
            'fx_minor' => 'integer',
            'exchange_rate' => 'decimal:10',
        ];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<WithholdingRate, $this>
     */
    public function withholdingRate(): BelongsTo
    {
        return $this->belongsTo(WithholdingRate::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return HasMany<BillPayment, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(BillPayment::class);
    }
}
