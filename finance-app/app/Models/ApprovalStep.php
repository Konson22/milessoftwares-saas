<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One approval decision on a journal draft or payment request. Kept as the
 * record: never updated or deleted.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $decided_by
 * @property string $decision
 * @property string|null $comment
 * @property string|null $on_behalf_of the user it was approved for, under a delegation
 * @property CarbonImmutable $created_at
 * @property-read User $decider
 * @property-read User|null $delegator
 */
class ApprovalStep extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** Sent back to its preparer to correct and raise again. */
    public const RETURNED = 'returned';

    public const UPDATED_AT = null;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function delegator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of');
    }
}
