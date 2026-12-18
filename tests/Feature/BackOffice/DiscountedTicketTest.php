<?php

namespace Tests\Feature\BackOffice;

use App\Enums\PermissionName;
use App\Jobs\RecordTicketPaymentInCaisse;
use App\Livewire\BackOffice\BusBookings;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\HeureDepart;
use App\Models\PointDep;
use App\Models\Trajet;
use App\Models\User;
use App\Utils\NotificationSender\SMSSender\SMSSender;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class DiscountedTicketTest extends TestCase
{
    use DatabaseTransactions;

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
            'name' => 'DEPART REDUIT '.uniqid(),
            'date' => now()->addDays(5),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
        $this->bus = $depart->buses()->create([
            'name' => 'Bus Reduit',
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

    private function payOnPassengersPage(User $user, Booking $booking, string $paymentMethod, ?int $discountedPrice, string $reason = 'Client fidèle')
    {
        $component = Livewire::actingAs($user)
            ->test(BusBookings::class, ['bus' => $this->bus])
            ->call('askToConfirmTicketPayment', $booking->id)
            ->set('paymentMethodChoice', $paymentMethod)
            ->set('providerTransactionId', 'TX'.uniqid());

        if ($discountedPrice !== null) {
            $component->set('isSellingAtDiscountedPrice', true)
                ->set('discountedTicketPrice', $discountedPrice)
                ->set('discountReason', $reason);
        }

        return $component->call('submitTicketPayment');
    }

    public function test_a_permitted_user_sells_a_ticket_at_a_lower_price_and_the_sale_is_recorded_at_that_price(): void
    {
        $user = $this->createUserWithPermissions([PermissionName::SellDiscountedTicket->value]);
        $booking = $this->createUnpaidBooking();

        $this->payOnPassengersPage($user, $booking, 'cash', 2500)->assertSet('flashErrorMessage', null);

        $booking->refresh();
        $this->assertSame(2500, (int) $booking->ticket->price);
        $this->assertSame('cash', $booking->ticket->payment_method);
        $this->assertNotNull($booking->seat_id);
        $this->assertDatabaseHas('discounted_tickets', [
            'ticket_id' => $booking->ticket_id,
            'standard_price' => 4000,
            'sold_price' => 2500,
            'reason' => 'Client fidèle',
            'granted_by_user_id' => $user->id,
        ]);
        Queue::assertPushed(RecordTicketPaymentInCaisse::class);
    }

    public function test_without_the_permission_the_ticket_is_not_sold_at_a_lower_price(): void
    {
        $user = $this->createUserWithPermissions([PermissionName::CancelPaidBooking->value]);
        $booking = $this->createUnpaidBooking();

        $this->payOnPassengersPage($user, $booking, 'cash', 2500);

        $this->assertNull($booking->refresh()->ticket_id);
        $this->assertDatabaseMissing('discounted_tickets', ['booking_id' => $booking->id]);
    }

    public function test_the_discounted_price_must_be_below_the_standard_price(): void
    {
        $user = $this->createUserWithPermissions([PermissionName::SellDiscountedTicket->value]);
        $booking = $this->createUnpaidBooking();

        $this->payOnPassengersPage($user, $booking, 'cash', 4000);

        $this->assertNull($booking->refresh()->ticket_id);
        $this->assertDatabaseMissing('discounted_tickets', ['booking_id' => $booking->id]);
    }

    public function test_a_discount_requires_a_reason(): void
    {
        $user = $this->createUserWithPermissions([PermissionName::SellDiscountedTicket->value]);
        $booking = $this->createUnpaidBooking();

        $this->payOnPassengersPage($user, $booking, 'cash', 2500, '')->assertHasErrors('discountReason');

        $this->assertNull($booking->refresh()->ticket_id);
    }

    public function test_a_regular_sale_does_not_create_a_discount_record(): void
    {
        $user = $this->createUserWithPermissions([PermissionName::SellDiscountedTicket->value]);
        $booking = $this->createUnpaidBooking();

        $this->payOnPassengersPage($user, $booking, 'cash', null);

        $this->assertSame(4000, (int) $booking->refresh()->ticket->price);
        $this->assertDatabaseMissing('discounted_tickets', ['booking_id' => $booking->id]);
    }

    public function test_the_ticket_page_shows_the_standard_price_of_a_discounted_ticket(): void
    {
        $user = $this->createUserWithPermissions([PermissionName::SellDiscountedTicket->value]);
        $booking = $this->createUnpaidBooking();
        $this->payOnPassengersPage($user, $booking, 'cash', 2500);

        $ticketPage = $this->actingAs($user)->get(route('back-office.bookings.ticket', $booking));

        $ticketPage->assertOk()->assertSee('4 000 F CFA', false)->assertDontSee('2 500 F CFA', false);
    }

    public function test_the_passengers_page_flags_discounted_tickets_and_offers_the_discount_only_with_the_permission(): void
    {
        $seller = $this->createUserWithPermissions([PermissionName::SellDiscountedTicket->value]);
        $otherAgent = $this->createUserWithPermissions([PermissionName::CancelPaidBooking->value]);
        $booking = $this->createUnpaidBooking();
        $this->payOnPassengersPage($seller, $booking, 'cash', 2500);
        $unpaidBooking = $this->createUnpaidBooking();

        Livewire::actingAs($seller)->test(BusBookings::class, ['bus' => $this->bus])
            ->assertSee('Prix réduit')
            ->call('askToConfirmTicketPayment', $unpaidBooking->id)
            ->assertSee('Vendre à prix réduit')
            ->assertSee('4 000 F');
        Livewire::actingAs($otherAgent)->test(BusBookings::class, ['bus' => $this->bus])
            ->call('askToConfirmTicketPayment', $unpaidBooking->id)
            ->assertDontSee('Vendre à prix réduit');
    }
}
