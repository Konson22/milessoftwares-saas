<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A question about a sourcing event and its answer (ADR-0044 Phase 4).
 * Shared answers reach every invited supplier without saying who asked.
 *
 * @property string $id
 * @property string $sourcing_event_id
 * @property string|null $supplier_id
 * @property string $asked_by
 * @property string $question
 * @property string|null $answer
 * @property bool $shared
 * @property CarbonImmutable|null $answered_at
 * @property CarbonImmutable $created_at
 */
class Clarification extends Model
{
    use TenantModel;

    protected $table = 'sourcing_clarifications';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['shared' => 'boolean', 'answered_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
