<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Something a supervisor has to look at: a difference between what was
 * recorded and what the meters, the tank or the count show. Correcting a
 * reading does not delete the exception. An exception describes a
 * difference to explain, never a finding about a person. Station-level
 * exceptions (a delivery with no shift open, a refused phone sale) have no
 * shift.
 *
 * @property string $id
 * @property string $branch_id
 * @property string|null $shift_id
 * @property int|null $expected_value
 * @property int|null $actual_value
 * @property int|null $difference_value
 * @property string|null $unit "L" (values in millilitres) or a currency code (minor units)
 * @property array<string, mixed>|null $evidence
 * @property string|null $dedupe_key
 * @property string|null $assignment_id
 * @property string $type
 * @property string $description
 * @property string $severity
 * @property string $status
 * @property string|null $resolution
 */
class ShiftException extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const OPEN = 'open';

    public const UNDER_REVIEW = 'under_review';

    public const RESOLVED = 'resolved';

    public const CLOSED = 'closed';

    /** The difference is real and accepted by someone other than who caused it. */
    public const APPROVED_VARIANCE = 'approved_variance';

    /** Still needs someone. */
    public const UNRESOLVED = [self::OPEN, self::UNDER_REVIEW];

    public const LITRES = 'L';

    public const WARNING = 'warning';

    public const CRITICAL = 'critical';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'approved_at' => 'datetime',
            'detected_at' => 'datetime',
            'evidence' => 'array',
            'expected_value' => 'integer',
            'actual_value' => 'integer',
            'difference_value' => 'integer',
        ];
    }
}
