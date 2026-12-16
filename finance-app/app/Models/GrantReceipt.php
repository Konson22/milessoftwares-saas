<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Money received for a grant (or refunded to the donor), posted as a journal. (App\Finance\Grants)
 *
 * @property string $id
 * @property string $organization_id
 * @property string $grant_id
 * @property CarbonImmutable $received_on
 * @property int $amount_minor books' currency; negative for money refunded to the donor
 * @property string|null $reference
 * @property string|null $currency when received into (or refunded from) an account in another currency
 * @property int|null $currency_amount_minor in that currency, same sign as amount_minor
 * @property string|null $exchange_rate
 * @property int|null $grant_amount_minor in the grant's currency, when it has one
 * @property string $journal_id
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 * @property-read Grant $grant
 */
class GrantReceipt extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'received_on' => 'immutable_date',
            'amount_minor' => 'integer',
            'grant_amount_minor' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Grant, $this>
     */
    public function grant(): BelongsTo
    {
        return $this->belongsTo(Grant::class);
    }
}
