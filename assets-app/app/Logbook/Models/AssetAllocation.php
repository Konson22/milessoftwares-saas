<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An asset given for a request line, with its hold. Kept when replaced or
 * taken back: the allocation history.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $request_id
 * @property string $line_id
 * @property string $log_resource_id
 * @property string|null $reservation_id
 * @property 'active'|'replaced'|'cancelled' $status
 * @property string|null $operator_id
 * @property string|null $replaces_id
 * @property string|null $reason
 * @property string $allocated_by
 * @property string|null $ended_by
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $created_at
 * @property-read LogResource $resource
 * @property-read AssetReservation|null $reservation
 * @property-read User|null $operator
 */
class AssetAllocation extends Model
{
    use TenantModel;

    protected $table = 'log_asset_allocations';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['ended_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }

    /** @return BelongsTo<AssetReservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(AssetReservation::class, 'reservation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }
}
