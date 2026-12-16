<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Approved permission to go over an allocation rule by one allocation,
 * for one holder and category, within dates (ADR-0039 D7).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $rule_id
 * @property string $category_id
 * @property string $holder_type user or person
 * @property string $holder_id
 * @property string|null $log_resource_id
 * @property string $justification
 * @property string $status see STATUSES
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable $expires_on inclusive
 * @property string $requested_by
 * @property string|null $approver_id the designated approver, if any
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property string|null $revoked_by
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $revoke_reason
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $created_at
 * @property-read AllocationRule $rule
 * @property-read ResourceCategory $category
 * @property-read LogResource|null $resource
 * @property-read User $requester
 */
class PolicyException extends Model
{
    use TenantModel;

    /** Stored statuses; "active" is shown for an approved one inside its dates. */
    public const STATUSES = [
        'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'expired' => 'Expired',
        'closed' => 'Closed', 'revoked' => 'Revoked', 'cancelled' => 'Cancelled',
    ];

    protected $table = 'log_policy_exceptions';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'decided_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AllocationRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AllocationRule::class, 'rule_id');
    }

    /** @return BelongsTo<ResourceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ResourceCategory::class, 'category_id');
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** What people see: approved inside its dates is "active". */
    public function displayStatus(string $today): string
    {
        if ($this->status === 'approved' && $this->effective_from->toDateString() <= $today && $this->expires_on->toDateString() >= $today) {
            return 'active';
        }

        return $this->status;
    }
}
