<?php

namespace App\Models;

use App\Enums\BookingStatus;
use Carbon\CarbonImmutable;
use Database\Factories\BookingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * @property int $id
 * @property string $organization_id
 * @property string $reference
 * @property int|null $series_id
 * @property int $hall_id
 * @property string $organizer_id
 * @property int|null $department_id
 * @property string $created_by
 * @property string $title
 * @property string|null $purpose
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable $blocked_until
 * @property int $participants
 * @property string|null $additional_requirements
 * @property string|null $remarks
 * @property bool $is_confidential
 * @property BookingStatus $status
 * @property string|null $approval_method
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_reason
 * @property string|null $cancelled_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property string|null $completed_by
 * @property CarbonImmutable|null $completed_at
 * @property bool $is_series_exception
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Hall $hall
 * @property-read User $organizer
 * @property-read User $creator
 * @property-read User|null $decider
 * @property-read User|null $canceller
 * @property-read Department|null $department
 * @property-read BookingSeries|null $series
 * @property-read Collection<int, Equipment> $equipment
 */
class Booking extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<BookingFactory> */
    use HasFactory;

    protected $fillable = [
        'reference', 'series_id', 'hall_id', 'organizer_id', 'department_id', 'created_by', 'title', 'purpose',
        'starts_at', 'ends_at', 'blocked_until', 'participants', 'additional_requirements', 'remarks',
        'is_confidential', 'status', 'is_series_exception',
    ];

    protected function casts(): array
    {
        return [
            'status' => BookingStatus::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'blocked_until' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'participants' => 'integer',
            'is_confidential' => 'boolean',
            'is_series_exception' => 'boolean',
        ];
    }

    /** @return BelongsTo<Hall, $this> */
    public function hall(): BelongsTo
    {
        return $this->belongsTo(Hall::class);
    }

    /** @return BelongsTo<User, $this> */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<BookingSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(BookingSeries::class, 'series_id');
    }

    /** @return BelongsToMany<Equipment, $this> */
    public function equipment(): BelongsToMany
    {
        return $this->belongsToMany(Equipment::class, 'booking_equipment')->withPivot('quantity');
    }

    /** @return HasMany<BookingStatusHistory, $this> */
    public function history(): HasMany
    {
        return $this->hasMany(BookingStatusHistory::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Bookings that hold their hall: approved or completed.
     *
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    public function scopeHolding(Builder $query): Builder
    {
        return $query->whereIn('status', [BookingStatus::Approved->value, BookingStatus::Completed->value]);
    }

    /**
     * Bookings whose held span (with buffer) overlaps [from, to).
     *
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        return $query->where('starts_at', '<', $to)->where('blocked_until', '>', $from);
    }

    public function durationMinutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }
}
