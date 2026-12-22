<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A narrative note to the financial statements of one financial year (accounting policies, going
 * concern, events after the period...). Written by the organization; nothing posts from it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fiscal_year_id
 * @property int $position
 * @property string $title
 * @property string $body
 * @property string|null $updated_by
 */
class StatementNote extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
