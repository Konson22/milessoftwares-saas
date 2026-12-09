<?php

namespace Database\Factories;

use App\Enums\CapacityMode;
use App\Enums\HoursMode;
use App\Enums\ResourceKind;
use App\Models\ResourceType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A space type booked within opening hours unless a test says otherwise.
 *
 * @extends Factory<ResourceType>
 */
class ResourceTypeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->word()).' room',
            'code' => strtolower(fake()->unique()->bothify('type-??##')),
            'kind' => ResourceKind::Space,
            'capacity_mode' => CapacityMode::Exclusive,
            'hours_mode' => HoursMode::WithinHours,
            'is_active' => true,
        ];
    }

    /** Assets lent out and returned (vehicles, equipment). */
    public function asset(CapacityMode $mode = CapacityMode::Exclusive): static
    {
        return $this->state([
            'name' => ucfirst(fake()->unique()->word()).' kit',
            'kind' => ResourceKind::Asset,
            'capacity_mode' => $mode,
            'hours_mode' => HoursMode::PickupReturn,
        ]);
    }
}
