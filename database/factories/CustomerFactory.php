<?php

namespace Database\Factories;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'prenom' => fake()->firstName(),
            'nom' => fake()->lastName(),
            'phone_number' => fake()->unique()->numberBetween(700000000, 789999999),
            'sexe' => fake()->randomElement(['M', 'F']),
            'email' => null,
            'adresse' => null,
        ];
    }
}
