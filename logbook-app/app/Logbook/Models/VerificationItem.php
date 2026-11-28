<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One asset in a verification count.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $verification_id
 * @property string $resource_id
 * @property bool $expected
 * @property string|null $result
 * @property string|null $condition
 * @property string|null $seen_location_id
 * @property string|null $note
 * @property string|null $checked_by
 * @property CarbonImmutable|null $checked_at
 * @property string|null $exception_id
 * @property-read LogResource $resource
 */
class VerificationItem extends Model
{
    use TenantModel;

    protected $table = 'log_verification_items';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['expected' => true];

    protected function casts(): array
    {
        return ['expected' => 'boolean', 'checked_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'resource_id');
    }
}
