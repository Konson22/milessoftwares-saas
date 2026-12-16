<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Someone Finance pays advances to (App\Finance\Advances).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $staff_number
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $payroll_reference for linking to Payroll later
 * @property bool $active
 */
class StaffMember extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /**
     * @return HasMany<StaffAdvance, $this>
     */
    public function advances(): HasMany
    {
        return $this->hasMany(StaffAdvance::class);
    }
}
