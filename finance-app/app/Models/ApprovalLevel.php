<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * From $min_amount_minor up (books' currency), a journal or payment needs
 * $approvals_required different approvers (App\Finance\ApprovalLevels).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $subject
 * @property int $min_amount_minor
 * @property int $approvals_required
 */
class ApprovalLevel extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'min_amount_minor' => 'integer',
            'approvals_required' => 'integer',
        ];
    }
}
