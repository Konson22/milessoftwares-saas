<?php

namespace App\Models;

use App\Enums\RecurrenceFrequency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A recurring meeting: the rule, and its occurrences as ordinary bookings.
 *
 * @property int $id
 * @property string $organization_id
 * @property string $reference
 * @property int $hall_id
 * @property string $organizer_id
 * @property string $title
 * @property RecurrenceFrequency $frequency
 * @property int $interval
 * @property list<int>|null $weekdays
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $until
 * @property int|null $max_occurrences
 * @property string $start_time
 * @property string $end_time
 * @property list<string>|null $excluded_dates
 */
class BookingSeries extends Model
{
    use BelongsToTenant;

    protected $table = 'booking_series';

    protected $fillable = [
        'reference', 'hall_id', 'organizer_id', 'created_by', 'title', 'frequency', 'interval', 'weekdays',
        'starts_on', 'until', 'max_occurrences', 'start_time', 'end_time', 'excluded_dates',
    ];

    protected function casts(): array
    {
        return [
            'frequency' => RecurrenceFrequency::class,
            'interval' => 'integer',
            'weekdays' => 'array',
            'excluded_dates' => 'array',
            'starts_on' => 'immutable_date',
            'until' => 'immutable_date',
            'max_occurrences' => 'integer',
        ];
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'series_id')->orderBy('starts_at');
    }

    /** @return BelongsTo<Hall, $this> */
    public function hall(): BelongsTo
    {
        return $this->belongsTo(Hall::class);
    }

    public function describe(): string
    {
        $unit = match ($this->frequency) {
            RecurrenceFrequency::Daily => $this->interval > 1 ? 'days' : 'day',
            RecurrenceFrequency::Weekly => $this->interval > 1 ? 'weeks' : 'week',
            RecurrenceFrequency::Monthly => $this->interval > 1 ? 'months' : 'month',
        };
        $text = 'Every '.($this->interval > 1 ? $this->interval.' ' : '').$unit;

        if ($this->frequency === RecurrenceFrequency::Weekly && $this->weekdays) {
            $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
            $text .= ' on '.implode(', ', array_map(fn (int $d) => $names[$d], $this->weekdays));
        }

        return $text;
    }
}
