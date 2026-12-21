<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A donor's own report layout for a grant (RFQ 5.3.09).
 *
 * @property string $id
 * @property string $grant_id
 * @property string $name
 * @property string|null $template
 * @property string|null $created_by
 */
class DonorLayout extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    public function grant(): BelongsTo
    {
        return $this->belongsTo(Grant::class);
    }

    public function rows(): HasMany
    {
        return $this->hasMany(DonorLayoutRow::class)->orderBy('position');
    }
}
