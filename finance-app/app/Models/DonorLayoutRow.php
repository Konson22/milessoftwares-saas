<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One donor category: the accounts that make it up and its approved budget.
 *
 * @property string $id
 * @property string $donor_layout_id
 * @property int $position
 * @property string $category
 * @property list<string> $account_ids
 * @property int $budget_minor in the grant's currency (the books' when the grant has none)
 */
class DonorLayoutRow extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['account_ids' => 'array', 'budget_minor' => 'integer', 'position' => 'integer'];
    }
}
