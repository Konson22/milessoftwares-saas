<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * An issue a maintenance record covers (one work order, several issues).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $maintenance_id
 * @property string $exception_id
 */
class MaintenanceIssue extends Model
{
    use TenantModel;

    public const UPDATED_AT = null;

    protected $table = 'log_maintenance_issues';

    protected $guarded = ['id', 'organization_id'];
}
