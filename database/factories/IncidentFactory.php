<?php

namespace Database\Factories;

use App\Enums\IncidentScope;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\IncidentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Callers pass `depart_id` (and `bus_id` when relevant): a départ cannot be built from nothing here.
 *
 * @extends Factory<Incident>
 */
class IncidentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(4),
            'incident_type_id' => IncidentType::factory(),
            'occurred_at' => now(),
            'description' => fake()->sentence(),
            'scope' => IncidentScope::MultipleCustomers,
            'status' => IncidentStatus::Open,
        ];
    }
}
