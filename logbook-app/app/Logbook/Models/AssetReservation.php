<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A hold on an asset for a period (ADR-0036): whatever made it, an internal
 * request, a rental item, a vehicle trip or a manual hold. The one place
 * the availability service reads bookings from. Periods are half-open
 * [starts_at, ends_at) in UTC.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $reference
 * @property string $log_resource_id
 * @property 'request'|'rental'|'trip'|'manual' $source
 * @property string|null $source_id
 * @property 'tentative'|'confirmed'|'active'|'completed'|'cancelled'|'expired' $status
 * @property bool $exclusive
 * @property CarbonImmutable|null $flagged_at a later restriction or maintenance falls on it (phase 4)
 * @property string|null $flag_reason
 * @property bool $handover needs a physical check-out (phase 3); without, it completes at its end
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $hold_until
 * @property string|null $for_user_id
 * @property string|null $for_person_id
 * @property string|null $department_id
 * @property string|null $project
 * @property string|null $purpose
 * @property string|null $responsible_id
 * @property string|null $operator_id
 * @property string|null $created_by
 * @property string|null $confirmed_by
 * @property CarbonImmutable|null $confirmed_at
 * @property string|null $cancelled_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property CarbonImmutable|null $completed_at
 * @property int $revision
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read LogResource $resource
 * @property-read User|null $forUser
 */
class AssetReservation extends Model
{
    use TenantModel;

    public const STATUSES = [
        'tentative' => 'Tentative', 'confirmed' => 'Confirmed', 'active' => 'In use',
        'completed' => 'Completed', 'cancelled' => 'Cancelled', 'expired' => 'Expired',
    ];

    /** Hold the asset (tentative only until hold_until). */
    public const HOLDING = ['tentative', 'confirmed', 'active'];

    public const SOURCES = ['request' => 'Internal booking', 'rental' => 'Rental', 'trip' => 'Vehicle trip', 'manual' => 'Manual hold'];

    protected $table = 'log_asset_reservations';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'exclusive' => 'boolean',
            'handover' => 'boolean',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'hold_until' => 'immutable_datetime',
            'flagged_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }

    /** @return BelongsTo<User, $this> */
    public function forUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'for_user_id');
    }
}
