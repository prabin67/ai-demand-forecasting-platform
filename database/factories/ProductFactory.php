<?php

namespace Database\Factories;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'category_id' => null,
            'sku' => strtoupper(fake()->unique()->bothify('SKU-####-???')),
            'name' => ucwords(fake()->words(3, true)),
            'description' => fake()->optional()->sentence(),
            'unit_of_measure' => fake()->randomElement(['unit', 'kg', 'litre', 'box']),
            'unit_cost' => fake()->randomFloat(2, 50, 5000),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
