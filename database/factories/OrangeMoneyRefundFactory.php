<?php

namespace Database\Factories;

use App\Enums\OrangeMoneyRefundStatus;
use App\Models\OrangeMoneyRefund;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrangeMoneyRefund>
 */
class OrangeMoneyRefundFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'booking_id' => fake()->unique()->numberBetween(1_000_000, 9_000_000),
            'ticket_id' => fake()->numberBetween(1_000_000, 9_000_000),
            'original_transaction_id' => 'MP'.fake()->unique()->numerify('######.####'),
            'recipient_phone_number' => fake()->numerify('77#######'),
            'amount' => 4000,
            'reference' => 'refund-'.fake()->unique()->uuid(),
            'status' => OrangeMoneyRefundStatus::Pending,
        ];
    }
}
