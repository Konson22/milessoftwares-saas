<?php

namespace App\Logbook\Models;

use App\Logbook\Classification;
use App\Logbook\Models\Concerns\TenantModel;
use App\Logbook\ResourceCategories;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Something the logs are about, registered once (ADR-0026 §2.10,
 * ADR-0031): a generator, a vehicle, a cooling unit, or a monitored place
 * such as a cold room. Its id never changes; it is retired, never deleted.
 *
 * @property string|null $branch_id ADR-0040 O1: the accountable branch
 * @property string|null $asset_tag
 * @property string|null $subcategory_id ADR-0040 O2
 * @property list<array<string, mixed>>|null $spec_fields the field definitions it was registered with
 * @property string|null $invoice_reference ADR-0039 C1
 * @property string|null $lease_reference
 * @property CarbonImmutable|null $serial_flagged_at another asset has the same serial number
 * @property string|null $serial_reviewed_by
 * @property CarbonImmutable|null $serial_reviewed_at
 * @property string|null $serial_review_note
 * @property CarbonImmutable|null $lost_at
 * @property string|null $lost_reported_by
 * @property string|null $lost_note
 * @property CarbonImmutable|null $last_verified_at
 * @property string $id
 * @property string $organization_id
 * @property string $code
 * @property string $name
 * @property string $type the finer kind within its category (Car, Pickup, Diesel generator...)
 * @property string|null $category_id the broad group (Vehicles, Generators...)
 * @property string $kind asset or monitored_location
 * @property string $status active, inactive or retired
 * @property string|null $description
 * @property string|null $location_id
 * @property string|null $manufacturer
 * @property string|null $model
 * @property string|null $serial_number
 * @property string|null $responsible_id
 * @property string|null $qr_token ADR-0034: the opaque label token
 * @property array<string, mixed>|null $metadata
 * @property array<string, mixed>|null $template the template as it was at registration
 * @property bool $active true only while status is active
 * @property string|null $department_id Central's department that owns it (ADR-0033)
 * @property CarbonImmutable|null $acquired_on
 * @property string $operational_status available, restricted, under_maintenance, out_of_service or inactive
 * @property string|null $operational_note why it is not simply available
 * @property CarbonImmutable|null $operational_changed_at
 * @property string|null $barcode an existing barcode or label number (ADR-0034)
 * @property string|null $ownership_type owned, leased, rented, donated or borrowed
 * @property string|null $purchase_cost decimal, in purchase_currency
 * @property string|null $purchase_currency
 * @property string|null $supplier
 * @property string|null $purchase_reference
 * @property CarbonImmutable|null $warranty_expires_on
 * @property int|null $useful_life_months
 * @property CarbonImmutable|null $commissioned_on
 * @property string|null $condition new, good, fair, poor or unusable
 * @property string $lifecycle_stage see LIFECYCLE; `status` follows it
 * @property-read VehicleDetail|null $vehicle
 * @property-read ResourceCategory|null $category
 * @property-read Location|null $location
 * @property-read User|null $responsible
 */
class LogResource extends Model
{
    use TenantModel;

    public const KINDS = ['asset', 'monitored_location'];

    public const STATUSES = ['active', 'inactive', 'retired'];

    /** ADR-0033 §2.6: the stored override of availability, changed through Availability::change(). */
    public const OPERATIONAL = [
        'available' => 'Available', 'restricted' => 'Restricted', 'under_maintenance' => 'Under maintenance',
        'out_of_service' => 'Out of service', 'inactive' => 'Inactive',
    ];

    /** ADR-0034: where the asset is in its life, apart from whether it can be used today. */
    public const LIFECYCLE = [
        'registered' => 'Registered', 'received' => 'Received', 'commissioned' => 'Commissioned', 'active' => 'Active',
        'temporarily_inactive' => 'Temporarily inactive', 'decommissioned' => 'Decommissioned', 'disposed' => 'Disposed',
        'retired' => 'Retired',
    ];

    public const OWNERSHIP = ['owned' => 'Owned', 'leased' => 'Leased', 'rented' => 'Rented', 'donated' => 'Donated', 'borrowed' => 'Borrowed'];

