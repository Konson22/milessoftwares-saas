<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A delivery-note record: what arrived against an order, when, the supplier's note number, and who
 * recorded it. The note itself is attached as a document (Attachments, 'delivery-notes').
 *
 * @property string $id
 * @property string $organization_id
 * @property string $purchase_order_id
 * @property string|null $reference the supplier's delivery note number
 * @property CarbonImmutable $received_on
 * @property int $amount_minor worth of what arrived
 * @property array<string, int>|null $lines quantity received in thousandths, by order line id
 * @property string $received_by
 */
class PurchaseOrderReceipt extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['received_on' => 'immutable_date', 'amount_minor' => 'integer', 'lines' => 'array'];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }
}
