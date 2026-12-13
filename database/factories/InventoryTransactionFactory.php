<?php

namespace Database\Factories;

use App\Enums\InventoryTransactionType;
use Illuminate\Database\Eloquent\Factories\Factory;

class InventoryTransactionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'type' => InventoryTransactionType::Adjustment,
            'quantity_change' => fake()->randomFloat(3, 1, 100),
            'unit_cost' => fake()->randomFloat(2, 50, 5000),
            'occurred_at' => fake()->dateTimeBetween('-1 year', 'now'),
            'notes' => null,
        ];
    }

    public function sale(float $quantity = 10): static
    {
        return $this->state(fn () => [
            'type' => InventoryTransactionType::Sale,
            'quantity_change' => -abs($quantity),
        ]);
    }

    public function receipt(float $quantity = 100): static
    {
        return $this->state(fn () => [
            'type' => InventoryTransactionType::Receipt,
            'quantity_change' => abs($quantity),
        ]);
    }
}
