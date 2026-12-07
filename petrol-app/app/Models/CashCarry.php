<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Drawer cash carried from a closed shift to the next opening (audit 2026-12-07, G5).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $from_shift_id
 * @property string|null $to_shift_id
 * @property string $currency
 * @property int $carried_minor
 * @property int|null $received_minor
 * @property string $status
 */
class CashCarry extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const RECEIVED = 'received';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'carried_minor' => 'integer',
            'received_minor' => 'integer',
            'received_at' => 'datetime',
        ];
    }
}
