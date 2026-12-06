<?php

use App\Models\Hall;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

/** A weekday a week or more ahead, in the organization's time zone. */
function futureDate(int $days = 7): string
{
    $date = CarbonImmutable::now('Africa/Juba')->addDays($days);
    while ($date->isWeekend()) {
        $date = $date->addDay();
    }

    return $date->toDateString();
}

/**
 * A valid booking request body for a hall.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bookingPayload(Hall $hall, array $overrides = []): array
{
    return array_merge([
        'hall_id' => $hall->id,
        'title' => 'Programme review',
        'purpose' => 'Quarterly review',
        'date' => futureDate(),
        'start_time' => '09:00',
        'end_time' => '10:00',
        'participants' => 10,
        'is_confidential' => false,
        'recurring' => false,
    ], $overrides);
}

function hallManagedBy(User $manager, array $attributes = []): Hall
{
    $hall = Hall::factory()->create($attributes);
    $hall->managers()->attach($manager->id);
    $manager->forgetAccessCache();

    return $hall;
}
