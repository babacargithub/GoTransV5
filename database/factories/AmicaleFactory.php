<?php

namespace Database\Factories;

use App\Enums\AmicalePartnershipType;
use App\Models\Amicale;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Amicale>
 */
class AmicaleFactory extends Factory
{
    /**
     * Define the model's default state: an active amicale earning 200 FCFA per ticket.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'Amicale '.fake()->unique()->lexify('?????');

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'welcome_message' => null,
            'partnership_type' => AmicalePartnershipType::Commission,
            'commission_per_ticket' => 200,
            'bonus_amount' => 0,
            'is_active' => true,
        ];
    }

    public function withBonus(int $bonusAmount): static
    {
        return $this->state(fn (): array => ['partnership_type' => AmicalePartnershipType::Bonus, 'commission_per_ticket' => 0, 'bonus_amount' => $bonusAmount]);
    }

    public function withBetterConditionsOnly(): static
    {
        return $this->state(fn (): array => ['partnership_type' => AmicalePartnershipType::BetterConditions, 'commission_per_ticket' => 0, 'bonus_amount' => 0]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
