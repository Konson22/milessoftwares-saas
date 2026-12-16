<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An expense of an asset that neither fuel nor maintenance records cover
 * (ADR-0034 decision 9), in the currency it was paid in. No accounting.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $resource_id
 * @property CarbonImmutable $spent_on
 * @property string $category
 * @property string $description
 * @property string $amount
 * @property string $currency
 * @property string|null $supplier
 * @property string|null $reference
 * @property string $recorded_by
 * @property CarbonImmutable|null $created_at
 */
class AssetExpense extends Model
{
    use TenantModel;

    public const CATEGORIES = [
        'insurance' => 'Insurance', 'licence' => 'Licence, permit or tax', 'tyres' => 'Tyres', 'parts' => 'Parts bought separately',
        'outside_repair' => 'Outside repair (no maintenance record)', 'cleaning' => 'Cleaning', 'rent' => 'Rent or lease', 'other' => 'Other',
    ];

    protected $table = 'log_asset_expenses';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['spent_on' => 'immutable_date', 'amount' => 'decimal:2'];
    }
}
