<?php

namespace App\Models;

use App\Enums\LineApproval;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One resource (and how many units of it) a booking takes. `holds` is set
 * by the database from the booking's status.
 *
 * @property int $id
 * @property string $organization_id
 * @property int $booking_id
 * @property int $resource_id
 * @property int $quantity
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable $blocked_until
 * @property bool $exclusive
 * @property bool $holds
 * @property LineApproval $approval
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property-read Booking $booking
 * @property-read \App\Models\Resource $resource
 * @property-read User|null $decider
 */
class BookingLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'booking_id', 'resource_id', 'quantity', 'starts_at', 'ends_at', 'blocked_until', 'exclusive', 'approval',
        'decided_by', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'blocked_until' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'exclusive' => 'boolean',
            'holds' => 'boolean',
            'approval' => LineApproval::class,
        ];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return BelongsTo<\App\Models\Resource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @param  Builder<BookingLine>  $query
     * @return Builder<BookingLine>
     */
    public function scopeHolding(Builder $query): Builder
    {
        return $query->where('holds', true);
    }

    /**
     * Lines whose held span (with buffer) overlaps [from, to).
     *
     * @param  Builder<BookingLine>  $query
     * @return Builder<BookingLine>
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        return $query->where('starts_at', '<', $to)->where('blocked_until', '>', $from);
    }
}
