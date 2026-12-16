<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request to move a hold's end (ADR-0036). The hold changes only when
 * it is approved; the previous end stays here.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reservation_id
 * @property string|null $request_id
 * @property CarbonImmutable $previous_ends_at
 * @property CarbonImmutable $requested_ends_at
 * @property string $reason
 * @property 'pending'|'approved'|'rejected'|'withdrawn' $status
 * @property string $requested_by
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property CarbonImmutable|null $created_at
 * @property-read AssetReservation $reservation
 */
class ReservationExtension extends Model
{
    use TenantModel;

    protected $table = 'log_reservation_extensions';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['previous_ends_at' => 'immutable_datetime', 'requested_ends_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<AssetReservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(AssetReservation::class, 'reservation_id');
    }
}
