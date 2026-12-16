<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Grant income recognised up to a day, posted as a journal. (App\Finance\Grants)
 *
 * @property string $id
 * @property string $organization_id
 * @property string $grant_id
 * @property CarbonImmutable $as_of
 * @property int $amount_minor income recognised by the run (negative when spending fell back)
 * @property string $journal_id
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 * @property-read Grant $grant
 */
class GrantRecognition extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'as_of' => 'immutable_date',
            'amount_minor' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Grant, $this>
     */
    public function grant(): BelongsTo
    {
        return $this->belongsTo(Grant::class);
    }
}
