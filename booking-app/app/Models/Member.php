<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * What Booking keeps about a person in one workspace. Roles and sign-in are
 * the platform's; this is only the department their bookings default to,
 * and contact details resource managers may need.
 *
 * @property int $id
 * @property string $organization_id
 * @property string $user_id
 * @property int|null $department_id
 * @property string|null $phone
 * @property string|null $job_title
 * @property-read User $user
 * @property-read Department|null $department
 */
class Member extends Model
{
    use BelongsToTenant;

    protected $fillable = ['user_id', 'department_id', 'phone', 'job_title'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
