<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A later entry reporting a problem already open on its asset, linked to
 * that issue (brief §45 D) rather than opening another.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $exception_id
 * @property string $log_entry_id
 * @property string|null $recorded_value
 * @property CarbonImmutable|null $created_at
 * @property-read Entry $entry
 */
class ExceptionEntry extends Model
{
    use TenantModel;

    public const UPDATED_AT = null;

    protected $table = 'log_exception_entries';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'log_entry_id');
    }
}
