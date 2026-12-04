<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Something a phone sent that the station refused. Kept so the station knows
 * about it even when the phone lets it go.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $user_id
 * @property string $submission_id
 * @property string $kind
 * @property array<string, mixed> $payload
 * @property string $error
 * @property int $attempts
 * @property string $status
 * @property string|null $exception_id
 */
class OfflineRejection extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** The station said no; the phone still holds it. */
    public const REFUSED = 'refused';

    /** The person on the phone let it go. Management still sees it. */
    public const DISMISSED = 'dismissed';

    /** A later attempt was accepted. */
    public const APPLIED = 'applied';

    /** A manager closed it. */
    public const RESOLVED = 'resolved';

    public const OPEN = [self::REFUSED, self::DISMISSED];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'device_time' => 'datetime',
            'received_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
