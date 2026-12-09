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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * @property int $id
 * @property string $organization_id
 * @property string $reference
 * @property int|null $series_id
 * @property string $organizer_id
 * @property int|null $department_id
 * @property string $created_by
 * @property string $title
 * @property string|null $purpose
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property int|null $participants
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
 * @property-read User $organizer
 * @property-read User $creator
 * @property-read User|null $decider
 * @property-read User|null $canceller
 * @property-read Department|null $department
 * @property-read BookingSeries|null $series
 * @property-read Collection<int, BookingLine> $lines
 */
class Booking extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<BookingFactory> */
    use HasFactory;

    protected $fillable = [
        'reference', 'series_id', 'organizer_id', 'department_id', 'created_by', 'title', 'purpose',
        'starts_at', 'ends_at', 'participants', 'remarks',
        'is_confidential', 'status', 'is_series_exception',
    ];

    protected function casts(): array
    {
        return [
            'status' => BookingStatus::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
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

    /** @return HasMany<BookingLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BookingLine::class)->orderBy('id');
    }

    /** @return HasMany<BookingStatusHistory, $this> */
    public function history(): HasMany
    {
        return $this->hasMany(BookingStatusHistory::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Bookings that hold their resources: approved or completed.
     *
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    public function scopeHolding(Builder $query): Builder
    {
        return $query->whereIn('status', [BookingStatus::Approved->value, BookingStatus::Completed->value]);
    }

    /**
     * Bookings whose period overlaps [from, to).
     *
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        return $query->where('starts_at', '<', $to)->where('ends_at', '>', $from);
    }

    /**
     * Bookings with a line on one of these resources.
     *
     * @param  Builder<Booking>  $query
     * @param  int|list<int>  $resourceIds
     * @return Builder<Booking>
     */
    public function scopeForResources(Builder $query, int|array $resourceIds): Builder
    {
        return $query->whereHas('lines', fn (Builder $l) => $l->whereIn('resource_id', (array) $resourceIds));
    }

    /** "Board room + 2 × Projector". Lines and their resources must be loaded. */
    public function describeResources(): string
    {
        return $this->lines->map(fn (BookingLine $l) => $l->resource->describeQuantity($l->quantity))->implode(' + ');
    }

    /**
     * Ids of the resources it books.
     *
     * @return list<int>
     */
    public function resourceIds(): array
    {
        return array_values($this->lines->pluck('resource_id')->map(fn ($id) => (int) $id)->unique()->all());
    }

    public function durationMinutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }
}
