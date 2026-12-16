<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A ledger line cleared by a match group (at most once).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $bank_match_group_id
 * @property string $journal_line_id
 */
class BankClearedLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['organization_id'];
}
