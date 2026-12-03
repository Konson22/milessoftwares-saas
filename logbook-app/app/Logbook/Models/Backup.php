<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One backup of an organization (ADR-0039 E2, RFP brief §30).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $trigger scheduled or manual
 * @property string $status running, succeeded, failed or pruned
 * @property string $disk
 * @property string|null $path
 * @property int|null $size bytes
 * @property string|null $sha256
 * @property array<string, int>|null $counts table => rows
 * @property int $files
 * @property string|null $error
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property string|null $verification passed or failed
 * @property array<string, mixed>|null $verification_details
 * @property CarbonImmutable|null $verified_at
 * @property int|null $restore_seconds how long the verified restore took (measured recovery time)
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Backup extends Model
{
    use TenantModel;

    protected $table = 'log_backups';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'counts' => 'array', 'verification_details' => 'array', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
        ];
    }
}
