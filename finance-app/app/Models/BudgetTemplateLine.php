<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One budget category of a template: an expense account and its share of the total.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $budget_template_id
 * @property string $account_id
 * @property string $category
 * @property int $share_bp basis points of the total (10,000 = all of it)
 * @property bool $indirect counts against the template's indirect cost ceiling
 * @property int $position
 * @property-read Account $account
 */
class BudgetTemplateLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['share_bp' => 'integer', 'indirect' => 'boolean', 'position' => 'integer'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
