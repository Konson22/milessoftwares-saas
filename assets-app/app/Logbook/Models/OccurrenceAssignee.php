<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * Who may meet an expected entry and is reminded of it (ADR-0037 A9),
 * fixed when it is made. An occurrence without any is open to whoever
 * may write on its sheet.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $occurrence_id
 * @property string $user_id
 */
class OccurrenceAssignee extends Model
{
    use TenantModel;

    public $timestamps = false;

    protected $table = 'log_occurrence_assignees';

    protected $guarded = ['id', 'organization_id'];
}
