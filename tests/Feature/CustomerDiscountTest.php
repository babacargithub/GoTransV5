<?php

namespace Tests\Feature;

use App\Enums\PermissionName;
use App\Http\Controllers\BookingController;
use App\Jobs\RecordTicketPaymentInCaisse;
use App\Livewire\BackOffice\CustomerDiscountList;
use App\Manager\BookingManager;
use App\Manager\TicketManager;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerDiscount;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\PointDep;
use App\Models\Ticket;
use App\Models\Trajet;
use App\Services\CustomerDiscountService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerDiscountTest extends TestCase
{
    use DatabaseTransactions;

    private const TICKET_PRICE = 4000;

    private function createDepartWithBus(): Depart
    {
        $trajet = Trajet::create(['name' => 'Trajet Remise '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $depart = Depart::create([
            'name' => 'DEPART REMISE '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $trajet->id,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
            'closed' => false, 'locked' => false, 'canceled' => false,
        ]);
        $bus = $depart->buses()->create(['name' => 'Bus Remise', 'nombre_place' => 50, 'ticket_price' => self::TICKET_PRICE, 'gp_ticket_price' => 6000, 'closed' => false]);
        $bus->seats()->createMany(collect(range(1, 10))->map(fn (int $position) => ['booked' => false, 'price' => self::TICKET_PRICE, 'position_in_bus' => $position])->all());
        PointDep::create(['name' => 'Gare '.uniqid(), 'trajet_id' => $trajet->id, 'disabled' => false]);
        Destination::create(['name' => 'Centre', 'trajet_id' => $trajet->id]);

        return $depart;
    }

    private function createUnpaidBooking(Customer $customer, ?Depart $depart = null): Booking
    {
        $depart ??= $this->createDepartWithBus();

        return Booking::create([
            'customer_id' => $customer->id,
            'depart_id' => $depart->id,
            'bus_id' => $depart->buses()->firstOrFail()->id,
            'point_dep_id' => PointDep::where('trajet_id', $depart->trajet_id)->firstOrFail()->id,
            'destination_id' => Destination::where('trajet_id', $depart->trajet_id)->firstOrFail()->id,
            'paye' => false,
            'group_id' => (int) BookingManager::generateBookingGroupId(),
        ]);
    }

    private function createCustomer(): Customer
    {
        return Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => fake()->unique()->numerify('77#######'), 'last_active' => now()]);
    }

    private function giveDiscount(Customer $customer, int $amount): CustomerDiscount
    {
        return CustomerDiscount::factory()->create(['customer_id' => $customer->id, 'amount' => $amount]);
    }

    private function priceOf(Booking $booking, string $paymentMethod = 'cash'): int
    {
        return app(TicketManager::class)->calculateTicketPriceForBooking($booking->fresh(), $paymentMethod);
    }

    public function test_a_saved_discount_lowers_the_price_of_that_customers_booking_only(): void
    {
        $customer = $this->createCustomer();
        $this->giveDiscount($customer, 1000);

        $this->assertSame(3000, $this->priceOf($this->createUnpaidBooking($customer)));
        $this->assertSame(self::TICKET_PRICE, $this->priceOf($this->createUnpaidBooking($this->createCustomer())));
    }

    public function test_the_discount_applies_to_the_online_payment_price_including_fees(): void
    {
        $customer = $this->createCustomer();
        $this->giveDiscount($customer, 1000);

        $this->assertSame(3040, $this->priceOf($this->createUnpaidBooking($customer), 'wave'));
    }

    public function test_several_discounts_stack_oldest_first_and_never_bring_the_ticket_below_the_minimum(): void
    {
        $customer = $this->createCustomer();
        $this->giveDiscount($customer, 1500);
        $this->giveDiscount($customer, 1500);
        $this->giveDiscount($customer, 1500);

        $this->assertSame(CustomerDiscountService::MINIMUM_PAYABLE_PRICE, $this->priceOf($this->createUnpaidBooking($customer)));
    }

    public function test_cancelled_and_used_discounts_do_not_apply(): void
    {
        $customer = $this->createCustomer();
        $this->giveDiscount($customer, 1000)->update(['cancelled_at' => now()]);
        $this->giveDiscount($customer, 1000)->update(['used_at' => now()]);

        $this->assertSame(self::TICKET_PRICE, $this->priceOf($this->createUnpaidBooking($customer)));
    }

    public function test_paying_the_ticket_charges_the_reduced_price_and_uses_the_discount_once(): void
    {
        Queue::fake([RecordTicketPaymentInCaisse::class]);
        $this->mock(NotificationService::class)->shouldIgnoreMissing();
        $customer = $this->createCustomer();
        $discount = $this->giveDiscount($customer, 1000);
        $paidBooking = $this->createUnpaidBooking($customer);

        app(BookingManager::class)->assignTicketToBooking($paidBooking, 'wave');

        $ticket = Ticket::findOrFail($paidBooking->fresh()->ticket_id);
        $this->assertSame(3040, (int) $ticket->price);
        $discount->refresh();
        $this->assertNotNull($discount->used_at);
        $this->assertSame($paidBooking->id, $discount->used_on_booking_id);
        $this->assertSame($ticket->id, $discount->used_on_ticket_id);
        $this->assertSame(1000, $discount->applied_amount);

        $nextBooking = $this->createUnpaidBooking($customer);
        $this->assertSame(4040, $this->priceOf($nextBooking, 'wave'));
    }

    public function test_the_same_payment_can_never_consume_more_discounts_on_a_second_notification(): void
    {
        $customer = $this->createCustomer();
        $booking = $this->createUnpaidBooking($customer);
        $ticket = app(TicketManager::class)->provideOne(3000);
        $ticket->soldBy = 'system';
        $ticket->save();
        $this->giveDiscount($customer, 1000);
        $service = app(CustomerDiscountService::class);

        $firstDeduction = $service->consumeFor($booking, $ticket, self::TICKET_PRICE);
        $this->giveDiscount($customer, 1000);
        $secondDeduction = $service->consumeFor($booking, $ticket, self::TICKET_PRICE);

        $this->assertSame(1000, $firstDeduction);
        $this->assertSame(0, $secondDeduction);
        $this->assertSame(1, CustomerDiscount::query()->available()->where('customer_id', $customer->id)->count());
    }

    public function test_collecting_a_cash_payment_charges_the_reduced_price_and_uses_the_discount(): void
    {
        Queue::fake([RecordTicketPaymentInCaisse::class]);
        $this->mock(NotificationService::class)->shouldIgnoreMissing();
        $customer = $this->createCustomer();
        $discount = $this->giveDiscount($customer, 1000);
        $booking = $this->createUnpaidBooking($customer);
        $this->actingAs($this->createUserWithPermissions([]));

        app(BookingController::class)->saveTicketPayment($booking, Request::create('/', 'POST'));

        $this->assertSame(3000, (int) Ticket::findOrFail($booking->fresh()->ticket_id)->price);
        $this->assertNotNull($discount->fresh()->used_at);
    }

    public function test_a_price_keyed_in_by_staff_leaves_the_customers_discount_untouched(): void
    {
        Queue::fake([RecordTicketPaymentInCaisse::class]);
        $this->mock(NotificationService::class)->shouldIgnoreMissing();
        $customer = $this->createCustomer();
        $discount = $this->giveDiscount($customer, 1000);
        $booking = $this->createUnpaidBooking($customer);
        $staffUser = $this->createUserWithPermissions([PermissionName::SellDiscountedTicket->value]);
        $this->actingAs($staffUser);
        request()->setUserResolver(fn () => $staffUser);

        app(BookingController::class)->saveTicketPayment($booking, Request::create('/', 'POST', ['discounted_ticket_price' => 2000, 'discount_reason' => 'Geste commercial']));

        $this->assertSame(2000, (int) Ticket::findOrFail($booking->fresh()->ticket_id)->price);
        $this->assertNull($discount->fresh()->used_at);
    }

    public function test_staff_with_the_permission_creates_a_discount_for_a_customer(): void
    {
        $customer = $this->createCustomer();
        $manager = $this->createUserWithPermissions([PermissionName::ManageCustomerDiscounts->value]);

        Livewire::actingAs($manager)->test(CustomerDiscountList::class)
            ->call('openCreateModal')
            ->call('selectCustomer', $customer->id)
            ->set('discountAmount', 2500)
            ->set('discountReason', 'Bus en panne')
            ->call('createDiscount')
            ->assertHasNoErrors();

        $discount = CustomerDiscount::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(2500, $discount->amount);
        $this->assertSame('Bus en panne', $discount->reason);
        $this->assertSame($manager->id, $discount->created_by_user_id);
    }

    public function test_a_discount_needs_a_customer_a_reasonable_amount_and_a_reason(): void
    {
        $manager = $this->createUserWithPermissions([PermissionName::ManageCustomerDiscounts->value]);

        Livewire::actingAs($manager)->test(CustomerDiscountList::class)
            ->set('discountAmount', CustomerDiscountList::MAXIMUM_DISCOUNT_AMOUNT + 1)
            ->call('createDiscount')
            ->assertHasErrors(['selectedCustomerId', 'discountAmount', 'discountReason']);
    }

    public function test_staff_without_the_permission_cannot_create_or_cancel_a_discount(): void
    {
        $customer = $this->createCustomer();
        $discount = $this->giveDiscount($customer, 1000);
        $user = $this->createUserWithPermissions([PermissionName::ManageIncidents->value]);

        Livewire::actingAs($user)->test(CustomerDiscountList::class)
            ->set('selectedCustomerId', $customer->id)
            ->set('discountAmount', 1000)
            ->set('discountReason', 'Test')
            ->call('createDiscount')
            ->call('askToCancelDiscount', $discount->id)
            ->call('confirmCancelDiscount');

        $this->assertSame(1, CustomerDiscount::query()->where('customer_id', $customer->id)->count());
        $this->assertNull($discount->fresh()->cancelled_at);
    }

    public function test_an_unused_discount_can_be_cancelled_but_a_used_one_cannot(): void
    {
        $customer = $this->createCustomer();
        $unusedDiscount = $this->giveDiscount($customer, 1000);
        $usedDiscount = $this->giveDiscount($customer, 1000);
        $usedDiscount->update(['used_at' => now()]);
        $manager = $this->createUserWithPermissions([PermissionName::ManageCustomerDiscounts->value]);

        Livewire::actingAs($manager)->test(CustomerDiscountList::class)
            ->call('askToCancelDiscount', $unusedDiscount->id)
            ->call('confirmCancelDiscount')
            ->call('askToCancelDiscount', $usedDiscount->id)
            ->call('confirmCancelDiscount');

        $this->assertNotNull($unusedDiscount->fresh()->cancelled_at);
        $this->assertSame($manager->id, $unusedDiscount->fresh()->cancelled_by_user_id);
        $this->assertNull($usedDiscount->fresh()->cancelled_at);
    }

    public function test_the_page_is_listed_with_its_filters_for_staff_with_the_permission(): void
    {
        $customer = $this->createCustomer();
        $this->giveDiscount($customer, 1000);
        $manager = $this->createUserWithPermissions([PermissionName::ManageCustomerDiscounts->value]);

        Livewire::actingAs($manager)->test(CustomerDiscountList::class)
            ->assertSee($customer->full_name)
            ->set('statusFilter', CustomerDiscountList::STATUS_USED)
            ->assertDontSee($customer->phone_number);
    }
}
