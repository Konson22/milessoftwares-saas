<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of an asset's custody or location (ADR-0039 phase B1, brief
 * §17). Append-only: corrections are new rows pointing at this one.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $log_resource_id
 * @property string $kind see KINDS
 * @property string|null $from_branch_id ADR-0040 O4: accountable branch before and after
 * @property string|null $to_branch_id
 * @property string|null $from_assignment staff, office, store, location, department, unallocated, outside
 * @property string|null $to_assignment
 * @property string|null $from_office_id
 * @property string|null $to_office_id
 * @property string|null $from_custodian an office's accountable custodian, or the staff member
 * @property string|null $to_custodian
 * @property string|null $condition the asset's condition when it moved
 * @property string|null $received_by
 * @property string|null $path from_assignment_to_to_assignment, for searching
 * @property string|null $from_holder_type
 * @property string|null $from_holder_id
 * @property string|null $from_holder
 * @property string|null $to_holder_type
 * @property string|null $to_holder_id
 * @property string|null $to_holder
 * @property string|null $from_location_id
 * @property string|null $from_location
 * @property string|null $to_location_id
 * @property string|null $to_location
 * @property string|null $from_department_id
 * @property string|null $to_department_id
 * @property CarbonImmutable $occurred_at
 * @property string|null $reason
 * @property string|null $initiated_by
 * @property string|null $approved_by
 * @property string|null $executed_by
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $source_reference
 * @property string|null $corrects_id
 * @property CarbonImmutable|null $created_at
 * @property-read LogResource $resource
 */
class AssetMovement extends Model
{
    use TenantModel;

    public const UPDATED_AT = null;

    public const KINDS = [
        'issue' => 'Issue', 'return' => 'Return', 'reassignment' => 'Custodian reassignment', 'relocation' => 'Internal relocation',
        'transfer_dispatch' => 'Transfer dispatched', 'transfer_receipt' => 'Transfer received', 'repair_dispatch' => 'Sent for repair',
        'repair_return' => 'Back from repair', 'verification' => 'Verification correction', 'retirement' => 'Retirement',
        'disposal' => 'Disposal', 'correction' => 'Correction',
    ];

    protected $table = 'log_asset_movements';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }
}
