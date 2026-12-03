<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A staged import (ADR-0039 E1, RFP brief §26).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $reference
 * @property string $kind assets, staff, places or custody
 * @property string $status uploaded, validated, executed or cancelled
 * @property string $file_name
 * @property string $file_path
 * @property string $sha256
 * @property list<string> $headers
 * @property array<string, string>|null $mapping field => column header
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $error_rows
 * @property int $warning_rows
 * @property int $imported_rows
 * @property string $created_by
 * @property CarbonImmutable|null $validated_at
 * @property string|null $executed_by
 * @property CarbonImmutable|null $executed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ImportBatch extends Model
{
    use TenantModel;

    public const KINDS = ['assets' => 'Assets', 'staff' => 'Staff', 'places' => 'Offices, stores and places', 'custody' => 'Initial custody'];

    public const STATUSES = ['uploaded' => 'Uploaded', 'validated' => 'Checked', 'executed' => 'Imported', 'cancelled' => 'Cancelled'];

    protected $table = 'log_import_batches';

    protected $guarded = ['id', 'organization_id'];

    /** @return HasMany<ImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class, 'batch_id')->orderBy('line');
    }

    protected function casts(): array
    {
        return ['headers' => 'array', 'mapping' => 'array', 'validated_at' => 'immutable_datetime', 'executed_at' => 'immutable_datetime'];
    }
}
