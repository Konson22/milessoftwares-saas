<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * A procurement policy profile (ADR-0041 D10): rules that differ from the
 * organization's for some funding (a donor, a fund). Only the keys present
 * in overrides differ; the rest follow the organization.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $name_key
 * @property string|null $description
 * @property string|null $funding_match
 * @property array<string, mixed> $overrides min_quotations, method_limits, late_policy, committee_methods, require_conflict_declaration, sealed_methods
 * @property bool $active
 */
class PolicyProfile extends Model
{
    use TenantModel;

    protected $table = 'procurement_policy_profiles';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['overrides' => 'array', 'active' => 'boolean'];
    }
}
