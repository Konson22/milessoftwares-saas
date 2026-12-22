<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One line of an order raised in Finance. Quantities are in thousandths so a line can be 2.5 units.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $purchase_order_id
 * @property int $position
 * @property string $description
 * @property int $quantity_milli
 * @property int $unit_minor
 * @property int $amount_minor quantity x unit price, rounded to the minor unit
 * @property int $received_milli
 */
class PurchaseOrderLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'unit_minor' => 'integer', 'amount_minor' => 'integer', 'received_milli' => 'integer'];
    }

    /** What is worth `$milli` thousandths of this line: all of it when everything arrived. */
    public function valueOf(int $milli): int
    {
        return $milli >= $this->quantity_milli ? $this->amount_minor : min($this->amount_minor, intdiv($milli * $this->unit_minor + 500, 1000));
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }
}
