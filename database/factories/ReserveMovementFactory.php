<?php

namespace Database\Factories;

use App\Enums\ReserveMovementType;
use App\Models\ReserveMovement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReserveMovement>
 */
class ReserveMovementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'movement_type' => ReserveMovementType::SetAside,
            'month' => now()->startOfMonth()->toDateString(),
            'amount' => fake()->numberBetween(1_000, 500_000),
            'location' => fake()->company(),
            'caisse_breakdown' => [],
        ];
    }
}
