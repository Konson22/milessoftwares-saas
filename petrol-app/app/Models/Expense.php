<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $branch_id
 * @property string|null $shift_id
 * @property string $category
 * @property string $description
 * @property int $amount_minor
 * @property string $paid_from
 * @property CarbonImmutable $incurred_on
 * @property string|null $idempotency_key
 * @property string $recorded_by
 */
class Expense extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const CASH = 'cash';

    public const BANK = 'bank';

    public const PETTY = 'petty';

    /** Recorded before approvals existed. */
    public const RECORDED = 'recorded';

    /** Drawer cash claimed as spent, not yet accepted by a second person. */
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** The approver asked the requester for more before deciding. */
    public const CLARIFICATION = 'clarification';

    public const CANCELLED = 'cancelled';

    /** Approval levels: who may authorise the amount (ExpenseAuthority). */
    public const LEVEL_CASHIER = 'cashier';

    public const LEVEL_MANAGER = 'manager';

    public const LEVEL_ADMIN = 'admin';

    public const UNPAID = 'unpaid';

    public const PAID = 'paid';

    public const REVERSED = 'reversed';

    /** Approval statuses that still wait for someone. */
    public const OPEN = [self::PENDING, self::CLARIFICATION];

    protected $guarded = ['organization_id'];

    /**
     * Money actually spent: approved (or recorded before approvals) and,
     * for the drawer, paid out and not reversed. An approved claim not yet
     * paid has not left the drawer.
     */
    public function isSpent(): bool
    {
        if (! in_array($this->approval_status, [self::APPROVED, self::RECORDED], true)) {
            return false;
        }

        return $this->paid_from !== self::CASH ? $this->payment_status !== self::REVERSED : $this->payment_status === self::PAID;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeSpent($query): void
    {
        $query->whereIn('approval_status', [self::APPROVED, self::RECORDED])
            ->where(fn ($q) => $q->where(fn ($drawer) => $drawer->where('paid_from', self::CASH)->where('payment_status', self::PAID))
                ->orWhere(fn ($other) => $other->where('paid_from', '!=', self::CASH)->where(fn ($s) => $s->whereNull('payment_status')->orWhere('payment_status', '!=', self::REVERSED))));
    }

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'incurred_on' => 'date',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'requested_minor' => 'integer',
            'approved_minor' => 'integer',
            'paid_minor' => 'integer',
            'self_authorised' => 'boolean',
            'policy_snapshot' => 'array',
            'paid_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }
}
