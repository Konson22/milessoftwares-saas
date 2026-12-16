<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person acting for a supplier in the portal (ADR-0044): invited by email,
 * tied to their Central account when they accept. admin manages the
 * company's contacts and documents; bidder submits offers and questions.
 *
 * @property string $id
 * @property string $supplier_id
 * @property string|null $user_id the Central subject, once accepted
 * @property string $email
 * @property string|null $name
 * @property string $role admin or bidder
 * @property string $status invited, active or revoked
 * @property string|null $token_hash
 * @property CarbonImmutable|null $token_expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property-read Supplier $supplier
 */
class SupplierContact extends Model
{
    use TenantModel;

    public const ROLES = ['admin' => 'Administrator', 'bidder' => 'Bidder'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
