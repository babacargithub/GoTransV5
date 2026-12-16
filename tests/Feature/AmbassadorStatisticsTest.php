<?php

namespace Tests\Feature;

use App\Enums\AmbassadorEarningStatus;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\AmbassadorStatistics;
use App\Models\Ambassador;
use App\Models\AmbassadorEarning;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\Concerns\CreatesCustomersWithBookings;
use Tests\TestCase;

class AmbassadorStatisticsTest extends TestCase
{
    use CreatesCustomersWithBookings;
    use DatabaseTransactions;

    public function test_a_user_without_the_permission_cannot_see_the_statistics(): void
    {
        Livewire::actingAs(User::factory()->create())
            ->test(AmbassadorStatistics::class)
            ->assertForbidden();
    }

    public function test_ambassadors_are_ranked_by_new_customers_with_their_figures(): void
    {
        $manager = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value]);
        $topAmbassador = Ambassador::factory()->create();
        $otherAmbassador = Ambassador::factory()->create();

        foreach ([$otherAmbassador, $topAmbassador, $topAmbassador] as $referringAmbassador) {
            $this->createBookingOfCustomer($this->createCustomerBroughtBy($referringAmbassador));
        }

        $existingCustomerBooking = $this->createBookingOfCustomer($this->createCustomerBroughtBy(null));
        $existingCustomerBooking->update(['ambassador_id' => $topAmbassador->id]);

        AmbassadorEarning::factory()->create(['ambassador_id' => $topAmbassador->id, 'status' => AmbassadorEarningStatus::Pending, 'amount' => 500]);
        AmbassadorEarning::factory()->create(['ambassador_id' => $topAmbassador->id, 'status' => AmbassadorEarningStatus::Approved, 'amount' => 300]);
        AmbassadorEarning::factory()->create(['ambassador_id' => $topAmbassador->id, 'status' => AmbassadorEarningStatus::Paid, 'amount' => 700, 'paid_at' => now()]);
        AmbassadorEarning::factory()->create(['ambassador_id' => $topAmbassador->id, 'status' => AmbassadorEarningStatus::Cancelled, 'amount' => 900]);

        $statistics = Livewire::actingAs($manager)
            ->test(AmbassadorStatistics::class)
            ->assertOk()
            ->instance()
            ->ambassadorStatistics()
            ->keyBy('id');

        $topFigures = $statistics[$topAmbassador->id];
        $this->assertSame(2, $topFigures->new_customers_count);
        $this->assertSame(1, $topFigures->existing_customer_bookings_count);
        $this->assertSame(800, (int) $topFigures->pending_commissions_amount);
        $this->assertSame(700, (int) $topFigures->paid_commissions_amount);
        $this->assertSame(1, $statistics[$otherAmbassador->id]->new_customers_count);

        $rankedIds = $statistics->keys()->all();
        $this->assertLessThan(array_search($otherAmbassador->id, $rankedIds, true), array_search($topAmbassador->id, $rankedIds, true));
    }
}
