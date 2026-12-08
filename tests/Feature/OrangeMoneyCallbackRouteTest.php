<?php

namespace Tests\Feature;

use App\Jobs\RecordTicketPaymentInCaisse;
use App\Manager\BookingManager;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\PointDep;
use App\Models\Trajet;
use App\Services\NotificationService;
use App\Utils\NotificationSender\SMSSender\SMSSender;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrangeMoneyCallbackRouteTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return array<string, array{string}>
     */
    public static function orangeMoneyCallbackUrlProvider(): array
    {
        return [
            'v4 url registered with Orange Money' => ['/go_travel_v4/public/api/mobile/payment/om/success'],
            'v5 url' => ['/go_travel_v5/public/api/mobile/payment/om/success'],
        ];
    }

    #[DataProvider('orangeMoneyCallbackUrlProvider')]
    public function test_callback_url_reaches_the_orange_money_handler(string $callbackUrl): void
    {
        Log::spy();

        $this->postJson($callbackUrl)
            ->assertOk()
            ->assertContent('OM url called');

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message) => str_starts_with($message, 'OM payment failed, the data object does not contain all fields'))
            ->once();
    }

    public function test_group_payment_tickets_the_group_in_the_metadata_not_the_payers_booking(): void
    {
        $this->fakeTicketingSideEffects();
        $payersOwnBooking = $this->createUnpaidGroupBooking();
        $paidBooking = $this->createUnpaidGroupBooking();

        $this->postPaymentCallback($payersOwnBooking, [
            'type' => 'multiple_booking',
            'group_id' => (string) $paidBooking->group_id,
        ]);

        $this->assertSame('om', $paidBooking->fresh()->ticket?->payment_method);
        $this->assertNotNull($paidBooking->fresh()->seat_id);
        $this->assertFalse($payersOwnBooking->fresh()->hasTicket());
    }

    public function test_single_booking_payment_tickets_the_booking_in_the_metadata_once(): void
    {
        $this->fakeTicketingSideEffects();
        $payersOwnBooking = $this->createUnpaidGroupBooking();
        $paidBooking = $this->createUnpaidGroupBooking();

        $this->postPaymentCallback($payersOwnBooking, ['booking_id' => (string) $paidBooking->id]);
        $firstTicketId = $paidBooking->fresh()->ticket_id;
        $this->postPaymentCallback($payersOwnBooking, ['booking_id' => (string) $paidBooking->id]);

        $this->assertNotNull($firstTicketId);
        $this->assertSame($firstTicketId, $paidBooking->fresh()->ticket_id);
        $this->assertFalse($payersOwnBooking->fresh()->hasTicket());
    }

    public function test_payment_without_metadata_tickets_nothing(): void
    {
        $this->fakeTicketingSideEffects();
        $payersOwnBooking = $this->createUnpaidGroupBooking();

        $this->postPaymentCallback($payersOwnBooking, []);

        $this->assertFalse($payersOwnBooking->fresh()->hasTicket());
    }

    public function test_accepted_status_tickets_nothing(): void
    {
        $this->fakeTicketingSideEffects();
        $booking = $this->createUnpaidGroupBooking();

        $this->postPaymentCallback($booking, ['booking_id' => (string) $booking->id], status: 'ACCEPTED');

        $this->assertFalse($booking->fresh()->hasTicket());
    }

    private function fakeTicketingSideEffects(): void
    {
        Http::preventStrayRequests();
        Queue::fake([RecordTicketPaymentInCaisse::class]);
        $this->mock(NotificationService::class)->shouldIgnoreMissing();
        $this->mock(SMSSender::class)->shouldIgnoreMissing();
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function postPaymentCallback(Booking $payersBooking, array $metadata, string $status = 'SUCCESS'): void
    {
        $this->postJson('/go_travel_v4/public/api/mobile/payment/om/success', [
            'status' => $status,
            'customer' => ['idType' => 'MSISDN', 'id' => (string) $payersBooking->customer->phone_number],
            'metadata' => $metadata,
        ])->assertOk();
    }

    private function createUnpaidGroupBooking(): Booking
    {
        $trajet = Trajet::create(['name' => 'Caravane '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $depart = Depart::create([
            'name' => 'DEPART OM '.uniqid(),
            'date' => now()->addWeek(),
            'trajet_id' => $trajet->id,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
        $bus = $depart->buses()->create([
            'name' => 'Bus OM Test',
            'nombre_place' => 50,
            'ticket_price' => 4000,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);
        $bus->seats()->create(['booked' => false, 'price' => 4000, 'position_in_bus' => 1]);
        $customer = Customer::create([
            'prenom' => 'Awa',
            'nom' => 'Diop',
            'phone_number' => fake()->unique()->numerify('77#######'),
            'last_active' => now(),
        ]);

        return Booking::create([
            'customer_id' => $customer->id,
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'point_dep_id' => PointDep::create(['name' => 'Gare '.uniqid(), 'trajet_id' => $trajet->id, 'disabled' => false])->id,
            'destination_id' => Destination::create(['name' => 'Dakar centre', 'trajet_id' => $trajet->id])->id,
            'paye' => false,
            'group_id' => (int) BookingManager::generateBookingGroupId(),
        ]);
    }
}
