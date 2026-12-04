<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A request to cancel a posted sale. The sale stays posted until someone
 * other than the requester and the seller approves. Only a reversal whose
 * fuel never left the tank, or came back to it, returns litres to stock.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $fuel_sale_id
 * @property string $shift_id
 * @property string $type
 * @property string $reason
 * @property bool $restores_stock
 * @property string $status
 * @property string $requested_by
 * @property string|null $decided_by
 * @property string|null $decision_note
 * @property-read FuelSale $sale
 */
class SaleReversal extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** Recorded but the nozzle was never used for it. */
    public const NOT_DISPENSED = 'not_dispensed';

    /** The same fill recorded twice. */
    public const DUPLICATE = 'duplicate';

    /** Fuel was dispensed, then put back into the tank. */
    public const FUEL_RETURNED = 'fuel_returned';

    /** Fuel was dispensed; the money is given back. */
    public const REFUND = 'refund';

    /** Fuel was dispensed; the sale was recorded wrongly and is replaced. */
    public const CORRECTION = 'correction';

    public const TYPES = [self::NOT_DISPENSED, self::DUPLICATE, self::FUEL_RETURNED, self::REFUND, self::CORRECTION];

    /** Types where the fuel is (back) in the tank. */
    public const RESTORING = [self::NOT_DISPENSED, self::DUPLICATE, self::FUEL_RETURNED];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'restores_stock' => 'boolean',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<FuelSale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(FuelSale::class, 'fuel_sale_id');
    }
}
