<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A grant agreement with a donor (App\Finance\Grants). Its code and title
 * are those of its grant dimension value, which tags its income and spending.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $dimension_value_id
 * @property string $donor_id
 * @property string|null $currency the donor's currency (null: the books')
 * @property int $agreement_minor agreed total, in the grant's currency
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property string $recognition on_spending or on_receipt
 * @property CarbonImmutable|null $closed_at
 * @property bool $block_ineligible refuse hand-made spending that breaks the eligibility rules
 * @property string|null $closed_by
 * @property string|null $close_note
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read DimensionValue $dimension
 * @property-read Donor $donor
 */
class Grant extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** Received into deferred income; earned as eligible spending happens (conditional or restricted grants). */
    public const ON_SPENDING = 'on_spending';

    /** Income when received (unconditional grants); the unspent part stays restricted. */
    public const ON_RECEIPT = 'on_receipt';

    public const RECOGNITIONS = [self::ON_SPENDING, self::ON_RECEIPT];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'agreement_minor' => 'integer',
            'block_ineligible' => 'boolean',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function dimension(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'dimension_value_id');
    }

    /**
     * @return BelongsTo<Donor, $this>
     */
    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    /**
     * @return HasMany<GrantReceipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(GrantReceipt::class);
    }

    /**
     * @return HasMany<GrantInstalment, $this>
     */
    public function instalments(): HasMany
    {
        return $this->hasMany(GrantInstalment::class);
    }

    /**
     * @return HasMany<GrantRecognition, $this>
     */
    public function recognitions(): HasMany
    {
        return $this->hasMany(GrantRecognition::class);
    }
}
