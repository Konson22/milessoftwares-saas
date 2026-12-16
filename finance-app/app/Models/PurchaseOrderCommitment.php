<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A purchase order issued in Procurement, held as a commitment: what is
 * still to be billed counts against budgets (App\Finance\BudgetControl).
 * Amounts in the books' currency.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $source_app
 * @property string $source_order_id
 * @property string $number
 * @property int $revision the order's revision this row reflects
 * @property string|null $supplier_name
 * @property string|null $account_id the expense account it is committed to
 * @property CarbonImmutable $issued_on
 * @property int $total_minor
 * @property int $billed_minor bills from Procurement naming the order
 * @property string $status open, or released (cancelled, closed, or back in draft to be amended)
 * @property string|null $released_reason
 * @property CarbonImmutable|null $released_on
 * @property-read Account|null $account
 */
class PurchaseOrderCommitment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const OPEN = 'open';

    public const RELEASED = 'released';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'total_minor' => 'integer',
            'billed_minor' => 'integer',
            'issued_on' => 'immutable_date',
            'released_on' => 'immutable_date',
        ];
    }

    /** Still to be billed, while it is open. */
    public function remainingMinor(): int
    {
        return $this->status === self::OPEN ? max(0, $this->total_minor - $this->billed_minor) : 0;
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
