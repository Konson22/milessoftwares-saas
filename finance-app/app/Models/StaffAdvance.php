<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * An advance paid out to a member of staff, opened when its payment request
 * is disbursed (App\Finance\Advances). Amounts in the books' currency.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $number
 * @property string $staff_member_id
 * @property string $payment_request_id
 * @property string $purpose
 * @property string|null $cost_centre_id field office the advance was requested for
 * @property string|null $project_id
 * @property int $amount_minor
 * @property int $settled_minor accounted for, returned or written off (approved)
 * @property CarbonImmutable $paid_on
 * @property CarbonImmutable $due_on to be accounted for by
 * @property string $status
 * @property CarbonImmutable|null $settled_at
 * @property-read StaffMember $staffMember
 * @property-read PaymentRequest $paymentRequest
 * @property-read Collection<int, AdvanceSettlement> $settlements
 */
class StaffAdvance extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const OPEN = 'open';

    public const SETTLED = 'settled';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'settled_minor' => 'integer',
            'paid_on' => 'immutable_date',
            'due_on' => 'immutable_date',
            'settled_at' => 'immutable_datetime',
        ];
    }

    public function outstandingMinor(): int
    {
        return $this->amount_minor - $this->settled_minor;
    }

    /**
     * @return BelongsTo<StaffMember, $this>
     */
    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class);
    }

    /**
     * @return BelongsTo<PaymentRequest, $this>
     */
    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    /**
     * @return HasMany<AdvanceSettlement, $this>
     */
    public function settlements(): HasMany
    {
        return $this->hasMany(AdvanceSettlement::class);
    }
}
