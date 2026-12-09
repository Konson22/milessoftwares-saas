<?php

use App\Models\Resource;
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
 * A valid booking request body for one resource (one unit of it). Pass
 * 'lines' to book several. The end date defaults to the start date.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bookingPayload(Resource $resource, array $overrides = []): array
{
    $payload = array_merge([
        'lines' => [['resource_id' => $resource->id, 'quantity' => 1]],
        'title' => 'Programme review',
        'purpose' => 'Quarterly review',
        'start_date' => futureDate(),
        'start_time' => '09:00',
        'end_time' => '10:00',
        'participants' => 10,
        'is_confidential' => false,
        'recurring' => false,
    ], $overrides);
    $payload['end_date'] ??= $payload['start_date'];

    return $payload;
}

/**
 * The recurrence part of a request: a weekly series of $count occurrences.
 *
 * @param  list<string>  $excluded
 * @return array<string, mixed>
 */
function weekly(string $start, int $weekday, int $count, array $excluded = []): array
{
    return ['recurring' => true, 'start_date' => $start, 'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'weekdays' => [$weekday], 'count' => $count, 'excluded_dates' => $excluded]];
}

/** @param  array<string, mixed>  $attributes */
function resourceManagedBy(User $manager, array $attributes = [], ?Resource $resource = null): Resource
{
    $resource ??= Resource::factory()->create($attributes);
    $resource->managers()->attach($manager->id);
    $manager->forgetAccessCache();

    return $resource;
}
