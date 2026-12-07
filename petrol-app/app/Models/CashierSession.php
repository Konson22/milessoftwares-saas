<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One cashier's time holding a shift's drawer (audit 2026-12-07, G15).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $shift_id
 * @property string $cashier_user_id
 * @property array<string, int>|null $opening
 * @property array<string, int>|null $expected
 * @property array<string, int>|null $counted
 * @property string $status
 * @property string|null $closed_how
 */
class CashierSession extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    /** Closed because another cashier took the desk and counted it. */
    public const HANDED_OVER = 'handed_over';

    /** Closed with the shift's closing count. */
    public const SHIFT_CLOSED = 'shift_closed';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'opening' => 'array',
            'expected' => 'array',
            'counted' => 'array',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }
}
