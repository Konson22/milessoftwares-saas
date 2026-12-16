<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * Who approves a type of request, in one or two steps (ADR-0039 D1).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $request_type
 * @property string|null $branch_id
 * @property string|null $department_id
 * @property string|null $category_id
 * @property string|null $step1_approver_id null: anyone with the approve permission
 * @property bool $two_steps
 * @property string|null $step2_approver_id
 * @property int $due_days
 * @property string|null $escalate_to
 * @property bool $active
 * @property string $created_by
 */
class ApprovalRule extends Model
{
    use TenantModel;

    protected $table = 'log_approval_rules';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['two_steps' => 'boolean', 'active' => 'boolean', 'due_days' => 'integer'];
    }
}
