<?php

namespace App\Models;

use App\Enums\ApprovalPolicy;
use App\Enums\HallStatus;
use Database\Factories\HallFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * @property int $id
 * @property string $organization_id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property string|null $location
 * @property int $capacity
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $contact_email
 * @property HallStatus $status
 * @property ApprovalPolicy $approval_policy
 * @property int|null $auto_approve_max_minutes
 * @property-read Collection<int, HallSchedule> $schedules
 * @property-read Collection<int, Equipment> $equipment
 * @property-read Collection<int, User> $managers
 * @property-read Collection<int, User> $autoApprovers
 * @property-read Collection<int, HallPhoto> $photos
 */
class Hall extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<HallFactory> */
    use HasFactory;

    protected $fillable = [
        'name', 'code', 'description', 'location', 'capacity', 'contact_name', 'contact_phone',
        'contact_email', 'status', 'approval_policy', 'auto_approve_max_minutes',
    ];

    protected function casts(): array
    {
        return [
            'status' => HallStatus::class,
            'approval_policy' => ApprovalPolicy::class,
            'capacity' => 'integer',
            'auto_approve_max_minutes' => 'integer',
        ];
    }

    /** @return BelongsToMany<User, $this> */
    public function managers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'hall_managers');
    }

    /** @return BelongsToMany<User, $this> */
    public function autoApprovers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'hall_auto_approvers');
    }

    /** @return BelongsToMany<Equipment, $this> */
    public function equipment(): BelongsToMany
    {
        return $this->belongsToMany(Equipment::class, 'hall_equipment')->withPivot('quantity');
    }

    /** @return HasMany<HallSchedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(HallSchedule::class)->orderBy('weekday');
    }

    /** @return HasMany<HallPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(HallPhoto::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<HallBlock, $this> */
    public function blocks(): HasMany
    {
        return $this->hasMany(HallBlock::class);
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function scheduleFor(int $isoWeekday): ?HallSchedule
    {
        return $this->schedules->firstWhere('weekday', $isoWeekday);
    }
}
