<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * An impairment, revaluation or transfer of a fixed asset (App\Finance\FixedAssets).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fixed_asset_id
 * @property string $kind
 * @property CarbonImmutable $adjusted_on
 * @property int $change_minor
 * @property int $surplus_minor
 * @property int $loss_minor
 * @property int|null $depreciation_before_minor
 * @property int|null $value_after_minor
 * @property array<string, string|null>|null $before
 * @property array<string, string|null>|null $after
 * @property string $reason
 * @property string|null $journal_id
 * @property string|null $created_by
 * @property-read FixedAsset $asset
 * @property-read Journal|null $journal
 */
class AssetAdjustment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** Written down to what it can recover (or written back up, up to earlier impairments). */
    public const IMPAIRMENT = 'impairment';

    /** Carried at a new fair value. */
    public const REVALUATION = 'revaluation';

    /** Moved: location, custodian, cost centre, project or grant. */
    public const TRANSFER = 'transfer';

    public const VALUATIONS = [self::IMPAIRMENT, self::REVALUATION];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'adjusted_on' => 'immutable_date',
            'change_minor' => 'integer',
            'surplus_minor' => 'integer',
            'loss_minor' => 'integer',
            'depreciation_before_minor' => 'integer',
            'value_after_minor' => 'integer',
            'before' => 'array',
            'after' => 'array',
        ];
    }

    /**
     * The first month depreciated on the new value: the one after.
     */
    public function effectiveMonth(): CarbonImmutable
    {
        return $this->adjusted_on->startOfMonth()->addMonthNoOverflow();
    }

    /**
     * @return BelongsTo<FixedAsset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }

    /**
     * @return BelongsTo<Journal, $this>
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }
}
