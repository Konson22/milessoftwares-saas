<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An extension of a rental agreement: append-only.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $agreement_id
 * @property CarbonImmutable $previous_ends_at
 * @property CarbonImmutable $new_ends_at
 * @property string $reason
 * @property string $extended_by
 * @property CarbonImmutable|null $created_at
 */
class RentalExtension extends Model
{
    use TenantModel;

    public const UPDATED_AT = null;

    protected $table = 'log_rental_extensions';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['previous_ends_at' => 'immutable_datetime', 'new_ends_at' => 'immutable_datetime'];
    }
}
