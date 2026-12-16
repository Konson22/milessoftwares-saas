<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A withholding tax rate the organization deducts from supplier payments
 * (App\Finance\Withholding). Its rate never changes once used: a new rate
 * is a new code, with the dates each applies.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $code
 * @property string $name
 * @property int $rate_bp basis points: 600 is 6%
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property bool $active
 */
class WithholdingRate extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'rate_bp' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'active' => 'boolean',
        ];
    }

    public function label(): string
    {
        return "{$this->code} ".rtrim(rtrim(number_format($this->rate_bp / 100, 2, '.', ''), '0'), '.').'%';
    }

    public function appliesOn(CarbonImmutable $day): bool
    {
        return $this->active
            && ($this->starts_on === null || ! $day->lessThan($this->starts_on))
            && ($this->ends_on === null || ! $day->greaterThan($this->ends_on));
    }

    /** Withheld from a gross amount, rounded half up. */
    public function withheldFrom(int $grossMinor): int
    {
        return intdiv($grossMinor * $this->rate_bp + 5000, 10000);
    }
}
