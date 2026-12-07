<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Spending authority in one currency: the organisation default (no branch)
 * or a branch override. A new policy closes the one it replaces.
 *
 * @property string $id
 * @property string|null $branch_id
 * @property string $currency
 * @property int $cashier_limit_minor
 * @property int|null $cashier_daily_minor
 * @property int|null $manager_limit_minor
 * @property bool $receipt_required
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 */
class ExpensePolicy extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'cashier_limit_minor' => 'integer',
            'cashier_daily_minor' => 'integer',
            'manager_limit_minor' => 'integer',
            'receipt_required' => 'boolean',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
        ];
    }
}
