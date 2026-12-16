<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A framework agreement / long-term arrangement (ADR-0044 Phase 6): fixed
 * prices from one supplier for a product range, within dates and an
 * optional ceiling; orders are called off against it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $number
 * @property string $title
 * @property string $supplier_id
 * @property string|null $category_id
 * @property string|null $sourcing_event_id
 * @property string $currency
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property int|null $ceiling_minor
 * @property string|null $terms
 * @property string $status draft, active, expired or terminated
 * @property string|null $status_reason
 * @property string $created_by
 * @property string|null $activated_by
 * @property-read Supplier $supplier
 * @property-read Collection<int, FrameworkItem> $items
 */
class FrameworkAgreement extends Model
{
    use TenantModel;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'ceiling_minor' => 'integer', 'activated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<FrameworkItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(FrameworkItem::class)->orderBy('line_no');
    }

    /** @return HasMany<PurchaseOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }
}
