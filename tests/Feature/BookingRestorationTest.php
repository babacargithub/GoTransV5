<?php

namespace Tests\Feature;

use App\Enums\OrangeMoneyRefundStatus;
use App\Livewire\BackOffice\GlobalSearch;
use App\Manager\BookingManager;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\OrangeMoneyRefund;
use App\Models\Ticket;
use App\Models\Trajet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\TestCase;

class BookingRestorationTest extends TestCase
{
    use DatabaseTransactions;

    private Depart $depart;

    private Bus $bus;

    private Customer $customer;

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
        $this->bus = $this->createBusWithSeats(numberOfSeats: 3);
        $this->customer = $this->createCustomer();
    }

    private function createCustomer(): Customer
    {
        return Customer::create([
            'prenom' => 'Fatou',
            'nom' => 'Sarr',
            'phone_number' => 770000000 + random_int(1, 8999999),
        ]);
    }

    private function createBusWithSeats(int $numberOfSeats): Bus
    {
        $bus = $this->depart->buses()->create([
            'name' => 'Bus '.uniqid(), 'nombre_place' => $numberOfSeats, 'ticket_price' => 3550, 'gp_ticket_price' => 6000, 'closed' => false,
        ]);
        $bus->seats()->createMany(
            collect(range(1, $numberOfSeats))->map(fn (int $position): array => [
                'booked' => false, 'price' => 3550, 'position_in_bus' => $position,
            ])->all()
        );

        return $bus;
    }

    private function createBooking(Customer $customer, ?Ticket $ticket = null): Booking
    {
        return $this->bus->bookings()->create([
            'customer_id' => $customer->id,
            'depart_id' => $this->depart->id,
            'point_dep_id' => $this->trajet->pointDeps()->firstOrFail()->id,
            'destination_id' => $this->trajet->destinations()->firstOrFail()->id,
            'ticket_id' => $ticket?->id,
            'paye' => false,
        ]);
    }

    private function createCancelledBooking(?Ticket $ticket = null): Booking
    {
        $booking = $this->createBooking($this->customer, $ticket);
        $booking->delete();

        return $booking->fresh() ?? Booking::withTrashed()->findOrFail($booking->id);
    }

    private function createTicket(): Ticket
    {
        $ticket = new Ticket;
        $ticket->forceFill([
            'number' => random_int(1_000_000, 9_999_999_999),
            'price' => 3550,
            'payment_method' => 'wave',
            'comment' => 'cos-'.uniqid(),
            'used' => false,
            'soldBy' => 'system',
            'soldAt' => now(),
            'expiryDate' => now()->addDays(30),
        ])->save();

        return $ticket;
    }

    private function assertRestorationRefused(Booking $cancelledBooking, string $expectedMessageFragment): void
    {
        try {
            app(BookingManager::class)->restoreCancelledBooking($cancelledBooking);
            $this->fail('The restoration should have been refused.');
        } catch (UnprocessableEntityHttpException $exception) {
            $this->assertStringContainsString($expectedMessageFragment, $exception->getMessage());
        }

        $this->assertSame($cancelledBooking->trashed(), Booking::withTrashed()->findOrFail($cancelledBooking->id)->trashed());
    }

    public function test_a_cancelled_booking_is_put_back_with_a_free_seat(): void
    {
        $cancelledBooking = $this->createCancelledBooking();

        app(BookingManager::class)->restoreCancelledBooking($cancelledBooking);

        $restoredBooking = Booking::findOrFail($cancelledBooking->id);
        $this->assertNotNull($restoredBooking->seat_id);
        $this->assertTrue($restoredBooking->seat->isBooked());
        $this->assertSame(2, $this->bus->fresh()->seatsLeft());
    }

    public function test_a_closed_depart_refuses_the_restoration(): void
    {
        $cancelledBooking = $this->createCancelledBooking();
        $this->depart->update(['closed' => true]);

        $this->assertRestorationRefused($cancelledBooking, 'fermé ou gelé');
    }

    public function test_a_frozen_depart_refuses_the_restoration(): void
    {
        $cancelledBooking = $this->createCancelledBooking();
        $this->depart->update(['locked' => true]);

        $this->assertRestorationRefused($cancelledBooking, 'fermé ou gelé');
    }

    public function test_a_closed_bus_refuses_the_restoration(): void
    {
        $cancelledBooking = $this->createCancelledBooking();
        $this->bus->update(['closed' => true]);

        $this->assertRestorationRefused($cancelledBooking, 'Le bus est fermé');
    }

    public function test_a_full_bus_refuses_the_restoration(): void
    {
        $cancelledBooking = $this->createCancelledBooking();
        foreach ($this->bus->seats as $seat) {
            $otherBooking = $this->createBooking($this->createCustomer());
            $otherBooking->update(['seat_id' => $seat->id]);
        }

        $this->assertRestorationRefused($cancelledBooking, 'Le bus est plein');
    }

    public function test_a_customer_with_another_live_booking_on_the_depart_cannot_be_restored(): void
    {
        $cancelledBooking = $this->createCancelledBooking();
        $this->createBooking($this->customer);

        $this->assertRestorationRefused($cancelledBooking, 'déjà une réservation en cours');
    }

    public function test_a_refunded_ticket_refuses_the_restoration(): void
    {
        $cancelledBooking = $this->createCancelledBooking($this->createTicket());
        OrangeMoneyRefund::factory()->create([
            'booking_id' => $cancelledBooking->id,
            'ticket_id' => $cancelledBooking->ticket_id,
            'status' => OrangeMoneyRefundStatus::Succeeded,
        ]);

        $this->assertRestorationRefused($cancelledBooking, 'remboursé');
    }

    public function test_a_live_booking_cannot_be_restored(): void
    {
        $liveBooking = $this->createBooking($this->customer);

        $this->assertRestorationRefused($liveBooking->fresh(), "n'est pas annulée");
    }

    public function test_the_search_dialog_puts_a_cancelled_booking_back_after_confirmation(): void
    {
        $cancelledBooking = $this->createCancelledBooking();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(GlobalSearch::class)
            ->set('searchQuery', (string) $this->customer->phone_number)
            ->call('askToConfirmBookingRestoration', $cancelledBooking->id)
            ->assertSet('pendingActionName', 'restore-booking')
            ->call('confirmPendingAction')
            ->assertSet('flashStatusMessage', 'Réservation de '.normalize_passenger_display_name($this->customer->full_name).' remise.');

        $this->assertFalse(Booking::withTrashed()->findOrFail($cancelledBooking->id)->trashed());
    }

    public function test_the_search_dialog_shows_the_refusal_reason(): void
    {
        $cancelledBooking = $this->createCancelledBooking();
        $this->depart->update(['closed' => true]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(GlobalSearch::class)
            ->set('searchQuery', (string) $this->customer->phone_number)
            ->call('askToConfirmBookingRestoration', $cancelledBooking->id)
            ->call('confirmPendingAction')
            ->assertSet('flashErrorMessage', 'Le départ est fermé ou gelé : impossible de remettre cette réservation.');
    }

    public function test_putting_a_booking_back_requires_the_cancel_permission(): void
    {
        $cancelledBooking = $this->createCancelledBooking();

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(GlobalSearch::class)
            ->set('searchQuery', (string) $this->customer->phone_number)
            ->call('askToConfirmBookingRestoration', $cancelledBooking->id)
            ->call('confirmPendingAction')
            ->assertSet('flashStatusMessage', null);

        $this->assertTrue(Booking::withTrashed()->findOrFail($cancelledBooking->id)->trashed());
    }

    public function test_searching_by_group_id_lists_every_booking_of_the_group_across_customers(): void
    {
        $groupId = BookingManager::generateBookingGroupId();
        $firstBooking = $this->createBooking($this->customer);
        $secondBooking = $this->createBooking($this->createCustomer());
        $cancelledBooking = $this->createBooking($this->createCustomer());
        Booking::whereIn('id', [$firstBooking->id, $secondBooking->id, $cancelledBooking->id])->update(['group_id' => $groupId]);
        $cancelledBooking->delete();
        $otherGroupBooking = $this->createBooking($this->createCustomer());
        $otherGroupBooking->update(['group_id' => BookingManager::generateBookingGroupId()]);

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(GlobalSearch::class)
            ->set('searchQuery', $groupId)
            ->assertSet('showResultDialog', true)
            ->assertSet('foundGroupId', $groupId)
            ->assertSee('2 / 3 réservation(s) en cours');

        $this->assertSame(
            [$firstBooking->id, $secondBooking->id, $cancelledBooking->id],
            collect($component->instance()->groupBookingRows)->pluck('id')->all()
        );
    }

    public function test_an_unknown_group_id_shows_the_no_result_toast(): void
    {
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(GlobalSearch::class)
            ->set('searchQuery', '999999999999')
            ->assertSet('showResultDialog', false)
            ->assertDispatched('global-search-no-result');
    }

    public function test_a_cancelled_booking_of_a_group_can_be_put_back_from_the_group_result(): void
    {
        $groupId = BookingManager::generateBookingGroupId();
        $cancelledBooking = $this->createCancelledBooking();
        Booking::withTrashed()->whereKey($cancelledBooking->id)->update(['group_id' => $groupId]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(GlobalSearch::class)
            ->set('searchQuery', $groupId)
            ->call('askToConfirmBookingRestoration', $cancelledBooking->id)
            ->call('confirmPendingAction');

        $this->assertFalse(Booking::withTrashed()->findOrFail($cancelledBooking->id)->trashed());
    }
}
