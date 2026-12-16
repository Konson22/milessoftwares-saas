<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A plan of income and spending per account and month of a financial
 * year, for the organization, one cost centre, or one project, activity,
 * fund or grant. Kept by App\Finance\Budgets.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fiscal_year_id
 * @property string $name
 * @property string|null $cost_centre_id
 * @property string|null $dimension_value_id a project, activity, fund or grant (never with a cost centre)
 * @property string $version original, revised or forecast
 * @property string|null $revises_id the budget a revision replaces once approved
 * @property string|null $created_by
 * @property string $status draft, submitted or approved (App\Finance\BudgetApprovals)
 * @property string|null $submitted_by
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $approved_by null when approved without approval being on
 * @property CarbonImmutable|null $approved_at
 * @property string|null $status_note
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read FiscalYear $year
 * @property-read DimensionValue|null $costCentre
 * @property-read DimensionValue|null $dimension
 * @property-read Budget|null $revises
 * @property-read Collection<int, BudgetLine> $lines
 * @property-read User|null $submitter
 * @property-read User|null $approver
 */
class Budget extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const ORIGINAL = 'original';

    public const REVISED = 'revised';

    public const FORECAST = 'forecast';

    public const VERSIONS = [self::ORIGINAL, self::REVISED, self::FORECAST];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function year(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class, 'fiscal_year_id');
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
    public function dimension(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'dimension_value_id');
    }

    /**
     * @return BelongsTo<Budget, $this>
     */
    public function revises(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revises_id');
    }

    /**
     * Its cost centre, project, activity, fund or grant (null: the organization).
     */
    public function budgetedFor(): ?DimensionValue
    {
        return $this->costCentre ?? $this->dimension;
    }

    /**
     * Budgets that control spending: approved, not forecasts, and not
     * replaced by an approved revision.
     *
     * @param  Builder<self>  $query
     */
    public function scopeControlling(Builder $query): void
    {
        $query->where('budgets.status', self::APPROVED)
            ->where('budgets.version', '!=', self::FORECAST)
            ->whereNotExists(fn ($sub) => $sub->from('budgets as revisions')
                ->whereColumn('revisions.revises_id', 'budgets.id')
                ->where('revisions.version', self::REVISED)
                ->where('revisions.status', self::APPROVED));
    }

    /**
     * @return HasMany<BudgetLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class);
    }
}
