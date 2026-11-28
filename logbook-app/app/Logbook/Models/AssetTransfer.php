<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A transfer of an asset to another custodian and/or location (ADR-0034
 * decision 4): requested, approved by someone else, and completed only
 * when the receiving side confirms.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $resource_id
 * @property string|null $from_holder
 * @property string|null $from_location_id
 * @property string|null $to_type
 * @property string|null $to_id
 * @property string|null $to_location_id
 * @property string $reason
 * @property CarbonImmutable|null $planned_on
 * @property string $status
 * @property string $requested_by
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property string|null $received_by
 * @property CarbonImmutable|null $received_at
 * @property string|null $received_condition
 * @property string|null $received_note
 * @property string|null $cancelled_reason
 * @property int $revision
 * @property CarbonImmutable|null $created_at
 * @property-read LogResource $resource
 */
class AssetTransfer extends Model
{
    use TenantModel;

    public const STATUSES = [
        'requested' => 'Waiting for approval', 'approved' => 'Waiting for the receiver', 'completed' => 'Received',
        'rejected' => 'Rejected', 'cancelled' => 'Cancelled',
    ];

    public const OPEN = ['requested', 'approved'];

    protected $table = 'log_asset_transfers';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => 'requested', 'revision' => 1];

    protected function casts(): array
    {
        return [
            'planned_on' => 'immutable_date',
            'decided_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'revision' => 'integer',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'resource_id');
    }
}
