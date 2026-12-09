<?php

namespace App\Models;

use App\Enums\ApprovalPolicy;
use App\Enums\CapacityMode;
use App\Enums\HoursMode;
use App\Enums\ResourceKind;
use Database\Factories\ResourceTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A workspace-defined category of resources ("Meeting room", "Vehicle")
 * with the defaults its resources start from.
 *
 * @property int $id
 * @property string $organization_id
 * @property string $name
 * @property string $code
 * @property ResourceKind $kind
 * @property string|null $description
 * @property CapacityMode $capacity_mode
 * @property HoursMode $hours_mode
 * @property array<string, int>|null $rules
 * @property list<array{key: string, label: string, type: string}>|null $fields
 * @property ApprovalPolicy|null $approval_policy
 * @property bool $is_active
 * @property int $sort_order
 */
class ResourceType extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ResourceTypeFactory> */
    use HasFactory;

    protected $fillable = [
        'name', 'code', 'kind', 'description', 'capacity_mode', 'hours_mode', 'rules', 'fields',
        'approval_policy', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ResourceKind::class,
            'capacity_mode' => CapacityMode::class,
            'hours_mode' => HoursMode::class,
            'approval_policy' => ApprovalPolicy::class,
            'rules' => 'array',
            'fields' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return HasMany<\App\Models\Resource, $this> */
    public function resources(): HasMany
    {
        return $this->hasMany(Resource::class);
    }
}
