<?php

namespace App\Models;

use App\Support\People;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A platform user who has signed in to Booking, or who is one of the
 * workspace's Booking people (App\Support\People). The id is the platform
 * subject (immutable); name and email come from the platform. Nothing here
 * grants access: the platform decides that on every request, and
 * permissions() reads it.
 *
 * @property string $id
 * @property string $name
 * @property string|null $email
 * @property CarbonImmutable $created_at
 * @property-read Member|null $member
 */
#[Hidden(['remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['name', 'email'];

    /** @var list<int>|null */
    private ?array $managedResourceCache = null;

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * This person in the current workspace (department, phone, job title).
     *
     * @return HasOne<Member, $this>
     */
    public function member(): HasOne
    {
        return $this->hasOne(Member::class);
    }

    /** @return BelongsToMany<\App\Models\Resource, $this> */
    public function managedResources(): BelongsToMany
    {
        return $this->belongsToMany(Resource::class, 'resource_managers');
    }

    /**
     * Booking's permissions (without the "booking." prefix) this person holds
     * in the current workspace, as the platform grants them.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        return People::permissionsOf($this);
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * Ids of the resources this person runs (in the current workspace).
     *
     * @return list<int>
     */
    public function managedResourceIds(): array
    {
        return $this->managedResourceCache ??= array_values($this->managedResources()->pluck('resources.id')->map(fn ($id) => (int) $id)->all());
    }

    public function manages(Resource|int $resource): bool
    {
        return in_array($resource instanceof Resource ? $resource->id : $resource, $this->managedResourceIds(), true);
    }

    public function forgetAccessCache(): void
    {
        $this->managedResourceCache = null;
        People::forget($this->id);
    }

    public function departmentId(): ?int
    {
        return $this->member?->department_id;
    }

    /**
     * Where e-mail goes: the platform account's address, when it has one
     * (username accounts have none).
     */
    public function routeNotificationForMail(): ?string
    {
        return $this->email !== null && str_contains($this->email, '@') ? $this->email : null;
    }
}
