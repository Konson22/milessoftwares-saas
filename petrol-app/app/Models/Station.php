<?php

namespace App\Models;

use App\Petrol\Tolerances;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Local settings for one central branch used as a petrol station.
 * The branch itself stays in the platform.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $branch_id
 * @property string $code
 * @property string $collection_mode
 * @property string $sales_entry
 * @property int $low_stock_percent
 * @property string|null $hours
 * @property string|null $notes
 * @property bool $active
 * @property bool $is_main
 * @property bool $shared_pumps
 * @property array<string, bool>|null $operations
 */
class Station extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const ATTENDANT = 'attendant';

    public const CASHIER = 'cashier';

    public const BOTH = 'both';

    /** Every sale is recorded on a phone or till. */
    public const EVERY_SALE = 'every_sale';

    /**
     * Only sales billed to a customer are recorded; the meters give the rest,
     * which is cash the attendant on the nozzle collected.
     */
    public const BILLS_ONLY = 'bills_only';

    public const SALES_ENTRIES = [self::EVERY_SALE, self::BILLS_ONLY];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'low_stock_percent' => 'integer',
            'active' => 'boolean',
            'is_main' => 'boolean',
            'shared_pumps' => 'boolean',
            'dispense_during_receiving' => 'boolean',
            'water_alert_mm' => 'integer',
            'calibration_interval_days' => 'integer',
            'operations' => 'array',
            'tolerances' => 'array',
        ];
    }

    public function tolerances(): Tolerances
    {
        return Tolerances::from($this->tolerances);
    }

    /** Whether unrecorded metered litres are cash sales (the attendant's, or the cashier's where customers pay the cashier). */
    public function billsOnly(): bool
    {
        return $this->sales_entry === self::BILLS_ONLY;
    }

    /** The same, for a branch's station. */
    public static function billsOnlyAt(?string $branchId): bool
    {
        return $branchId !== null && self::query()->where('branch_id', $branchId)->value('sales_entry') === self::BILLS_ONLY;
    }

    public function runs(string $area): bool
    {
        $operations = $this->operations;

        return ! is_array($operations) || ! array_key_exists($area, $operations) || (bool) $operations[$area];
    }
}
