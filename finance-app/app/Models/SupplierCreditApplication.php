<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Part of a supplier credit left on account, set against a bill later
 * (App\Finance\SupplierAccounts::applyCredit).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $supplier_credit_id
 * @property string $bill_id
 * @property int $amount_minor
 * @property string $applied_by
 * @property CarbonImmutable $applied_at
 * @property-read Bill $bill
 */
class SupplierCreditApplication extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'applied_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<Bill, $this>
     */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
