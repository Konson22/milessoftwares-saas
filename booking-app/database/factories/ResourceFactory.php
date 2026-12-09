<?php

namespace Database\Factories;

use App\Enums\ApprovalPolicy;
use App\Enums\CapacityMode;
use App\Enums\HoursMode;
use App\Enums\ResourceStatus;
use App\Models\Resource;
use App\Models\ResourceType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A room seating 20, open every day 07:00-20:00, unless a test says
 * otherwise. pooled() makes a stock of identical units.
 *
 * @extends Factory<\App\Models\Resource>
 */
class ResourceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'resource_type_id' => ResourceType::factory(),
            'name' => ucfirst(fake()->unique()->word()).' '.ucfirst(fake()->word()).' Room',
            'code' => strtoupper(fake()->unique()->bothify('R??##')),
            'capacity_mode' => CapacityMode::Exclusive,
            'quantity' => 1,
            'seats' => 20,
            'hours_mode' => HoursMode::WithinHours,
            'status' => ResourceStatus::Active,
            'approval_policy' => ApprovalPolicy::Manual,
        ];
    }

    /** $units identical items lent together (projectors, laptops). */
    public function pooled(int $units = 5): static
    {
        return $this->state([
            'resource_type_id' => ResourceType::factory()->asset(CapacityMode::Pooled),
            'name' => ucfirst(fake()->unique()->word()).' projector',
            'capacity_mode' => CapacityMode::Pooled,
            'quantity' => $units,
            'seats' => null,
            'hours_mode' => HoursMode::PickupReturn,
        ]);
    }

    /** A single asset lent out and returned (a vehicle). */
    public function asset(): static
    {
        return $this->state([
            'resource_type_id' => ResourceType::factory()->asset(),
            'name' => ucfirst(fake()->unique()->word()).' car',
            'seats' => null,
            'hours_mode' => HoursMode::PickupReturn,
        ]);
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Resource $resource) {
            for ($day = 1; $day <= 7; $day++) {
                $resource->schedules()->create(['weekday' => $day, 'opens_at' => '07:00', 'closes_at' => '20:00']);
            }
        });
    }
}
