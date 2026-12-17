<?php

namespace Database\Factories;

use App\Models\CustomerTag;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerTag>
 */
class CustomerTagFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'color' => fake()->hexColor(),
            'description' => null,
        ];
    }
}
