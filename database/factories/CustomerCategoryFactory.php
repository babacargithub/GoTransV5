<?php

namespace Database\Factories;

use App\Models\CustomerCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerCategory>
 */
class CustomerCategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'abrv' => strtoupper(fake()->unique()->lexify('???')),
            'comments' => null,
        ];
    }
}
