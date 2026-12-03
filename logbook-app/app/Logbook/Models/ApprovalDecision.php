<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One approval step decided on a record (ADR-0039 D1). Append-only.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $rule_id
 * @property int $step
 * @property string $decision approve or reject
 * @property string $decided_by
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 */
class ApprovalDecision extends Model
{
    use TenantModel;

    public const UPDATED_AT = null;

    protected $table = 'log_approval_decisions';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['step' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
