<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One asset on a rental agreement, with its handover and return (R2).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $agreement_id
 * @property string $log_resource_id
 * @property string|null $reading_measure
 * @property CarbonImmutable|null $handed_over_at
 * @property string|null $handed_over_by
 * @property string|null $opening_reading
 * @property string|null $handover_condition
 * @property string|null $handover_note
 * @property string|null $handover_entry_id
 * @property CarbonImmutable|null $returned_at
 * @property string|null $returned_by
 * @property string|null $closing_reading
 * @property string|null $return_condition
 * @property string|null $return_note
 * @property string|null $return_entry_id
 * @property CarbonImmutable|null $verified_at
 * @property string|null $verified_by
 * @property string|null $verification_note
 * @property string|null $handover_key the phone's client key (R3)
 * @property string|null $return_key
 * @property-read LogResource $resource
 * @property-read RentalAgreement $agreement
 */
class RentalItem extends Model
{
    use TenantModel;

    protected $table = 'log_rental_items';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'handed_over_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'opening_reading' => 'decimal:2',
            'closing_reading' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }

    /** @return BelongsTo<RentalAgreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(RentalAgreement::class, 'agreement_id');
    }
}
