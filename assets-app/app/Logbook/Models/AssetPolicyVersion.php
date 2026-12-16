<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a policy: draft, published (the one in force) or superseded.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $policy_id
 * @property int $version
 * @property string $content
 * @property string|null $change_note
 * @property CarbonImmutable $effective_from
 * @property string $status
 * @property string $created_by
 * @property string|null $published_by
 * @property CarbonImmutable|null $published_at
 * @property-read AssetPolicy $policy
 */
class AssetPolicyVersion extends Model
{
    use TenantModel;

    protected $table = 'log_asset_policy_versions';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'effective_from' => 'immutable_date', 'published_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<AssetPolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(AssetPolicy::class, 'policy_id');
    }
}
