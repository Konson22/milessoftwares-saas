<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A temporary replacement standing in for a faulty or unavailable asset
 * (ADR-0039 phase A2, brief §15).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $original_resource_id
 * @property string $replacement_resource_id
 * @property string $holder_type user or person
 * @property string $holder_id
 * @property string $reason
 * @property string|null $maintenance_id
 * @property string $replacement_assignment_id
 * @property CarbonImmutable $issued_on
 * @property CarbonImmutable $expected_return_on
 * @property string $status open or resolved
 * @property string|null $resolution see RESOLUTIONS
 * @property string|null $resolution_note
 * @property string|null $resolved_by
 * @property CarbonImmutable|null $resolved_at
 * @property string $created_by
 * @property-read LogResource $original
 * @property-read LogResource $replacement
 * @property-read Maintenance|null $maintenance
 * @property-read ResourceAssignment $replacementAssignment
 */
class AssetReplacement extends Model
{
    use TenantModel;

    public const RESOLUTIONS = [
        'replacement_returned' => 'Replacement returned',
        'made_permanent' => 'Made a permanent assignment',
        'other' => 'Other authorized resolution',
    ];

    protected $table = 'log_asset_replacements';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['issued_on' => 'immutable_date', 'expected_return_on' => 'immutable_date', 'resolved_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function original(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'original_resource_id');
    }

    /** @return BelongsTo<LogResource, $this> */
    public function replacement(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'replacement_resource_id');
    }

    /** @return BelongsTo<Maintenance, $this> */
    public function maintenance(): BelongsTo
    {
        return $this->belongsTo(Maintenance::class, 'maintenance_id');
    }

    /** @return BelongsTo<ResourceAssignment, $this> */
    public function replacementAssignment(): BelongsTo
    {
        return $this->belongsTo(ResourceAssignment::class, 'replacement_assignment_id');
    }
}
