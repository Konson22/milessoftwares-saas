<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $name
 * @property string $status
 * @property string $qualification unqualified, pending, qualified, rejected or expired (ADR-0044)
 * @property CarbonImmutable|null $qualified_until
 * @property string $registered_via staff or portal
 * @property array<string, mixed>|null $declarations
 */
class Supplier extends Model
{
    use TenantModel;

    protected $table = 'suppliers';

    protected $guarded = ['id', 'organization_id'];

    public const TYPES = ['company', 'individual', 'ngo', 'government', 'other'];

    public const STATUSES = ['active', 'inactive', 'suspended'];

    public const QUALIFICATIONS = ['unqualified', 'pending', 'qualified', 'rejected', 'expired'];

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Qualified and in date (ADR-0044). */
    public function isQualified(?CarbonImmutable $today = null): bool
    {
        return $this->qualification === 'qualified'
            && ($this->qualified_until === null || $this->qualified_until->gte(($today ?? CarbonImmutable::today())->startOfDay()));
    }

    protected function casts(): array
    {
        return [
            'categories' => 'array',
            'declarations' => 'array',
            'qualified_until' => 'immutable_date',
            'qualification_decided_at' => 'immutable_datetime',
        ];
    }
}
