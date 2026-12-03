<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One physical issue or return of an asset (ADR-0039 phase A2, brief §16).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $kind issue or return
 * @property string $log_resource_id
 * @property string $assignment_id the custody it starts or ends
 * @property string $holder_type user, person, department or location
 * @property string $holder_id
 * @property string $status issued, awaiting_receipt, received, cancelled
 * @property string $source custody, transfer or replacement
 * @property string|null $source_reference
 * @property list<string>|null $accessories issued, or brought back
 * @property list<string>|null $missing_accessories
 * @property string|null $condition
 * @property string|null $faults
 * @property bool $damaged
 * @property string|null $return_location_id
 * @property string|null $remarks
 * @property string|null $officer_id
 * @property CarbonImmutable|null $officer_confirmed_at
 * @property CarbonImmutable|null $holder_acknowledged_at
 * @property string|null $holder_ack_method in_app, paper, not_required
 * @property string|null $holder_ack_recorded_by
 * @property string|null $holder_ack_note
 * @property string $created_by
 * @property string|null $cancelled_by
 * @property CarbonImmutable|null $created_at
 * @property string|null $accountable_person_id an office's accountable custodian, who acknowledges (ADR-0040 O3)
 * @property-read LogResource $resource
 * @property-read ResourceAssignment $assignment
 * @property-read Location|null $returnLocation
 * @property-read User|null $officer
 * @property-read User $creator
 */
class AssetHandover extends Model
{
    use TenantModel;

    public const STATUSES = ['issued' => 'Issued', 'awaiting_receipt' => 'Awaiting receipt', 'received' => 'Received', 'cancelled' => 'Cancelled'];

    protected $table = 'log_asset_handovers';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'accessories' => 'array', 'missing_accessories' => 'array', 'damaged' => 'boolean',
            'officer_confirmed_at' => 'immutable_datetime', 'holder_acknowledged_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }

    /** @return BelongsTo<ResourceAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ResourceAssignment::class, 'assignment_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function returnLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'return_location_id');
    }

    /** @return BelongsTo<User, $this> */
    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Whether the holder still has to acknowledge it. */
    public function awaitsHolder(): bool
    {
        return $this->holder_acknowledged_at === null && $this->status !== 'cancelled'
            && (in_array($this->holder_type, ['user', 'person'], true) || $this->accountable_person_id !== null);
    }
}
