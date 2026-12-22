<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A supporting document on a journal, bill, invoice or payment request.
 * Never changed or deleted: it is audit evidence.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $name
 * @property string $path
 * @property string $mime
 * @property int $size
 * @property string|null $document_type one of App\Finance\Attachments::TYPES (null: not said)
 * @property string|null $sha256 of the file as uploaded (null: stored before it was kept)
 * @property string $uploaded_by
 * @property CarbonImmutable $created_at
 * @property-read User $uploader
 */
class Attachment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
