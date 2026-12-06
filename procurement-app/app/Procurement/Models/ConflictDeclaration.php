<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One person's conflict-of-interest declaration for one sourcing event
 * (ADR-0041 D6). "No conflict" may later become "conflict"; a declared
 * conflict is never withdrawn.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $sourcing_event_id
 * @property string $user_id
 * @property string $user_name
 * @property bool $has_conflict
 * @property string|null $details
 * @property CarbonImmutable $declared_at
 */
class ConflictDeclaration extends Model
{
    use TenantModel;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['has_conflict' => 'boolean', 'declared_at' => 'immutable_datetime'];
    }
}
