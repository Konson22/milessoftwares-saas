<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A replaced version of an offer (ADR-0044 Phase 4), kept for the record.
 * payload is JSON, or its encryption when the event was sealed.
 *
 * @property string $quotation_id
 * @property int $revision
 * @property int $round
 * @property string $payload
 * @property bool $sealed
 */
class QuotationRevision extends Model
{
    use TenantModel;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['sealed' => 'boolean', 'revision' => 'integer', 'round' => 'integer'];
    }

    /** @return BelongsTo<Quotation, $this> */
    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }
}
