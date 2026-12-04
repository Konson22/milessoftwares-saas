<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A phone or terminal as the station last heard from it: who used it where,
 * and how many sales it said it was still holding.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $user_id
 * @property string $device_id
 * @property int $pending_count
 * @property int $refused_count
 * @property int|null $clock_skew_seconds
 */
class Device extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'pending_count' => 'integer',
            'refused_count' => 'integer',
            'clock_skew_seconds' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }
}
