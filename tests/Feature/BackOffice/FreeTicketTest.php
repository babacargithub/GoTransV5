<?php

namespace Tests\Feature\BackOffice;

use App\Enums\PermissionName;
use App\Jobs\RecordTicketPaymentInCaisse;
use App\Livewire\BackOffice\BusBookings;
use App\Livewire\BackOffice\FreeTicketStockList;
use App\Manager\BookingManager;
use App\Manager\TicketManager;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\FreeTicket;
use App\Models\HeureDepart;
use App\Models\PointDep;
use App\Models\Trajet;
use App\Models\User;
use App\Services\FreeTicketService;
use App\Utils\NotificationSender\SMSSender\SMSSender;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery\MockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\TestCase;

class FreeTicketTest extends TestCase
{
    use DatabaseTransactions;

    private const OPERATIONS_MANAGER_PHONE = '773300853';

    private const BUS_DISPATCH_PHONE = '771273535';

    private MockInterface $smsSender;

    private Bus $bus;

    private PointDep $pointDep;

    private Destination $destination;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->smsSender = $this->mock(SMSSender::class);
        $this->smsSender->shouldReceive('sendSms')->andReturn(true)->byDefault();

        $trajet = Trajet::create(['name' => 'Caravane '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $depart = Depart::create([
            'name' => 'DEPART GRATUIT '.uniqid(),
            'date' => now()->addDays(5),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
        $this->bus = $depart->buses()->create([
            'name' => 'Bus Gratuit',
            'nombre_place' => 10,
            'ticket_price' => 4000,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);
        foreach (range(1, 4) as $seatNumber) {
            $seatId = \DB::table('seats')->where('number', $seatNumber)->value('id')
                ?? \DB::table('seats')->insertGetId(['number' => $seatNumber]);
            $this->bus->seats()->create(['seat_id' => $seatId, 'booked' => false, 'price' => 4000]);
        }
        $this->pointDep = PointDep::create(['name' => 'Gare '.uniqid(), 'trajet_id' => $trajet->id]);
        HeureDepart::create(['depart_id' => $depart->id, 'bus_id' => $this->bus->id, 'point_dep_id' => $this->pointDep->id, 'heureDepart' => '07:30']);
        $this->destination = Destination::create(['name' => 'Dakar centre', 'trajet_id' => $trajet->id]);
    }

    private function createUnpaidBooking(): Booking
    {
        $customer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => '77'.random_int(1000000, 9999999), 'last_active' => now()]);

        return Booking::create([
            'customer_id' => $customer->id,
            'depart_id' => $this->bus->depart_id,
            'bus_id' => $this->bus->id,
            'point_dep_id' => $this->pointDep->id,
            'destination_id' => $this->destination->id,
            'paye' => false,
        ]);
    }

    private function createAgentWithStock(int $quantity): User
    {
        $agent = $this->createUserWithPermissions([PermissionName::OfferFreeTicket->value, PermissionName::CancelPaidBooking->value]);

        if ($quantity > 0) {
            app(FreeTicketService::class)->grantBatch($agent, $quantity, $agent);
        }

        return $agent;
    }

    private function offerFreeTicketOnPassengersPage(User $agent, Booking $booking)
    {
        return Livewire::actingAs($agent)
            ->test(BusBookings::class, ['bus' => $this->bus])
            ->call('askToConfirmTicketPayment', $booking->id)
            ->set('paymentMethodChoice', 'free')
            ->set('freeTicketReason', 'Affilié')
            ->call('submitTicketPayment');
    }

    private function remainingStockOf(User $agent): int
    {
        return app(FreeTicketService::class)->remainingStockOf($agent);
    }

    public function test_an_agent_offers_a_free_ticket_that_seats_the_passenger_without_recording_money(): void
    {
        $agent = $this->createAgentWithStock(3);
        $booking = $this->createUnpaidBooking();
        $this->smsSender->shouldReceive('sendSms')->once()
            ->with(\Mockery::any(), \Mockery::on(fn (string $message) => str_contains($message, 'Ticket gratuit') && ! str_contains($message, 'acheté')))
            ->andReturn(true);

        $this->offerFreeTicketOnPassengersPage($agent, $booking)->assertSet('flashErrorMessage', null);

        $booking->refresh();
        $this->assertSame(0, (int) $booking->ticket->price);
        $this->assertSame('free', $booking->ticket->payment_method);
        $this->assertNotNull($booking->seat_id);
        $this->assertSame(2, $this->remainingStockOf($agent));
        $this->assertDatabaseHas('free_tickets', ['booking_id' => $booking->id, 'offered_by_user_id' => $agent->id, 'reason' => 'Affilié']);
        Queue::assertNotPushed(RecordTicketPaymentInCaisse::class);
    }

    public function test_an_agent_with_an_empty_stock_cannot_offer_a_ticket(): void
    {
        $agent = $this->createAgentWithStock(0);
        $booking = $this->createUnpaidBooking();

        $this->offerFreeTicketOnPassengersPage($agent, $booking)
            ->assertSet('flashErrorMessage', 'Stock de billets gratuits épuisé : appelez le superviseur.');

        $this->assertNull($booking->refresh()->ticket_id);
    }

    public function test_an_already_ticketed_booking_does_not_spend_stock_again(): void
    {
        $agent = $this->createAgentWithStock(3);
        $booking = $this->createUnpaidBooking();

        $this->offerFreeTicketOnPassengersPage($agent, $booking);
        $this->offerFreeTicketOnPassengersPage($agent, $booking)
            ->assertSet('flashErrorMessage', 'Cette réservation a déjà un billet.');

        $this->assertSame(2, $this->remainingStockOf($agent));
    }

    public function test_offering_requires_the_permission(): void
    {
        $userWithoutPermission = $this->createUserWithPermissions([]);
        app(FreeTicketService::class)->grantBatch($userWithoutPermission, 3, $userWithoutPermission);
        $booking = $this->createUnpaidBooking();

        Livewire::actingAs($userWithoutPermission)
            ->test(BusBookings::class, ['bus' => $this->bus])
            ->call('askToConfirmTicketPayment', $booking->id)
            ->assertDontSee('Offrir le billet')
            ->set('paymentMethodChoice', 'free')
            ->set('freeTicketReason', 'Affilié')
            ->call('submitTicketPayment');

        $this->assertNull($booking->refresh()->ticket_id);
    }

    public function test_cancelling_before_departure_returns_the_ticket_and_restoring_spends_it_again(): void
    {
        $agent = $this->createAgentWithStock(1);
        $booking = $this->createUnpaidBooking();
        $this->offerFreeTicketOnPassengersPage($agent, $booking);

        $booking->refresh()->delete();
        $this->assertSame(1, $this->remainingStockOf($agent));

        app(BookingManager::class)->restoreCancelledBooking($booking->refresh());
        $this->assertSame(0, $this->remainingStockOf($agent));
    }

    public function test_a_cancelled_free_booking_cannot_be_restored_once_the_stock_was_spent_elsewhere(): void
    {
        $agent = $this->createAgentWithStock(1);
        $cancelledBooking = $this->createUnpaidBooking();
        $this->offerFreeTicketOnPassengersPage($agent, $cancelledBooking);
        $cancelledBooking->refresh()->freeSeat()->delete();
        $this->offerFreeTicketOnPassengersPage($agent, $this->createUnpaidBooking());

        $this->expectException(UnprocessableEntityHttpException::class);

        app(BookingManager::class)->restoreCancelledBooking($cancelledBooking->refresh());
    }

    public function test_cancelling_after_departure_keeps_the_ticket_spent(): void
    {
        $agent = $this->createAgentWithStock(1);
        $booking = $this->createUnpaidBooking();
        $this->offerFreeTicketOnPassengersPage($agent, $booking);

        $this->travel(6)->days();
        $booking->refresh()->delete();

        $this->assertSame(0, $this->remainingStockOf($agent));
    }

    public function test_an_online_payment_for_a_free_ticket_keeps_it_and_alerts_the_supervisor_once(): void
    {
        $agent = $this->createAgentWithStock(1);
        $booking = $this->createUnpaidBooking();
        $this->offerFreeTicketOnPassengersPage($agent, $booking);
        $freeTicketId = $booking->refresh()->ticket_id;
        $this->smsSender->shouldReceive('sendSms')->once()->with(self::OPERATIONS_MANAGER_PHONE, \Mockery::pattern('/billet gratuit/'))->andReturn(true);

        app(BookingManager::class)->saveTicketPayementForOnlineUsers($booking, new NullLogger, 'wave');
        app(BookingManager::class)->saveTicketPayementForOnlineUsers($booking, new NullLogger, 'wave');

        $this->assertSame($freeTicketId, $booking->refresh()->ticket_id);
        $this->assertNotNull(FreeTicket::query()->where('ticket_id', $freeTicketId)->value('payment_alert_sent_at'));
    }

    public function test_a_ticket_priced_zero_is_not_replaced_by_the_default_price(): void
    {
        $this->createAgentWithStock(0);

        $this->assertSame(0, app(TicketManager::class)->provideOne(0)->price);
    }

    public function test_the_manager_and_dispatch_are_texted_once_when_a_ticket_leaves_a_single_seat(): void
    {
        $this->bus->update(['nombre_place' => 2]);
        $agent = $this->createAgentWithStock(1);
        $booking = $this->createUnpaidBooking();
        foreach ([self::OPERATIONS_MANAGER_PHONE, self::BUS_DISPATCH_PHONE] as $alertedPhoneNumber) {
            $this->smsSender->shouldReceive('sendSms')->once()->with($alertedPhoneNumber, \Mockery::pattern('/il reste 1 place/'))->andReturn(true);
        }

        $this->offerFreeTicketOnPassengersPage($agent, $booking);
        $booking->refresh()->update(['agent_note' => 'Arrive en retard']);

        $this->assertFalse($this->bus->refresh()->isClosed());
    }

    public function test_a_supervisor_refill_adds_to_the_agent_stock(): void
    {
        $agent = $this->createAgentWithStock(1);
        $supervisor = $this->createUserWithPermissions([PermissionName::ManageFreeTicketStock->value]);

        Livewire::actingAs($supervisor)
            ->test(FreeTicketStockList::class)
            ->call('askToRefill', $agent->id)
            ->call('refill')
            ->assertHasNoErrors();

        $this->assertSame(4, $this->remainingStockOf($agent));
    }

    public function test_an_agent_cannot_open_the_stock_management_page(): void
    {
        $agent = $this->createAgentWithStock(0);

        $this->actingAs($agent)->get(route('back-office.free-tickets.index'))->assertForbidden();
    }
}
