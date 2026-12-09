<?php

namespace App\Models;

use App\Enums\BlockReason;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A period a resource (or, for a pooled resource, some of its units)
 * cannot be booked: maintenance, repair, closure.
 *
 * @property int $id
 * @property string $organization_id
 * @property int $resource_id
 * @property int|null $quantity
 * @property BlockReason $reason
 * @property string $title
 * @property string|null $notes
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string|null $created_by
 * @property CarbonImmutable|null $cancelled_at
 * @property-read \App\Models\Resource $resource
 * @property-read User|null $creator
 */
class ResourceBlock extends Model
{
    use BelongsToTenant;

    protected $fillable = ['resource_id', 'quantity', 'reason', 'title', 'notes', 'starts_at', 'ends_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'reason' => BlockReason::class,
            'quantity' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<\App\Models\Resource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Units it takes out of service (all of them when quantity is null). */
    public function unitsOf(Resource $resource): int
    {
        return $this->quantity === null ? $resource->quantity : min($this->quantity, $resource->quantity);
    }

    /**
     * @param  Builder<ResourceBlock>  $query
     * @return Builder<ResourceBlock>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    /**
     * @param  Builder<ResourceBlock>  $query
     * @return Builder<ResourceBlock>
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        return $query->where('starts_at', '<', $to)->where('ends_at', '>', $from);
    }
}
