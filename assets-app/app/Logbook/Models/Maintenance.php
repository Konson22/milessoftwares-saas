<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One maintenance record (ADR-0034 decision 6): a request, approved or
 * rejected, assigned as a work order, worked, completed and verified by
 * someone else. Corrective (from issues) or preventive (from a plan).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $resource_id
 * @property string|null $plan_id
 * @property string|null $plan_cycle
 * @property string $kind
 * @property string $title
 * @property string|null $description
 * @property string $priority
 * @property string $status
 * @property bool $take_out_of_service
 * @property bool $blocks_use the planned period blocks bookings (ADR-0036 A6)
 * @property CarbonImmutable|null $planned_from
 * @property CarbonImmutable|null $planned_to
 * @property string|null $requested_by
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property string|null $assignee_id
 * @property string|null $provider
 * @property string|null $warranty_claim_reference ADR-0039 A2
 * @property CarbonImmutable|null $due_on
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property string|null $completed_by
 * @property string|null $work_done
 * @property string|null $parts_used
 * @property string|null $labour_hours
 * @property string|null $cost
 * @property string|null $cost_currency
 * @property string|null $rental_agreement_id done during a rental (ADR-0035)
 * @property string|null $client_key the phone's key when it requested it (ADR-0034 phase 4)
 * @property string|null $reading
 * @property string|null $reading_measure
 * @property CarbonImmutable|null $verified_at
 * @property string|null $verified_by
 * @property string|null $verification_note
 * @property string|null $cancelled_reason
 * @property string|null $availability_before
 * @property int $revision
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read LogResource $resource
 * @property-read MaintenancePlan|null $plan
 * @property-read User|null $assignee
 */
class Maintenance extends Model
{
    use TenantModel;

    public const STATUSES = [
        'requested' => 'Requested', 'approved' => 'Approved', 'assigned' => 'Work order', 'in_progress' => 'In progress',
        'completed' => 'Awaiting verification', 'verified' => 'Verified', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled',
    ];

    /** Still to be done. */
    public const OPEN = ['requested', 'approved', 'assigned', 'in_progress'];

    /** Finished one way or another: nothing more happens. */
    public const ENDED = ['verified', 'rejected', 'cancelled'];

    public const KINDS = ['corrective' => 'Corrective', 'preventive' => 'Preventive'];

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    protected $table = 'log_maintenance';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => 'requested', 'kind' => 'corrective', 'priority' => 'normal', 'take_out_of_service' => false, 'revision' => 1];

    protected function casts(): array
    {
        return [
            'take_out_of_service' => 'boolean',
            'blocks_use' => 'boolean',
            'planned_from' => 'immutable_datetime',
            'planned_to' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'due_on' => 'immutable_date',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'cost' => 'decimal:2',
            'labour_hours' => 'decimal:2',
            'reading' => 'decimal:1',
            'revision' => 'integer',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function overdue(?CarbonImmutable $today = null): bool
    {
        return $this->isOpen() && $this->due_on !== null && $this->due_on->lt(($today ?? CarbonImmutable::today())->startOfDay());
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'resource_id');
    }

    /** @return BelongsTo<MaintenancePlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /** @return BelongsToMany<LogException, $this> */
    public function issues(): BelongsToMany
    {
        return $this->belongsToMany(LogException::class, 'log_maintenance_issues', 'maintenance_id', 'exception_id');
    }

    /** @return HasMany<WorkFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(WorkFile::class, 'maintenance_id')->orderBy('created_at');
    }
}
