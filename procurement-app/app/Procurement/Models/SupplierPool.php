<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dynamic supplier pool (ADR-0044 Phase 5): open for applications for
 * its whole life; its competitions invite the admitted members only.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $category_id
 * @property string|null $description
 * @property string $admission_criteria
 * @property list<string>|null $required_document_types
 * @property string $status open or closed
 * @property CarbonImmutable|null $valid_until
 * @property string $created_by
 * @property-read ProcurementCategory|null $category
 */
class SupplierPool extends Model
{
    use TenantModel;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['required_document_types' => 'array', 'valid_until' => 'immutable_date'];
    }

    public function takesApplications(): bool
    {
        return $this->status === 'open' && ($this->valid_until === null || ! $this->valid_until->isPast());
    }

    /** @return BelongsTo<ProcurementCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProcurementCategory::class);
    }

    /** @return HasMany<SupplierPoolMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(SupplierPoolMember::class, 'pool_id');
    }
}
