<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who a log sheet is for, from a day until a day (ADR-0037 A9). Ended,
 * never deleted: the rows are the assignment history.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $log_sheet_id
 * @property 'user'|'department'|'position'|'custodian'|'operator'|'location'|'asset'|'category'|'shift' $target_type
 * @property string|null $target_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property string|null $note
 * @property string $created_by
 * @property string|null $ended_by
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $created_at
 * @property-read LogSheet $sheet
 */
class SheetAssignment extends Model
{
    use TenantModel;

    public const TYPES = [
        'user' => 'A person', 'department' => 'A department', 'position' => 'A position', 'custodian' => 'The custodians of its assets',
        'operator' => 'The operators of its assets', 'location' => 'The assets at a location', 'asset' => 'An asset',
        'category' => 'The assets of a category', 'shift' => 'A shift',
    ];

    /** Kinds that name people (the rest name assets or shifts). */
    public const PEOPLE = ['user', 'department', 'position', 'custodian', 'operator'];

    /** Kinds that name assets. */
    public const ASSETS = ['location', 'asset', 'category'];

    protected $table = 'log_sheet_assignments';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'ended_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<LogSheet, $this> */
    public function sheet(): BelongsTo
    {
        return $this->belongsTo(LogSheet::class, 'log_sheet_id');
    }

    public function activeOn(string $day): bool
    {
        return $this->starts_on->toDateString() <= $day && ($this->ends_on === null || $this->ends_on->toDateString() >= $day);
    }
}
