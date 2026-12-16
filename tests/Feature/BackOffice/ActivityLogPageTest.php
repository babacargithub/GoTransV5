<?php

namespace Tests\Feature\BackOffice;

use App\Enums\BookingTransferType;
use App\Enums\OrangeMoneyRefundStatus;
use App\Http\Controllers\BookingController;
use App\Livewire\BackOffice\ActivityLog;
use App\Models\Booking;
use App\Models\BookingTransfer;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\OrangeMoneyRefund;
use App\Models\OutboundSmsMessage;
use App\Models\Ticket;
use App\Models\Trajet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class ActivityLogPageTest extends TestCase
{
    use DatabaseTransactions;

    private Depart $depart;

    private Trajet $trajet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trajet = Trajet::query()->has('pointDeps')->has('destinations')->firstOrFail();
        $this->depart = Depart::create([
            'name' => 'DEPART '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $this->trajet->id,
            'closed' => false, 'locked' => false, 'canceled' => false,
        ]);
    }

    private function createCustomer(string $firstName, string $phoneNumber): Customer
    {
        return Customer::create(['prenom' => $firstName, 'nom' => 'Sarr', 'phone_number' => $phoneNumber]);
    }

    private function createBookingFor(Customer $customer, ?Ticket $ticket = null): Booking
    {
        $bus = $this->depart->buses()->first() ?? $this->depart->buses()->create([
            'name' => 'Bus Activité', 'nombre_place' => 50, 'ticket_price' => 3550, 'gp_ticket_price' => 6000, 'closed' => false,
        ]);

        return $bus->bookings()->create([
            'customer_id' => $customer->id,
            'depart_id' => $this->depart->id,
            'point_dep_id' => $this->trajet->pointDeps()->firstOrFail()->id,
            'destination_id' => $this->trajet->destinations()->firstOrFail()->id,
            'ticket_id' => $ticket?->id,
            'paye' => false,
        ]);
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('back-office.activities.index'))->assertRedirect(route('login'));
    }

    public function test_the_page_is_reserved_to_full_access_users(): void
    {
        $this->actingAs($this->createUserWithPermissions([]))
            ->get(route('back-office.activities.index'))
            ->assertForbidden();

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.activities.index'))
            ->assertOk();
    }

    public function test_the_admin_menu_links_to_the_activities_page(): void
    {
        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'))
            ->assertSee(route('back-office.activities.index'))
            ->assertSee('Activités');
    }

    public function test_cancellations_can_be_searched_by_phone_number_and_show_their_refund(): void
    {
        $searchedCustomer = $this->createCustomer('Awa', '771110001');
        $otherCustomer = $this->createCustomer('Binta', '782220002');
        $searchedBooking = $this->createBookingFor($searchedCustomer);
        $otherBooking = $this->createBookingFor($otherCustomer);
        $searchedBooking->delete();
        $otherBooking->delete();

        $component = Livewire::actingAs($this->createUserWithFullAccess())->test(ActivityLog::class);
        $this->assertEqualsCanonicalizing(
            [$searchedBooking->id, $otherBooking->id],
            collect($component->instance()->cancellationRows->items())->pluck('id')->all()
        );

        $component->set('phoneNumberSearch', '+221 77 111 00 01');
        $this->assertSame([$searchedBooking->id], collect($component->instance()->cancellationRows->items())->pluck('id')->all());
    }

    public function test_a_cancellation_shows_an_orange_money_refund_status(): void
    {
        $customer = $this->createCustomer('Awa', '771110001');
        $ticket = new Ticket;
        $ticket->forceFill([
            'number' => random_int(1_000_000, 9_999_999_999), 'price' => 3550, 'payment_method' => 'om',
            'comment' => 'MP'.uniqid(), 'used' => false, 'soldBy' => 'system', 'soldAt' => now(), 'expiryDate' => now()->addDays(30),
        ])->save();
        $booking = $this->createBookingFor($customer, $ticket);
        $booking->delete();
        OrangeMoneyRefund::factory()->create([
            'booking_id' => $booking->id,
            'ticket_id' => $ticket->id,
            'status' => OrangeMoneyRefundStatus::Succeeded,
        ]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(ActivityLog::class)
            ->set('phoneNumberSearch', '771110001')
            ->assertSee('Remboursé (Orange Money)');
    }

    public function test_transfers_are_listed_and_searchable_by_phone_number(): void
    {
        $searchedBooking = $this->createBookingFor($this->createCustomer('Awa', '771110001'));
        $otherBooking = $this->createBookingFor($this->createCustomer('Binta', '782220002'));
        $targetBus = $this->depart->buses()->create(['name' => 'Bus Cible', 'nombre_place' => 50, 'ticket_price' => 3550, 'closed' => false]);
        foreach ([$searchedBooking, $otherBooking] as $booking) {
            BookingTransfer::create([
                'booking_id' => $booking->id,
                'source_bus_id' => $booking->bus_id,
                'target_bus_id' => $targetBus->id,
                'transfer_type' => BookingTransferType::Individual,
                'transferred_at' => now(),
            ]);
        }

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(ActivityLog::class)
            ->call('showTab', 'transfers')
            ->set('phoneNumberSearch', '771110001')
            ->assertSee('Bus Cible')
            ->assertSee('771110001')
            ->assertDontSee('782220002');

        $this->assertCount(1, $component->instance()->transferRows->items());
    }

    public function test_notification_messages_are_searchable_by_phone_number_with_or_without_the_prefix(): void
    {
        OutboundSmsMessage::factory()->create(['recipient_phone_number' => '221771110001', 'content' => 'Message pour Awa']);
        OutboundSmsMessage::factory()->create(['recipient_phone_number' => '221782220002', 'content' => 'Message pour Binta']);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(ActivityLog::class)
            ->call('showTab', 'notifications')
            ->assertSee('Message pour Awa')
            ->assertSee('Message pour Binta')
            ->set('phoneNumberSearch', '+221771110001')
            ->assertSee('Message pour Awa')
            ->assertDontSee('Message pour Binta');
    }

    public function test_an_unknown_tab_name_is_ignored(): void
    {
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(ActivityLog::class)
            ->call('showTab', 'nonsense')
            ->assertSet('activeTab', 'cancellations');
    }

    public function test_a_cancellation_records_who_cancelled_it(): void
    {
        $staffCancelledBooking = $this->createBookingFor($this->createCustomer('Awa', '771110001'));
        $systemCancelledBooking = $this->createBookingFor($this->createCustomer('Binta', '782220002'));
        $staffMember = $this->createUserWithFullAccess();

        $this->actingAs($staffMember);
        app(BookingController::class)->cancelBooking($staffCancelledBooking);
        auth()->logout();
        app(BookingController::class)->cancelBooking($systemCancelledBooking);

        $this->assertSame($staffMember->username, Booking::onlyTrashed()->findOrFail($staffCancelledBooking->id)->deleted_by);
        $this->assertSame(Booking::CANCELLED_BY_SYSTEM, Booking::onlyTrashed()->findOrFail($systemCancelledBooking->id)->deleted_by);

        Livewire::actingAs($staffMember)
            ->test(ActivityLog::class)
            ->assertSee($staffMember->username);
    }
}
