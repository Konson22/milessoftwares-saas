<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Pay for a period: gross, less advances recovered and other deductions,
 * gives net. Pending until a second person approves; then the net leaves
 * the drawer (or was paid by bank) and the advances are marked recovered.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $attendant_id
 * @property Carbon $period_from
 * @property Carbon $period_to
 * @property int $days_present
 * @property string $currency
 * @property int $gross_minor
 * @property int $advance_minor
 * @property int $other_deductions_minor
 * @property int $net_minor
 * @property string $paid_from
 * @property string $status
 * @property string|null $shift_id
 * @property string $recorded_by
 * @property string|null $decided_by
 */
class StaffPayment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const DRAWER = 'drawer';

    public const BANK = 'bank';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'period_from' => 'date',
            'period_to' => 'date',
            'days_present' => 'integer',
            'gross_minor' => 'integer',
            'advance_minor' => 'integer',
            'other_deductions_minor' => 'integer',
            'net_minor' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Attendant, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Attendant::class, 'attendant_id');
    }
}
