<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A maintenance job or a physical verification of a fixed asset (App\Finance\AssetLog).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fixed_asset_id
 * @property string $kind
 * @property CarbonImmutable $event_on
 * @property string $summary
 * @property string|null $by_whom
 * @property int|null $cost_minor
 * @property CarbonImmutable|null $next_due_on
 * @property string|null $outcome
 * @property string|null $found_location
 * @property string|null $created_by
 * @property-read FixedAsset $asset
 */
class AssetEvent extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const MAINTENANCE = 'maintenance';

    public const VERIFICATION = 'verification';

    public const KINDS = [self::MAINTENANCE, self::VERIFICATION];

    /** What a verification found. */
    public const FOUND = 'found';

    public const DAMAGED = 'damaged';

    public const MISSING = 'missing';

    public const MOVED = 'moved';

    public const OUTCOMES = [self::FOUND, self::DAMAGED, self::MISSING, self::MOVED];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'event_on' => 'immutable_date',
            'next_due_on' => 'immutable_date',
            'cost_minor' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<FixedAsset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }
}
