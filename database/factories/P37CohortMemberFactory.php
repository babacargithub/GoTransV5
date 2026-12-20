<?php

namespace Database\Factories;

use App\Models\P37CohortMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<P37CohortMember>
 */
class P37CohortMemberFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'phone_number' => (string) fake()->unique()->numberBetween(700000000, 789999999),
            'first_names' => strtoupper(fake()->firstName()),
            'last_name' => strtoupper(fake()->lastName()),
            'field_of_study' => 'COMMUNICATION',
            'bac_region' => 'MATAM',
            'bac_city' => 'BOKIDIAWE',
        ];
    }
}
