<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A rental customer (we hire assets out to them) or provider (we hire
 * assets in from them), ADR-0035. Archived, never deleted.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $kind customer, provider or both
 * @property string $name
 * @property string|null $contact_person
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $address
 * @property string|null $reference
 * @property string|null $notes
 * @property bool $active
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 */
class RentalParty extends Model
{
    use TenantModel;

    public const KINDS = ['customer' => 'Customer', 'provider' => 'Provider', 'both' => 'Customer and provider'];

    protected $table = 'log_rental_parties';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** Whether this party can be on an agreement of this direction. */
    public function serves(string $direction): bool
    {
        return $this->kind === 'both' || ($direction === 'outbound' ? $this->kind === 'customer' : $this->kind === 'provider');
    }
}
