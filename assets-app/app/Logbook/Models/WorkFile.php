<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file on a task (its brief, or evidence of the work) or on an exception
 * (evidence of the resolution). Private disk, served only through an
 * authorized controller.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $task_id
 * @property string|null $exception_id
 * @property string|null $resource_id an asset's photo or document (ADR-0033)
 * @property string|null $maintenance_id evidence of maintenance work (ADR-0034)
 * @property string|null $rental_agreement_id a rental's contract or photos (ADR-0035)
 * @property string|null $doc_type ADR-0034 phase 3: an asset document's type
 * @property string|null $doc_reference
 * @property CarbonImmutable|null $issued_on
 * @property CarbonImmutable|null $expires_on
 * @property string $kind
 * @property string $name
 * @property string $path
 * @property int $size
 * @property string|null $mime
 * @property string $sha256
 * @property string $uploaded_by
 */
class WorkFile extends Model
{
    use TenantModel;

    protected $table = 'log_work_files';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'issued_on' => 'immutable_date', 'expires_on' => 'immutable_date'];
    }

    /** @return BelongsTo<LogResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(LogResource::class, 'resource_id');
    }
}
