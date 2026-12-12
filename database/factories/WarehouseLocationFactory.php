<?php

namespace Database\Factories;

use App\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WarehouseLocation>
 */
class WarehouseLocationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'WH-'.strtoupper(Str::random(8)),
            'name' => fake()->unique()->company().' Warehouse',
            'location_type' => WarehouseLocation::TYPE_WAREHOUSE,
            'address' => fake()->address(),
            'remarks' => fake()->optional()->sentence(),
        ];
    }
}
