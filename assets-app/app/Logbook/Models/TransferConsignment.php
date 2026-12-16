<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Assets dispatched together on one transfer run (ADR-0039 phase B2).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $dispatched_by
 * @property CarbonImmutable $dispatched_at
 * @property CarbonImmutable|null $expected_arrival_on
 * @property string $carrier who carries it: responsible while in transit
 * @property string|null $notes
 * @property string $status see STATUSES
 * @property-read Collection<int, AssetTransfer> $transfers
 */
class TransferConsignment extends Model
{
    use TenantModel;

    public const STATUSES = ['in_transit' => 'In transit', 'partially_received' => 'Partially received', 'disputed' => 'Disputed', 'received' => 'Received'];

    protected $table = 'log_transfer_consignments';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['dispatched_at' => 'immutable_datetime', 'expected_arrival_on' => 'immutable_date'];
    }

    /** @return HasMany<AssetTransfer, $this> */
    public function transfers(): HasMany
    {
        return $this->hasMany(AssetTransfer::class, 'consignment_id');
    }
}
