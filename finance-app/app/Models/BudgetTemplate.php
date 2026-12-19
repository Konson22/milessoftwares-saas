<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A donor's budget layout, reusable (App\Finance\BudgetTemplates).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property int $version
 * @property string|null $donor_id
 * @property int|null $indirect_limit_bp most that indirect lines may take of the total, in basis points
 * @property string|null $notes
 * @property bool $active
 * @property-read Donor|null $donor
 * @property-read Collection<int, BudgetTemplateLine> $lines
 */
class BudgetTemplate extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'version' => 'integer', 'indirect_limit_bp' => 'integer'];
    }

    /** @return BelongsTo<Donor, $this> */
    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    /** @return HasMany<BudgetTemplateLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BudgetTemplateLine::class)->orderBy('position');
    }
}
