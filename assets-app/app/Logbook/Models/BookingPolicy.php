<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How assets of a category, or one asset (which wins), may be booked
 * (ADR-0036 A5). Assets with no policy stay out of booking, as before.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $category_id
 * @property string|null $log_resource_id
 * @property string $usage see USAGES
 * @property bool $approval_required
 * @property list<string>|null $department_ids null = any department
 * @property list<string>|null $roles null = any role
 * @property int|null $min_minutes
 * @property int|null $max_minutes
 * @property int|null $advance_days how far ahead it may be booked
 * @property string|null $checkout_sheet_id
 * @property string|null $return_sheet_id
 * @property list<string>|null $accessories
 * @property string|null $licence_class
 * @property bool $extensions_allowed
 * @property bool $temporary_custody
 * @property bool $exclusive_use ADR-0037 A10: one session at a time
 * @property string|null $manager_id
 * @property string|null $notes
 * @property string|null $updated_by
 * @property CarbonImmutable|null $updated_at
 * @property-read ResourceCategory|null $category
 * @property-read LogResource|null $resource
 */
class BookingPolicy extends Model
{
    use TenantModel;

    public const USAGES = [
        'not_bookable' => 'Not bookable',
        'permanent' => 'Permanently assigned',
        'shared' => 'Shared internal use',
        'temporary' => 'Temporary assignment',
        'internal' => 'Internal reservation',
        'external' => 'External rental',
        'both' => 'Internal and external use',
        'restricted' => 'Restricted use',
    ];

    /** Usages an internal booking may be made for. */
    public const INTERNAL = ['shared', 'temporary', 'internal', 'both', 'restricted'];

    /** Usages an outbound hire may be made for. */
    public const EXTERNAL = ['external', 'both'];

    protected $table = 'log_booking_policies';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'approval_required' => 'boolean',
            'department_ids' => 'array',
            'roles' => 'array',
            'accessories' => 'array',
            'extensions_allowed' => 'boolean',
            'temporary_custody' => 'boolean',
            'exclusive_use' => 'boolean',
            'min_minutes' => 'integer',
            'max_minutes' => 'integer',
            'advance_days' => 'integer',
        ];
    }

    /** @return BelongsTo<ResourceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ResourceCategory::class, 'category_id');
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'log_resource_id');
    }
}
