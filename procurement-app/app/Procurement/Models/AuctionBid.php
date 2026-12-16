<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One bid in a reverse auction (ADR-0044 Phase 7). Append-only.
 *
 * @property string $id
 * @property string $sourcing_event_id
 * @property string $quotation_id
 * @property string $supplier_id
 * @property int $total_minor
 * @property int $total_base_minor
 * @property string $placed_by
 * @property CarbonImmutable $placed_at
 */
class AuctionBid extends Model
{
    use TenantModel;

    public $timestamps = false;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['total_minor' => 'integer', 'total_base_minor' => 'integer', 'placed_at' => 'immutable_datetime'];
    }
}
