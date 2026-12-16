<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One release and return of an asset against a hold (ADR-0036 phase 3).
 * Custody moves when the holder confirms, and comes back on return.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $log_resource_id
 * @property string $reservation_id
 * @property string|null $request_id
 * @property string|null $allocation_id
 * @property 'pending'|'out'|'returned'|'lost'|'cancelled' $status
 * @property string|null $holder_id null for an outbound rental (the party takes it)
 * @property string|null $rental_item_id an outbound rental's handover (ADR-0036 phase 4)
 * @property string|null $party_name
 * @property string $released_by
 * @property CarbonImmutable $released_at
 * @property CarbonImmutable|null $confirmed_at
 * @property string|null $decline_reason
 * @property CarbonImmutable $due_at
 * @property string|null $reading_measure
 * @property string|null $opening_reading
 * @property string|null $closing_reading
 * @property string $opening_condition
 * @property string|null $return_condition
 * @property list<array{name: string, present: bool}>|null $accessories_out
 * @property list<array{name: string, present: bool}>|null $accessories_back
 * @property string|null $checkout_entry_id
 * @property string|null $return_entry_id
 * @property string|null $release_note
 * @property CarbonImmutable|null $returned_at
 * @property string|null $received_by
 * @property string|null $outcome
 * @property string|null $return_note
 * @property string|null $issue_id
 * @property string|null $assignment_id
 * @property CarbonImmutable|null $overdue_notified_at
 * @property CarbonImmutable|null $escalated_at
 * @property string|null $release_key
 * @property string|null $return_key
 * @property int $revision
 * @property CarbonImmutable|null $created_at
 * @property-read LogResource $resource
 * @property-read AssetReservation $reservation
 */
class AssetCheckout extends Model
{
    use TenantModel;

    public const STATUSES = [
        'pending' => 'Waiting for the receiver', 'out' => 'Checked out', 'returned' => 'Returned', 'lost' => 'Lost', 'cancelled' => 'Declined',
    ];

    public const OPEN = ['pending', 'out'];

    public const OUTCOMES = [
        'good' => 'Returned in good order', 'needs_cleaning' => 'Needs cleaning', 'needs_attention' => 'Needs attention',
        'damaged' => 'Damaged', 'incomplete' => 'Accessories missing', 'lost' => 'Lost',
    ];

    protected $table = 'log_asset_checkouts';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'released_at' => 'immutable_datetime', 'confirmed_at' => 'immutable_datetime', 'due_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime', 'overdue_notified_at' => 'immutable_datetime', 'escalated_at' => 'immutable_datetime',
            'accessories_out' => 'array', 'accessories_back' => 'array', 'revision' => 'integer',
        ];
    }

    public function overdue(?CarbonImmutable $now = null): bool
    {
        return $this->status === 'out' && $this->due_at->lt($now ?? CarbonImmutable::now());
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }

    /** @return BelongsTo<AssetReservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(AssetReservation::class, 'reservation_id');
    }
}
