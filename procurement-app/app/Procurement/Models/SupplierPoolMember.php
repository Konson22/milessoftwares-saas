<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A supplier's place in a pool (ADR-0044 Phase 5).
 *
 * @property string $id
 * @property string $pool_id
 * @property string $supplier_id
 * @property string $status applied, admitted, rejected, suspended or withdrawn
 * @property string|null $application_note
 * @property string|null $decision_note
 * @property CarbonImmutable|null $applied_at
 * @property CarbonImmutable|null $decided_at
 * @property-read SupplierPool $pool
 * @property-read Supplier $supplier
 */
class SupplierPoolMember extends Model
{
    use TenantModel;

    public const STATUSES = ['applied', 'admitted', 'rejected', 'suspended', 'withdrawn'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['applied_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<SupplierPool, $this> */
    public function pool(): BelongsTo
    {
        return $this->belongsTo(SupplierPool::class, 'pool_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
