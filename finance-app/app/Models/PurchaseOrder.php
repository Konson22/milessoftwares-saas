<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A purchase order raised in Finance (App\Finance\PurchaseOrders). Once approved it is held as a
 * PurchaseOrderCommitment, which budgets and bills use. Amounts in the books' currency.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $number
 * @property string $supplier_id
 * @property string $account_id
 * @property CarbonImmutable $order_date
 * @property string $description
 * @property int $total_minor
 * @property int $received_minor goods or services confirmed received (three-way match)
 * @property bool $three_way bills may only be matched up to what was received
 * @property string $status pending, approved or cancelled
 * @property string $prepared_by
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $cancelled_reason
 * @property string|null $commitment_id
 * @property-read Supplier $supplier
 * @property-read Account $account
 * @property-read PurchaseOrderCommitment|null $commitment
 */
class PurchaseOrder extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'order_date' => 'immutable_date',
            'approved_at' => 'immutable_datetime',
            'total_minor' => 'integer',
            'received_minor' => 'integer',
            'three_way' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<PurchaseOrderCommitment, $this>
     */
    public function commitment(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderCommitment::class, 'commitment_id');
    }

    /**
     * @return HasMany<PurchaseOrderLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('position');
    }

    /** @return HasMany<PurchaseOrderReceipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(PurchaseOrderReceipt::class)->orderBy('received_on')->orderBy('created_at');
    }
}
