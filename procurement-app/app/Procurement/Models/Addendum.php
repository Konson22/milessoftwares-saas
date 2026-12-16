<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A formal change to an issued solicitation (ADR-0044 Phase 4), numbered,
 * possibly moving the deadline. Never edited once published.
 *
 * @property string $id
 * @property string $sourcing_event_id
 * @property int $number
 * @property string $title
 * @property string $body
 * @property CarbonImmutable|null $previous_due_at
 * @property CarbonImmutable|null $new_due_at
 */
class Addendum extends Model
{
    use TenantModel;

    protected $table = 'sourcing_addenda';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['previous_due_at' => 'immutable_datetime', 'new_due_at' => 'immutable_datetime', 'number' => 'integer'];
    }
}
