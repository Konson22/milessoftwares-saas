<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * A department, kept by the Asset app (ADR-0040 O1). An organizational
 * unit, not a place: it may work across branches; branch_id is only its
 * home branch, when it has one.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $code
 * @property string|null $branch_id
 * @property string|null $parent_id
 * @property string|null $description
 * @property string $status active or archived
 */
class OrgDepartment extends Model
{
    use TenantModel;

    protected $table = 'log_departments';

    protected $guarded = ['id', 'organization_id'];
}
