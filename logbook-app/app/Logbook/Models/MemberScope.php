<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a member reaches in the Asset app (ADR-0040 O1): the whole
 * organization, a branch or an office. What they may do comes from their
 * roles; where, from these rows.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $user_id
 * @property string $scope_type organization, branch, office
 * @property string|null $scope_id
 * @property string|null $created_by
 */
class MemberScope extends Model
{
    use TenantModel;

    protected $table = 'log_member_scopes';

    protected $guarded = ['id', 'organization_id'];
}
