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
 * @property string|null $expected_location_id ADR-0039 C3: what was expected at the start
 * @property string|null $expected_location
 * @property string|null $expected_holder
 * @property string|null $expected_condition
 * @property string|null $seen_holder who was found holding it
 * @property int $scan_count
 * @property CarbonImmutable|null $last_scanned_at
 * @property string|null $resolution pending, approved, rejected
 * @property string|null $resolution_note
 * @property string|null $resolved_by
 * @property CarbonImmutable|null $resolved_at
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
        return ['expected' => 'boolean', 'checked_at' => 'immutable_datetime', 'last_scanned_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime', 'scan_count' => 'integer'];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'resource_id');
    }
}
