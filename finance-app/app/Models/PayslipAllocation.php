<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * The allocation a payslip was worked out with, kept so a later change to the
 * person's allocation never moves what a past run cost.
 *
 * @property string $payroll_payslip_id
 * @property string|null $cost_centre_id
 * @property string|null $project_id
 * @property string|null $grant_id
 * @property int $percent_bp
 */
class PayslipAllocation extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'payroll_payslip_allocations';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['percent_bp' => 'integer'];
    }
}
