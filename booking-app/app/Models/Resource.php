<?php

namespace App\Models;

use App\Enums\ApprovalPolicy;
use App\Enums\CapacityMode;
use App\Enums\HoursMode;
use App\Enums\ResourceKind;
use App\Enums\ResourceStatus;
use Database\Factories\ResourceFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Something that can be booked: a space, an asset, later a provider's time
 * (ADR-0042). Never deleted (bookings keep pointing at it): a resource no
 * longer used is set Inactive.
 *
 * @property int $id
 * @property string $organization_id
 * @property int $resource_type_id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property string|null $location
 * @property CapacityMode $capacity_mode
 * @property int $quantity
 * @property int|null $seats
 * @property HoursMode $hours_mode
 * @property array<string, mixed>|null $details
 * @property array<string, int>|null $rules
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $contact_email
 * @property ResourceStatus $status
 * @property ApprovalPolicy $approval_policy
 * @property int|null $auto_approve_max_minutes
 * @property-read ResourceType $type
 * @property-read Collection<int, ResourceSchedule> $schedules
 * @property-read Collection<int, User> $managers
 * @property-read Collection<int, User> $autoApprovers
 * @property-read Collection<int, ResourcePhoto> $photos
 */
class Resource extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ResourceFactory> */
    use HasFactory;

    protected $fillable = [
        'resource_type_id', 'name', 'code', 'description', 'location', 'capacity_mode', 'quantity', 'seats',
        'hours_mode', 'details', 'rules', 'contact_name', 'contact_phone', 'contact_email', 'status',
        'approval_policy', 'auto_approve_max_minutes',
    ];

    protected function casts(): array
    {
        return [
            'capacity_mode' => CapacityMode::class,
            'hours_mode' => HoursMode::class,
            'status' => ResourceStatus::class,
            'approval_policy' => ApprovalPolicy::class,
            'details' => 'array',
            'rules' => 'array',
            'quantity' => 'integer',
            'seats' => 'integer',
            'auto_approve_max_minutes' => 'integer',
        ];
    }

    /** @return BelongsTo<ResourceType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(ResourceType::class, 'resource_type_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function managers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'resource_managers');
    }

    /** @return BelongsToMany<User, $this> */
    public function autoApprovers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'resource_auto_approvers');
    }

    /** @return HasMany<ResourceSchedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(ResourceSchedule::class)->orderBy('weekday');
    }

    /** @return HasMany<ResourcePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ResourcePhoto::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<ResourceBlock, $this> */
    public function blocks(): HasMany
    {
        return $this->hasMany(ResourceBlock::class);
    }

    /** @return HasMany<BookingLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BookingLine::class);
    }

    public function kind(): ResourceKind
    {
        return $this->type->kind;
    }

    public function isPooled(): bool
    {
        return $this->capacity_mode === CapacityMode::Pooled;
    }

    public function scheduleFor(int $isoWeekday): ?ResourceSchedule
    {
        return $this->schedules->firstWhere('weekday', $isoWeekday);
    }

    /** "3 × Projector" or "Board room". */
    public function describeQuantity(int $quantity): string
    {
        return $this->isPooled() ? "{$quantity} × {$this->name}" : $this->name;
    }
}
