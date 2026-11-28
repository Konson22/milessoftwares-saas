<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An internal request to use assets for a period (ADR-0036 A3). Approval
 * says it may go ahead; allocation picks the assets and holds them;
 * custody only moves at check-out.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $requested_by
 * @property string|null $department_id
 * @property string $status see STATUSES
 * @property string $purpose
 * @property string|null $project
 * @property string|null $destination
 * @property string|null $location_id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string $priority
 * @property string|null $requirements
 * @property bool $operator_needed
 * @property string|null $approver_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property string|null $info_requested
 * @property string|null $cancelled_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property CarbonImmutable|null $closed_at
 * @property int $revision
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $requester
 * @property-read Location|null $location
 * @property-read Collection<int, AssetRequestLine> $lines
 * @property-read Collection<int, AssetAllocation> $allocations
 */
class AssetRequest extends Model
{
    use TenantModel;

    public const STATUSES = [
        'draft' => 'Draft', 'submitted' => 'Submitted', 'under_review' => 'Under review', 'needs_info' => 'More information needed',
        'approved' => 'Approved, awaiting allocation', 'partially_allocated' => 'Partly allocated', 'allocated' => 'Allocated',
        'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'closed' => 'Closed',
    ];

    /** Waiting on an approver. */
    public const PENDING = ['submitted', 'under_review'];

    /** Approved and not finished: assets may be allocated, replaced or taken back. */
    public const ALLOCATING = ['approved', 'partially_allocated', 'allocated'];

    public const ENDED = ['rejected', 'cancelled', 'closed'];

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    protected $table = 'log_asset_requests';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime',
            'operator_needed' => 'boolean', 'revision' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /** @return HasMany<AssetRequestLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(AssetRequestLine::class, 'request_id')->orderBy('sort');
    }

    /** @return HasMany<AssetAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(AssetAllocation::class, 'request_id')->orderBy('created_at');
    }
}
