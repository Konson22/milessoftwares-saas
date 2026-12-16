<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone acknowledged one version of a policy. Never edited or deleted.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $policy_id
 * @property string $policy_version_id
 * @property string $holder_type user or person
 * @property string $holder_id
 * @property CarbonImmutable $acknowledged_at
 * @property string $method in_app or paper
 * @property string $recorded_by
 * @property string|null $note
 * @property-read AssetPolicyVersion $version
 */
class PolicyAcknowledgement extends Model
{
    use TenantModel;

    public const UPDATED_AT = null;

    public const METHODS = ['in_app' => 'In the app', 'paper' => 'Signed form recorded'];

    protected $table = 'log_policy_acknowledgements';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['acknowledged_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<AssetPolicyVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(AssetPolicyVersion::class, 'policy_version_id');
    }
}
