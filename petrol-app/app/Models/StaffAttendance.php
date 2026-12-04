<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One person's day at a station: present, late, absent, on leave or off.
 * One row per person per day; recording it again changes that row.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $attendant_id
 * @property Carbon $work_date
 * @property string $status
 * @property string|null $note
 * @property string $recorded_by
 */
class StaffAttendance extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PRESENT = 'present';

    public const LATE = 'late';

    public const ABSENT = 'absent';

    public const LEAVE = 'leave';

    public const OFF = 'off';

    public const STATUSES = [self::PRESENT, self::LATE, self::ABSENT, self::LEAVE, self::OFF];

    /** Days that count as worked for daily pay. */
    public const WORKED = [self::PRESENT, self::LATE];

    protected $table = 'staff_attendance';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['work_date' => 'date'];
    }

    /** @return BelongsTo<Attendant, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Attendant::class, 'attendant_id');
    }
}