    /** ADR-0039 C1: the RFP's six conditions ("unusable" is shown as Unserviceable). */
    public const CONDITIONS = ['new' => 'New', 'good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor', 'damaged' => 'Damaged', 'unusable' => 'Unserviceable'];

    /** The older status each lifecycle stage means: only commissioned and active assets take new records. */
    public static function statusFor(string $stage): string
    {
        return match ($stage) {
            'commissioned', 'active' => 'active',
            'decommissioned', 'disposed', 'retired' => 'retired',
            default => 'inactive',
        };
    }

    protected $table = 'log_resources';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['active' => true, 'status' => 'active', 'kind' => 'asset', 'operational_status' => 'available', 'lifecycle_stage' => 'active'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean', 'metadata' => 'array', 'template' => 'array',
            'acquired_on' => 'immutable_date', 'operational_changed_at' => 'immutable_datetime',
            'warranty_expires_on' => 'immutable_date', 'commissioned_on' => 'immutable_date',
            'serial_flagged_at' => 'immutable_datetime', 'serial_reviewed_at' => 'immutable_datetime',
            'lost_at' => 'immutable_datetime', 'last_verified_at' => 'immutable_datetime', 'spec_fields' => 'array',
            'purchase_cost' => 'decimal:2', 'useful_life_months' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // `active` is what entry forms and older code read: it follows the status.
        // Every asset sits in a category: the one its type falls in, unless one is chosen.
        static::creating(function (LogResource $resource) {
            $resource->category_id ??= ResourceCategories::guess($resource->type)?->id;
        });
        // ADR-0040 O2: every asset has a subcategory; the free-text type follows its name.
        static::saving(function (LogResource $resource) {
            if ($resource->kind !== 'asset' || $resource->category_id === null) {
                return;
            }
            if ($resource->isDirty('subcategory_id') && $resource->subcategory_id !== null) {
                $resource->type = (string) (ResourceSubcategory::query()->whereKey($resource->subcategory_id)->value('name') ?? $resource->type);
            } elseif ($resource->subcategory_id === null || $resource->isDirty(['type', 'category_id'])) {
                $resource->subcategory_id = Classification::subcategoryFor($resource->category_id, (string) $resource->type)?->id;
            }
        });
        static::saving(function (LogResource $resource) {
            // ADR-0034: the lifecycle stage leads; older forms that send a status move the stage.
            if ($resource->isDirty('lifecycle_stage')) {
                $resource->status = self::statusFor($resource->lifecycle_stage);
            } elseif ($resource->isDirty('status') && self::statusFor($resource->lifecycle_stage) !== $resource->status) {
                $resource->lifecycle_stage = match ($resource->status) {
                    'active' => 'active',
                    'retired' => 'retired',
                    default => 'temporarily_inactive',
                };
            } elseif ($resource->isDirty('active') && ! $resource->isDirty('status')) {
                $status = $resource->active ? 'active' : ($resource->status === 'retired' ? 'retired' : 'inactive');
                if (self::statusFor($resource->lifecycle_stage) !== $status) {
                    $resource->lifecycle_stage = $resource->active ? 'active' : ($status === 'retired' ? 'retired' : 'temporarily_inactive');
                }
            }
            if ($resource->isDirty('status')) {
                $resource->active = $resource->status === 'active';
            } elseif ($resource->isDirty('active')) {
                $resource->status = $resource->active ? 'active' : ($resource->status === 'retired' ? 'retired' : 'inactive');
            }
        });
    }

    /** @return HasOne<VehicleDetail, $this> */
    public function vehicle(): HasOne
    {
        return $this->hasOne(VehicleDetail::class, 'log_resource_id');
    }

    /** @return BelongsTo<ResourceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ResourceCategory::class, 'category_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<User, $this> */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    /** The log sheets that record it. @return BelongsToMany<LogSheet, $this> */
    public function sheets(): BelongsToMany
    {
        return $this->belongsToMany(LogSheet::class, 'log_sheet_resources', 'log_resource_id', 'log_sheet_id')
            ->withPivot(['id', 'organization_id', 'created_by'])->withTimestamps();
    }

    public function label(): string
    {
        return "{$this->code} · {$this->name}";
    }
}
