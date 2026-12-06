<?php

namespace App\Models;

use App\Enums\BlockReason;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A period a hall cannot be booked (maintenance, cleaning, closures).
 *
 * @property int $id
 * @property string $organization_id
 * @property int $hall_id
 * @property BlockReason $reason
 * @property string $title
 * @property string|null $notes
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string|null $created_by
 * @property CarbonImmutable|null $cancelled_at
 * @property-read Hall $hall
 * @property-read User|null $creator
 */
class HallBlock extends Model
{
    use BelongsToTenant;

    protected $fillable = ['hall_id', 'reason', 'title', 'notes', 'starts_at', 'ends_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'reason' => BlockReason::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Hall, $this> */
    public function hall(): BelongsTo
    {
        return $this->belongsTo(Hall::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<HallBlock>  $query
     * @return Builder<HallBlock>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    /**
     * @param  Builder<HallBlock>  $query
     * @return Builder<HallBlock>
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        return $query->where('starts_at', '<', $to)->where('ends_at', '>', $from);
    }
}
