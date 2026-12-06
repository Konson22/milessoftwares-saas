<?php

namespace Database\Factories;

use App\Enums\ApprovalPolicy;
use App\Enums\HallStatus;
use App\Models\Hall;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Open every day 07:00-20:00 unless a test says otherwise.
 *
 * @extends Factory<Hall>
 */
class HallFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->word()).' '.ucfirst(fake()->word()).' Hall',
            'code' => strtoupper(fake()->unique()->bothify('H??##')),
            'capacity' => 20,
            'status' => HallStatus::Active,
            'approval_policy' => ApprovalPolicy::Manual,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Hall $hall) {
            for ($day = 1; $day <= 7; $day++) {
                $hall->schedules()->create(['weekday' => $day, 'opens_at' => '07:00', 'closes_at' => '20:00']);
            }
        });
    }
}
