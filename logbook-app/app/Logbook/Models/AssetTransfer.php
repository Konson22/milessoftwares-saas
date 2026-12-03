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
 * @property string|null $consignment_id ADR-0039 B2
 * @property string|null $dispatched_by
 * @property CarbonImmutable|null $dispatched_at
 * @property string|null $dispatch_condition
 * @property string|null $receipt_outcome see OUTCOMES
 * @property string|null $resolution see RESOLUTIONS
 * @property string|null $resolution_note
 * @property string|null $resolved_by
 * @property CarbonImmutable|null $resolved_at
 * @property-read TransferConsignment|null $consignment
 * @property CarbonImmutable|null $created_at
 * @property-read LogResource $resource
 */
class AssetTransfer extends Model
{
    use TenantModel;

    public const STATUSES = [
        'requested' => 'Waiting for approval', 'approved' => 'Approved, to dispatch', 'in_transit' => 'In transit',
        'disputed' => 'Disputed', 'completed' => 'Received', 'returned' => 'Returned to source', 'lost' => 'Lost in transit',
        'rejected' => 'Rejected', 'cancelled' => 'Cancelled',
    ];

    /** Unfinished: the asset is not free for conflicting operations (brief §18). */
    public const OPEN = ['requested', 'approved', 'in_transit', 'disputed'];

    public const OUTCOMES = ['received' => 'Received in order', 'damaged' => 'Received damaged', 'missing' => 'Missing', 'rejected' => 'Refused at delivery'];

    public const RESOLUTIONS = [
        'accepted_damaged' => 'Accepted damaged', 'received_late' => 'Found and received', 'returned_to_source' => 'Returned to source', 'lost' => 'Lost in transit',
    ];

    protected $table = 'log_asset_transfers';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => 'requested', 'revision' => 1];

    protected function casts(): array
    {
        return [
            'planned_on' => 'immutable_date',
            'decided_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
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

    /** @return BelongsTo<TransferConsignment, $this> */
    public function consignment(): BelongsTo
    {
        return $this->belongsTo(TransferConsignment::class, 'consignment_id');
    }
}
