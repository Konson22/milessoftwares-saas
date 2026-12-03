<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A disposal of an asset (ADR-0034 §8): requested, approved by someone
 * else, then completed. Only completion makes the asset "disposed"; it
 * keeps every record.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $resource_id
 * @property string $method
 * @property string $reason
 * @property CarbonImmutable|null $proposed_on
 * @property string $status
 * @property string $requested_by
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property string|null $completed_by
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $disposed_on
 * @property string|null $recipient
 * @property string|null $value
 * @property string|null $value_currency
 * @property string|null $completion_note
 * @property string|null $cancelled_reason
 * @property int $revision
 * @property bool $stores_data ADR-0039 C4
 * @property string|null $sanitization_method see SANITIZATION
 * @property string|null $sanitization_reference
 * @property CarbonImmutable|null $sanitized_on
 * @property string|null $sanitized_by
 * @property CarbonImmutable|null $created_at
 * @property-read LogResource $resource
 */
class AssetDisposal extends Model
{
    use TenantModel;

    /** ADR-0039 C4: how the data on a storage-bearing asset was dealt with. */
    public const SANITIZATION = [
        'wiped' => 'Securely erased (overwritten)', 'degaussed' => 'Degaussed', 'destroyed' => 'Storage physically destroyed',
        'removed' => 'Storage removed and kept', 'not_possible' => 'Not possible (lost or stolen; reported)',
    ];

    public const METHODS = [
        'sold' => 'Sold', 'scrapped' => 'Scrapped', 'donated' => 'Donated', 'transferred_out' => 'Handed to another organisation',
        'lost' => 'Lost or stolen', 'written_off' => 'Written off',
    ];

    public const STATUSES = [
        'requested' => 'Waiting for approval', 'approved' => 'Approved, not yet done', 'completed' => 'Disposed',
        'rejected' => 'Rejected', 'cancelled' => 'Cancelled',
    ];

    public const OPEN = ['requested', 'approved'];

    protected $table = 'log_asset_disposals';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => 'requested', 'revision' => 1];

    protected function casts(): array
    {
        return [
            'proposed_on' => 'immutable_date',
            'stores_data' => 'boolean',
            'sanitized_on' => 'immutable_date',
            'decided_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'disposed_on' => 'immutable_date',
            'value' => 'decimal:2',
            'revision' => 'integer',
        ];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'resource_id');
    }
}
