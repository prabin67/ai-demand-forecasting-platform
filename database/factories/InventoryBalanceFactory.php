<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class InventoryBalanceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'quantity_on_hand' => fake()->randomFloat(3, 0, 500),
            'quantity_reserved' => 0,
            'quantity_on_order' => 0,
            'last_movement_at' => now(),
            'recalculated_at' => now(),
        ];
    }
}
