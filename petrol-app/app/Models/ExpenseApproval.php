<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One step in an expense's history: requested, self-authorised, approved,
 * refused, clarification asked, resubmitted, paid, reversed, cancelled.
 *
 * @property string $id
 * @property string $expense_id
 * @property string $action
 * @property string|null $level
 * @property int|null $amount_minor
 * @property string|null $note
 * @property string $acted_by
 * @property CarbonImmutable $acted_at
 */
class ExpenseApproval extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'acted_at' => 'datetime',
        ];
    }
}
