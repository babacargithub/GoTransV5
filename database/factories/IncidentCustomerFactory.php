<?php

namespace Database\Factories;

use App\Enums\IncidentFollowUpStatus;
use App\Models\IncidentCustomer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Callers pass `incident_id` and `customer_id`.
 *
 * @extends Factory<IncidentCustomer>
 */
class IncidentCustomerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'follow_up_status' => IncidentFollowUpStatus::OngoingHandling,
        ];
    }
}
