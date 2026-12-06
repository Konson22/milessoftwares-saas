<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $committee_id
 * @property string $user_id
 * @property string $user_name
 * @property string $role one of Committee::ROLES
 */
class CommitteeMember extends Model
{
    use TenantModel;

    protected $table = 'procurement_committee_members';

    protected $guarded = ['id', 'organization_id'];
}
