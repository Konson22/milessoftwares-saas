<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An acceptable-use or asset policy (ADR-0039 phase A3, brief §19).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $title
 * @property string $topic see TOPICS
 * @property string $audience everyone or departments
 * @property list<string>|null $department_ids
 * @property string $created_by
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property-read Collection<int, AssetPolicyVersion> $versions
 */
class AssetPolicy extends Model
{
    use TenantModel;

    public const TOPICS = [
        'permitted_use' => 'Permitted use of ICT assets',
        'equipment_care' => 'Equipment care',
        'software' => 'Software installation',
        'external_movement' => 'External movement',
        'loss_reporting' => 'Loss reporting',
        'information_security' => 'Information security responsibilities',
        'return_obligations' => 'Asset return obligations',
        'accountability' => 'Employee accountability',
        'other' => 'Other',
    ];

    protected $table = 'log_asset_policies';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['department_ids' => 'array', 'archived_at' => 'immutable_datetime'];
    }

    /** @return HasMany<AssetPolicyVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(AssetPolicyVersion::class, 'policy_id')->orderByDesc('version');
    }
}
