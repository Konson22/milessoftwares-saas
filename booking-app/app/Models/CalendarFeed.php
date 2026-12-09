<?php

namespace App\Models;

use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A calendar subscription link (ADR-0043): a person's own bookings, or one
 * resource's confirmed bookings and blocks.
 *
 * @property int $id
 * @property string $organization_id
 * @property string $user_id
 * @property int|null $resource_id
 * @property string $token_hash
 * @property string $token
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable $created_at
 * @property-read User $user
 * @property-read \App\Models\Resource|null $resource
 */
class CalendarFeed extends Model
{
    use BelongsToTenant;

    protected $fillable = ['user_id', 'resource_id'];

    protected $hidden = ['token', 'token_hash'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'last_used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** A new feed with a fresh secret. */
    public static function issue(User $user, ?int $resourceId): self
    {
        $feed = new self(['user_id' => $user->id, 'resource_id' => $resourceId]);
        $feed->rotate();

        return $feed;
    }

    /** A new secret: the old link stops working. */
    public function rotate(): void
    {
        $token = Str::random(48);
        $this->token = $token;
        $this->token_hash = self::hash($token);
        $this->save();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function url(): string
    {
        return route('calendar-feeds.show', ['token' => $this->token]);
    }

    /**
     * What the owner's pages show.
     *
     * @return array{id: int, url: string, resourceId: int|null, label: string, lastUsedAt: string|null, createdAt: string|null}
     */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url(),
            'resourceId' => $this->resource_id,
            'label' => $this->resource_id === null ? 'My bookings' : ($this->resource->name ?? 'Resource'),
            'lastUsedAt' => Clock::dateTime($this->last_used_at),
            'createdAt' => Clock::dateTime($this->created_at),
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<\App\Models\Resource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }
}
