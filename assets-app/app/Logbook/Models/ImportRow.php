<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * One row of a staged import and its outcome (ADR-0039 E1).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $batch_id
 * @property int $line the file's line number (headers are line 1)
 * @property array<string, string> $values column header => cell
 * @property string $status pending, valid, error, imported or failed
 * @property array<string, string>|null $errors
 * @property list<string>|null $warnings
 * @property string|null $result_label
 * @property string|null $result_id
 */
class ImportRow extends Model
{
    use TenantModel;

    public $timestamps = false;

    protected $table = 'log_import_rows';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['values' => 'array', 'errors' => 'array', 'warnings' => 'array'];
    }
}
