<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\CustomerDiscount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerDiscount>
 */
class CustomerDiscountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'amount' => 1000,
            'reason' => fake()->sentence(3),
        ];
    }
}
