<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A correction asked for on a reviewed or finalized entry (ADR-0037 A11):
 * why, by whom, the revision it corrects, and the revision that did.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $log_entry_id
 * @property int $revision
 * @property string $reason
 * @property string $requested_by
 * @property string $requested_by_name
 * @property CarbonImmutable $requested_at
 * @property int|null $corrected_revision
 * @property CarbonImmutable|null $corrected_at
 */
class EntryCorrection extends Model
{
    use TenantModel;

    public $timestamps = false;

    protected $table = 'log_entry_corrections';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'immutable_datetime',
            'corrected_at' => 'immutable_datetime',
        ];
    }
}
