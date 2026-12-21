<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A large export built after the response (App\Finance\ExportJobs).
 *
 * @property string $id
 * @property string $kind pdf (a large report as PDF parts) or full (the complete export)
 * @property string $name file name without extension
 * @property string $status queued, running, ready, failed or expired
 * @property array<string, mixed>|null $params
 * @property string|null $source_path rows of a large report, one JSON array per line, until it is built
 * @property int|null $rows_total
 * @property string|null $result_path
 * @property int|null $size
 * @property string|null $sha256
 * @property string|null $error
 * @property string $requested_by
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $created_at
 * @property-read User $requester
 */
class ExportJob extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const READY = 'ready';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
