<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Cash given to a member of staff ahead of their pay. Pending until a
 * second person approves; then it leaves the drawer (or was paid by bank)
 * and is recovered from later pay in the same currency.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $attendant_id
 * @property string $currency
 * @property int $amount_minor
 * @property int $recovered_minor
 * @property string $paid_from
 * @property string $reason
 * @property string $status
 * @property string|null $shift_id
 * @property string $requested_by
 * @property string|null $decided_by
 */
class StaffAdvance extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'recovered_minor' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    public function outstanding(): int
    {
        return $this->status === self::APPROVED ? max(0, $this->amount_minor - $this->recovered_minor) : 0;
    }

    /** @return BelongsTo<Attendant, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Attendant::class, 'attendant_id');
    }
}
