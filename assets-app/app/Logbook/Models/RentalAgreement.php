<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rental agreement (ADR-0035): an inbound (we hire in) or outbound (we
 * hire out) hire of one or more assets for a period. Operational only:
 * there is no amount on it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $direction inbound or outbound
 * @property string $party_id
 * @property string $status
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property int $remind_days_before days before ends_at for the upcoming-return notice; 0 = none
 * @property string|null $terms
 * @property string $maintenance_by owner, hirer or shared
 * @property string|null $maintenance_note
 * @property string|null $pickup_location_id
 * @property string|null $return_location_id
 * @property string|null $department_id
 * @property string|null $responsible_id
 * @property string $created_by
 * @property string|null $reserved_by
 * @property CarbonImmutable|null $reserved_at
 * @property string|null $closed_by
 * @property CarbonImmutable|null $closed_at
 * @property string|null $closing_note
 * @property string|null $cancelled_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_reason
 * @property int $revision
 * @property CarbonImmutable|null $created_at
 * @property-read RentalParty $party
 */
class RentalAgreement extends Model
{
    use TenantModel;

    public const DIRECTIONS = ['outbound' => 'Hired out', 'inbound' => 'Hired in'];

    public const STATUSES = [
        'draft' => 'Draft', 'reserved' => 'Reserved', 'active' => 'On hire', 'returned' => 'Returned, awaiting verification',
        'closed' => 'Closed', 'cancelled' => 'Cancelled',
    ];

    /** The agreements that hold their assets for their period. */
    public const HOLDING = ['reserved', 'active'];

    /** Still changeable as a booking (items, dates, party). */
    public const EDITABLE = ['draft', 'reserved'];

    public const MAINTENANCE_BY = ['owner' => 'The owner of the asset', 'hirer' => 'The hirer', 'shared' => 'Shared (see the note)'];

    protected $table = 'log_rental_agreements';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => 'draft', 'maintenance_by' => 'owner', 'revision' => 1];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'reserved_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'revision' => 'integer',
        ];
    }

    /** Derived, never stored: on hire past the agreed return. */
    public function overdue(?CarbonImmutable $now = null): bool
    {
        return $this->status === 'active' && $this->ends_at->lt($now ?? CarbonImmutable::now());
    }

    /** @return BelongsTo<RentalParty, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(RentalParty::class, 'party_id');
    }

    /** @return HasMany<RentalItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(RentalItem::class, 'agreement_id');
    }

    /** @return HasMany<RentalExtension, $this> */
    public function extensions(): HasMany
    {
        return $this->hasMany(RentalExtension::class, 'agreement_id');
    }
}
