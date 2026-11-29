<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved report (ADR-0037 A13): a view of Reports with its filters and
 * period, private or shared.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $view
 * @property array<string, mixed>|null $filters
 * @property string $period
 * @property array<string, mixed>|null $options
 * @property bool $shared
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $creator
 */
class ReportDefinition extends Model
{
    use TenantModel;

    protected $table = 'log_report_definitions';

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['view' => 'overview', 'period' => 'fixed', 'shared' => false];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'options' => 'array',
            'shared' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
