<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A physical verification count (ADR-0034 §19): the assets expected in a
 * place, department or category, each checked, then reconciled.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $title
 * @property string|null $location_id
 * @property string|null $department_id
 * @property string|null $category_id
 * @property string $status
 * @property string|null $notes
 * @property string $started_by
 * @property string|null $closed_by
 * @property CarbonImmutable|null $closed_at
 * @property array<string, int>|null $summary
 * @property CarbonImmutable|null $created_at
 */
class Verification extends Model
{
    use TenantModel;

    public const RESULTS = ['found' => 'Found', 'missing' => 'Missing', 'damaged' => 'Damaged', 'elsewhere' => 'Found elsewhere'];

    protected $table = 'log_verifications';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['closed_at' => 'immutable_datetime', 'summary' => 'array'];
    }

    /** @return HasMany<VerificationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(VerificationItem::class, 'verification_id');
    }
}
