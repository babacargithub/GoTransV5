<?php

namespace Tests\Feature;

use App\Jobs\SendLoyaltyRecognitionSmsJob;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerTag;
use App\Models\Depart;
use App\Models\OutboundSmsMessage;
use App\Models\P37CohortMember;
use App\Models\Ticket;
use App\Models\Trajet;
use App\Services\CustomerTaggingService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CustomerTaggingTest extends TestCase
{
    use DatabaseTransactions;

    private function createBookingFor(Customer $customer): Booking
    {
        $trajet = Trajet::query()->has('pointDeps')->has('destinations')->firstOrFail();

        $depart = Depart::create([
            'name' => 'DEPART TEST '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);

        $bus = $depart->buses()->create([
            'name' => 'Bus Test '.uniqid(),
            'nombre_place' => 57,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        return $bus->bookings()->create([
            'customer_id' => $customer->id,
            'depart_id' => $depart->id,
            'point_dep_id' => $trajet->pointDeps()->firstOrFail()->id,
            'destination_id' => $trajet->destinations()->firstOrFail()->id,
            'paye' => false,
        ]);
    }

    private function payBooking(Booking $booking): void
    {
        $ticket = new Ticket;
        $ticket->forceFill([
            'number' => random_int(1_000_000, 9_999_999_999),
            'price' => 3550,
            'payment_method' => 'wave',
            'used' => true,
            'soldBy' => 'system',
            'soldAt' => now(),
            'expiryDate' => now()->addDays(30),
        ])->save();

        $booking->ticket()->associate($ticket)->save();
    }

    public function test_a_customer_booking_with_a_cohort_phone_number_gets_the_p37_tag(): void
    {
        $cohortMember = P37CohortMember::factory()->create();
        $customer = Customer::factory()->create(['phone_number' => $cohortMember->phone_number]);

        $this->createBookingFor($customer);

        $this->assertTrue($customer->tags()->where('name', CustomerTag::P37_NAME)->exists());
    }

    public function test_a_customer_outside_the_cohort_does_not_get_the_p37_tag(): void
    {
        $customer = Customer::factory()->create();

        $this->createBookingFor($customer);

        $this->assertFalse($customer->tags()->where('name', CustomerTag::P37_NAME)->exists());
    }

    public function test_a_customer_stored_with_the_country_code_still_matches_the_cohort(): void
    {
        $cohortMember = P37CohortMember::factory()->create();
        $customer = Customer::factory()->create(['phone_number' => '221'.$cohortMember->phone_number]);

        $this->createBookingFor($customer);

        $this->assertTrue($customer->tags()->where('name', CustomerTag::P37_NAME)->exists());
    }

    public function test_the_import_command_tags_existing_customers_and_can_be_re_run(): void
    {
        $existingStudent = Customer::factory()->create(['phone_number' => 771234567]);
        $otherCustomer = Customer::factory()->create(['phone_number' => 781234567]);
        $csvPath = tempnam(sys_get_temp_dir(), 'p37');
        file_put_contents($csvPath, "num_table,prenoms,nom,telephone,filiere,region_bac,ville_bac\n15,MOUSSA,BA,771234567,COMMUNICATION,MATAM,BOKIDIAWE\n");

        $this->artisan('cohort:import-p37', ['file' => $csvPath])->assertSuccessful();
        $this->artisan('cohort:import-p37', ['file' => $csvPath])->assertSuccessful();

        $this->assertSame(1, P37CohortMember::where('phone_number', '771234567')->count());
        $this->assertSame(1, $existingStudent->tags()->where('name', CustomerTag::P37_NAME)->count());
        $this->assertSame(0, $otherCustomer->tags()->count());
    }

    public function test_the_fifth_ticketed_booking_makes_the_customer_loyal_and_sends_one_thank_you_sms(): void
    {
        $customer = Customer::factory()->create();

        foreach (range(1, 5) as $ignored) {
            $this->payBooking($this->createBookingFor($customer));
        }

        $this->assertSame(1, $customer->tags()->where('name', CustomerTag::LOYAL_CUSTOMER_NAME)->count());
        $this->assertSame(1, OutboundSmsMessage::where('content', 'like', '%client fidèle%')
            ->where('recipient_phone_number', 'like', '%'.substr((string) $customer->phone_number, -9))->count());

        $this->payBooking($this->createBookingFor($customer));

        $this->assertSame(1, OutboundSmsMessage::where('content', 'like', '%client fidèle%')
            ->where('recipient_phone_number', 'like', '%'.substr((string) $customer->phone_number, -9))->count());
    }

    public function test_the_loyalty_sms_is_sent_by_a_delayed_job_so_it_never_lands_with_the_payment_sms(): void
    {
        $customer = Customer::factory()->create();
        foreach (range(1, 4) as $ignored) {
            $this->payBooking($this->createBookingFor($customer));
        }

        Queue::fake();
        $this->payBooking($this->createBookingFor($customer));
        app(CustomerTaggingService::class)->tagCustomer($customer->fresh());

        $this->assertSame(1, $customer->tags()->where('name', CustomerTag::LOYAL_CUSTOMER_NAME)->count());
        Queue::assertPushed(SendLoyaltyRecognitionSmsJob::class, fn (SendLoyaltyRecognitionSmsJob $job): bool => $job->delay !== null);
    }

    public function test_the_loyalty_message_no_longer_says_desormais(): void
    {
        $customer = Customer::factory()->create();

        app(NotificationService::class)->notifyCustomerOfLoyaltyRecognition($customer);

        $loyaltyMessage = OutboundSmsMessage::where('recipient_phone_number', 'like', '%'.substr((string) $customer->phone_number, -9))
            ->latest('id')->firstOrFail()->content;
        $this->assertStringContainsString('Vous êtes client fidèle.', $loyaltyMessage);
        $this->assertStringNotContainsStringIgnoringCase('désormais', $loyaltyMessage);
    }

    public function test_bookings_without_a_ticket_do_not_count_towards_loyalty(): void
    {
        $customer = Customer::factory()->create();

        foreach (range(1, 4) as $ignored) {
            $this->payBooking($this->createBookingFor($customer));
        }
        foreach (range(1, 3) as $ignored) {
            $this->createBookingFor($customer);
        }

        $this->assertFalse($customer->tags()->where('name', CustomerTag::LOYAL_CUSTOMER_NAME)->exists());
    }
}
