<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A branch of the organization (ADR-0040 O1). Exactly one is the main
 * branch, the headquarters' own operations.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $code
 * @property bool $is_main
 * @property string|null $manager_id a staff member (log_people)
 * @property string|null $country
 * @property string|null $region
 * @property string|null $city
 * @property string|null $address
 * @property string|null $phone
 * @property string|null $email
 * @property CarbonImmutable|null $opened_on
 * @property string|null $description
 * @property string $status active, inactive, closed
 */
class Branch extends Model
{
    use TenantModel;

    public const STATUSES = ['active' => 'Active', 'inactive' => 'Inactive', 'closed' => 'Closed'];

    protected $table = 'log_branches';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['is_main' => 'boolean', 'opened_on' => 'immutable_date'];
    }
}
