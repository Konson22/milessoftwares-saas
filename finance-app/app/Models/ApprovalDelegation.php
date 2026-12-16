<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Payment or journal approval handed by an approver to another member for a
 * period (App\Finance\Delegations). Ends on its date or when revoked; never
 * deleted.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $scope payment or journal (Delegations::SCOPES)
 * @property string $delegator_id
 * @property string $delegate_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property int|null $max_minor
 * @property string $reason
 * @property string|null $revoked_by
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable $created_at
 * @property-read User $delegator
 * @property-read User $delegate
 */
class ApprovalDelegation extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'max_minor' => 'integer',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function delegator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegator_id');
    }

    /** @return BelongsTo<User, $this> */
    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_id');
    }

    /** In force on $day: started, not ended, not revoked. */
    public function activeOn(CarbonImmutable $day): bool
    {
        return $this->revoked_at === null
            && $this->starts_on->lessThanOrEqualTo($day)
            && $this->ends_on->greaterThanOrEqualTo($day);
    }
}
