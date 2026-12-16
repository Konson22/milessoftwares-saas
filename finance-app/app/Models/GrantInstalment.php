<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A payment the donor is due to make under a grant (App\Finance\Grants).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $grant_id
 * @property CarbonImmutable $due_on
 * @property int $amount_minor in the grant's currency
 * @property string|null $note
 */
class GrantInstalment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['due_on' => 'immutable_date', 'amount_minor' => 'integer'];
    }
}
