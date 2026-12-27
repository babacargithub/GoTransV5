<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\TicketList;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\Seat;
use App\Models\Ticket;
use App\Models\Trajet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class TicketListPageTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Sells one ticket on a new départ and bus, booked for a new customer. Each test uses its own unique
     * seller names so the figures stay exact whatever tickets the database already holds.
     */
    private function sellTicket(string $soldBy, string $paymentMethod, int $price, ?Depart $depart = null, string $customerFirstName = 'Awa'): Ticket
    {
        $trajet = Trajet::query()->has('pointDeps')->has('destinations')->firstOrFail();

        $depart ??= Depart::create([
            'name' => 'DEPART TICKET LIST '.uniqid(),
            'date' => '2031-06-10 08:00:00',
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);

        $bus = $depart->buses()->firstOrCreate(['name' => 'Bus Ticket List'], [
            'nombre_place' => 57,
            'ticket_price' => $price,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        $ticket = new Ticket;
        $ticket->forceFill([
            'number' => random_int(1_000_000_000, 9_999_999_999),
            'price' => $price,
            'payment_method' => $paymentMethod,
            'used' => true,
            'soldBy' => $soldBy,
            'soldAt' => now(),
            'expiryDate' => now()->addDays(30),
        ])->save();

        $bus->bookings()->create([
            'customer_id' => Customer::create([
                'prenom' => $customerFirstName,
                'nom' => 'Ndiaye',
                'phone_number' => 770000000 + random_int(1, 9999999),
            ])->id,
            'depart_id' => $depart->id,
            'point_dep_id' => $trajet->pointDeps()->firstOrFail()->id,
            'destination_id' => $trajet->destinations()->firstOrFail()->id,
            'seat_id' => $bus->seats()->create(['seat_id' => Seat::query()->firstOrFail()->id, 'booked' => true, 'price' => $price])->id,
            'ticket_id' => $ticket->id,
            'paye' => true,
        ]);

        return $ticket->fresh();
    }

    public function test_the_page_is_restricted_to_full_access_users_and_linked_from_the_finances_menu(): void
    {
        $this->actingAs($this->createUserWithPermissions([]))
            ->get(route('back-office.tickets.index'))
            ->assertForbidden();

        $fullAccessUser = $this->createUserWithFullAccess();

        $this->actingAs($fullAccessUser)
            ->get(route('back-office.tickets.index'))
            ->assertOk()
            ->assertSee('Tickets');

        $this->actingAs($fullAccessUser)
            ->get(route('back-office.departs.index'))
            ->assertSee(route('back-office.tickets.index'), false);
    }

    public function test_each_line_shows_the_depart_bus_and_customer_full_name(): void
    {
        $soldBy = 'vendeur_'.uniqid();
        $ticket = $this->sellTicket($soldBy, 'wave', 3939, customerFirstName: 'Fatou');

        $ticketRow = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(TicketList::class)
            ->set('soldBy', $soldBy)
            ->instance()->ticketRows[0];

        $this->assertSame((string) $ticket->number, $ticketRow['number']);
        $this->assertSame($ticket->booking->depart->identifier(with_trajet_prefix: true), $ticketRow['departName']);
        $this->assertSame('Bus Ticket List', $ticketRow['busName']);
        $this->assertSame('Fatou Ndiaye', $ticketRow['customerFullName']);
        $this->assertSame(3939, $ticketRow['price']);
        $this->assertSame(3900, $ticketRow['receivedAmount']);
    }

    public function test_it_filters_by_payment_method_and_seller_in_the_database_and_totals_every_match(): void
    {
        $seller = 'vendeur_'.uniqid();
        $otherSeller = 'autre_'.uniqid();
        $depart = null;

        foreach (range(1, 27) as $ticketIndex) {
            $ticket = $this->sellTicket($seller, 'WAVE', 3939, $depart);
            $depart = $ticket->booking->depart;
        }
        $this->sellTicket($seller, 'om', 4000, $depart);
        $this->sellTicket($otherSeller, 'wave', 5000, $depart);

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(TicketList::class)
            ->set('soldBy', $seller)
            ->set('paymentMethod', 'wave');

        $this->assertSame(['ticketsCount' => 27, 'amountPaid' => 27 * 3939, 'amountReceived' => 27 * 3900], $component->instance()->totals);
        $this->assertCount(25, $component->instance()->ticketRows);

        $component->set('paymentMethod', 'om');
        $this->assertSame(['ticketsCount' => 1, 'amountPaid' => 4000, 'amountReceived' => 4000], $component->instance()->totals);

        $component->set('paymentMethod', '')->set('soldBy', $otherSeller);
        $this->assertSame(['ticketsCount' => 1, 'amountPaid' => 5000, 'amountReceived' => 4950], $component->instance()->totals);

        $component->call('resetFilters');
        $component->assertSet('soldBy', '')->assertSet('paymentMethod', '');
    }

    public function test_it_searches_a_ticket_by_number_in_the_database(): void
    {
        $soldBy = 'vendeur_'.uniqid();
        $firstTicket = $this->sellTicket($soldBy, 'cash', 3000);
        $this->sellTicket($soldBy, 'cash', 3000);

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(TicketList::class)
            ->set('ticketNumberSearch', '#'.$firstTicket->number);

        $this->assertSame([(string) $firstTicket->number], array_column($component->instance()->ticketRows, 'number'));
        $this->assertSame(1, $component->instance()->totals['ticketsCount']);
    }
}
