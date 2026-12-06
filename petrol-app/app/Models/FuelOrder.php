<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A customer's order for fuel delivered by the station: requested,
 * scheduled (vehicle and driver), loaded (the sale, billed to the
 * customer's account), delivered; or cancelled before loading.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $number
 * @property string $customer_id
 * @property string $fuel_product_id
 * @property int $ordered_milli
 * @property string $address
 * @property string|null $contact_phone
 * @property CarbonImmutable|null $wanted_at
 * @property string $payment
 * @property string $status
 * @property string|null $vehicle_id
 * @property string|null $driver_id
 * @property CarbonImmutable|null $scheduled_for
 * @property string|null $fuel_sale_id
 * @property int|null $loaded_milli
 * @property int|null $total_minor
 * @property string|null $currency
 * @property CarbonImmutable|null $loaded_at
 * @property CarbonImmutable|null $delivered_at
 * @property string|null $received_by
 * @property string|null $delivery_note
 * @property int $paid_minor
 * @property CarbonImmutable|null $paid_at
 * @property string|null $notes
 * @property string|null $cancel_reason
 * @property string $created_by
 */
class FuelOrder extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const REQUESTED = 'requested';

    public const SCHEDULED = 'scheduled';

    public const LOADED = 'loaded';

    public const DELIVERED = 'delivered';

    public const CANCELLED = 'cancelled';

    /** Billed to the customer's account. */
    public const ACCOUNT = 'account';

    /** The customer pays the driver in cash on delivery. */
    public const ON_DELIVERY = 'on_delivery';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'ordered_milli' => 'integer',
            'loaded_milli' => 'integer',
            'total_minor' => 'integer',
            'paid_minor' => 'integer',
            'wanted_at' => 'immutable_datetime',
            'scheduled_for' => 'immutable_datetime',
            'loaded_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<FuelProduct, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(FuelProduct::class, 'fuel_product_id');
    }

    /** @return BelongsTo<DeliveryVehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(DeliveryVehicle::class, 'vehicle_id');
    }

    /** @return BelongsTo<Attendant, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Attendant::class, 'driver_id');
    }

    /** @return BelongsTo<FuelSale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(FuelSale::class, 'fuel_sale_id');
    }

    /** What is still to pay on a cash-on-delivery order. */
    public function dueMinor(): int
    {
        return $this->payment === self::ON_DELIVERY && $this->total_minor !== null
            ? max(0, $this->total_minor - $this->paid_minor)
            : 0;
    }
}
