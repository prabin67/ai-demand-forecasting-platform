<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class SupplierProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'supplier_sku' => strtoupper(fake()->bothify('VEN-####')),
            'unit_cost' => fake()->randomFloat(2, 50, 5000),
            'lead_time_days' => fake()->numberBetween(2, 30),
            'lead_time_std_dev_days' => fake()->numberBetween(0, 5),
            'minimum_order_quantity' => fake()->randomElement([1, 10, 50, 100]),
            'order_multiple' => fake()->randomElement([null, 10, 25]),
            'is_preferred' => false,
            'is_active' => true,
        ];
    }
}
