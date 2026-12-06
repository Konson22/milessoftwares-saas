<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An evaluation committee (ADR-0041 D6): a named set of people, each with
 * a role. Deactivated rather than deleted.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $name_key
 * @property string|null $description
 * @property bool $active
 * @property-read Collection<int, CommitteeMember> $members
 */
class Committee extends Model
{
    use TenantModel;

    public const ROLES = [
        'chair' => 'Chair',
        'member' => 'Member',
        'technical' => 'Technical evaluator',
        'financial' => 'Financial evaluator',
        'secretary' => 'Secretary (does not score)',
        'observer' => 'Observer (does not score)',
    ];

    /** Roles that score offers. */
    public const SCORING = ['chair', 'member', 'technical', 'financial'];

    protected $table = 'procurement_committees';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** @return HasMany<CommitteeMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(CommitteeMember::class)->orderBy('user_name');
    }
}
