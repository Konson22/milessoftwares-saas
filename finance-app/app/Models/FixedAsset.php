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
 * An asset in the register. Kept by App\Finance\FixedAssets.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $number
 * @property string $name
 * @property string $asset_category_id
 * @property CarbonImmutable $acquired_on
 * @property int $cost_minor
 * @property int $residual_minor
 * @property int $opening_depreciation_minor
 * @property string $method
 * @property int $life_months
 * @property int|null $rate_bp
 * @property string|null $acquisition_journal_id
 * @property string|null $bill_id
 * @property CarbonImmutable|null $disposed_on
 * @property int|null $disposal_proceeds_minor
 * @property string|null $disposal_journal_id
 * @property string|null $created_by
 * @property string|null $tag
 * @property string|null $serial_number
 * @property string|null $location
 * @property string|null $custodian
 * @property string|null $cost_centre_id
 * @property string|null $project_id
 * @property string|null $grant_id
 * @property-read AssetCategory $category
 * @property-read Collection<int, DepreciationLine> $depreciation
 * @property-read Journal|null $acquisitionJournal
 * @property-read Bill|null $bill
 * @property-read Collection<int, AssetAdjustment> $adjustments
 * @property-read DimensionValue|null $costCentre
 * @property-read DimensionValue|null $project
 * @property-read DimensionValue|null $grant
 */
class FixedAsset extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'acquired_on' => 'immutable_date',
            'disposed_on' => 'immutable_date',
            'cost_minor' => 'integer',
            'residual_minor' => 'integer',
            'opening_depreciation_minor' => 'integer',
            'life_months' => 'integer',
            'rate_bp' => 'integer',
            'disposal_proceeds_minor' => 'integer',
        ];
    }

    /**
     * Depreciation so far: brought in, plus every run.
     */
    public function accumulated(): int
    {
        return $this->opening_depreciation_minor + (int) $this->depreciation()->sum('amount_minor');
    }

    /**
     * What revaluations added to (or took from) its cost in the asset account.
     */
    public function revaluedMinor(): int
    {
        return (int) $this->adjustments->where('kind', AssetAdjustment::REVALUATION)->sum('change_minor');
    }

    /**
     * Impairment held in the accumulated depreciation account.
     */
    public function impairedMinor(): int
    {
        return -(int) $this->adjustments->where('kind', AssetAdjustment::IMPAIRMENT)->sum('change_minor');
    }

    /**
     * Its value in the books given its depreciation so far.
     */
    public function carryingMinor(int $depreciation): int
    {
        return $this->cost_minor + $this->revaluedMinor() - $this->impairedMinor() - $depreciation;
    }

    /**
     * The latest impairment or revaluation depreciation follows in the month.
     */
    public function basisFor(CarbonImmutable $month): ?AssetAdjustment
    {
        return $this->adjustments
            ->filter(fn (AssetAdjustment $adjustment) => in_array($adjustment->kind, AssetAdjustment::VALUATIONS, true) && $adjustment->effectiveMonth()->lessThanOrEqualTo($month->startOfMonth()))
            ->last();
    }

    public function disposed(): bool
    {
        return $this->disposed_on !== null;
    }

    /**
     * The first month depreciated: the month it was acquired.
     */
    public function firstMonth(): CarbonImmutable
    {
        return $this->acquired_on->startOfMonth();
    }

    /**
     * @return BelongsTo<AssetCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }

    /**
     * @return HasMany<DepreciationLine, $this>
     */
    public function depreciation(): HasMany
    {
        return $this->hasMany(DepreciationLine::class);
    }

    /**
     * @return BelongsTo<Journal, $this>
     */
    public function acquisitionJournal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'acquisition_journal_id');
    }

    /**
     * Oldest first.
     *
     * @return HasMany<AssetAdjustment, $this>
     */
    public function adjustments(): HasMany
    {
        return $this->hasMany(AssetAdjustment::class)->orderBy('adjusted_on')->orderBy('created_at');
    }

    /**
     * Maintenance and verification log, oldest first.
     *
     * @return HasMany<AssetEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(AssetEvent::class)->orderBy('event_on')->orderBy('created_at');
    }

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'cost_centre_id');
    }

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'project_id');
    }

    /**
     * The grant that paid for it.
     *
     * @return BelongsTo<DimensionValue, $this>
     */
    public function grant(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'grant_id');
    }

    /**
     * @return BelongsTo<Bill, $this>
     */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
