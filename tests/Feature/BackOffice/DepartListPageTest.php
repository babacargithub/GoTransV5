<?php

namespace Tests\Feature\BackOffice;

use App\Enums\BookingTransferType;
use App\Livewire\BackOffice\DepartList;
use App\Models\Booking;
use App\Models\BookingTransfer;
use App\Models\Bus;
use App\Models\BusSeat;
use App\Models\Customer;
use App\Models\CustomerTag;
use App\Models\Depart;
use App\Models\HeureDepart;
use App\Models\Horaire;
use App\Models\Seat;
use App\Models\Ticket;
use App\Models\Trajet;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class DepartListPageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // The dev database holds dozens of upcoming départs; keep every test's départs on one page.
        config(['app.back_office_departs_per_page' => 1000]);
    }

    private function createUpcomingDepartWithBus(): Depart
    {
        $trajet = Trajet::query()->firstOrFail();

        $depart = Depart::create([
            'name' => 'DEPART TEST '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);

        $depart->buses()->create([
            'name' => 'Bus Test Alpha',
            'nombre_place' => 57,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        return $depart->fresh();
    }

    /**
     * @return array{depart: Depart, bus: Bus, customer: Customer, ticket: Ticket}
     */
    private function createUpcomingDepartWithOnePaidSeatedPassenger(): array
    {
        $trajet = Trajet::query()
            ->has('pointDeps')
            ->has('destinations')
            ->firstOrFail();

        $pointDep = $trajet->pointDeps()->firstOrFail();
        $destination = $trajet->destinations()->firstOrFail();

        $depart = Depart::create([
            'name' => 'DEPART VENTES '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);

        $bus = $depart->buses()->create([
            'name' => 'Bus Ventes',
            'nombre_place' => 5,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        $seat = Seat::query()->orderBy('number')->firstOrFail();
        $busSeat = $bus->seats()->create([
            'seat_id' => $seat->id,
            'booked' => true,
            'price' => 3550,
        ]);

        HeureDepart::create([
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'point_dep_id' => $pointDep->id,
            'heureDepart' => '07:00:00',
            'arretBus' => 'Station principale',
        ]);

        $customer = Customer::create([
            'prenom' => 'awa fatou',
            'nom' => 'ndiaye',
            'phone_number' => 770000000 + random_int(1, 9999999),
        ]);

        $ticket = new Ticket;
        $ticket->forceFill([
            'number' => random_int(1_000_000, 9_999_999_999),
            'price' => 3550,
            'payment_method' => 'wave',
            'used' => true,
            'soldBy' => 'agence keur massar',
            'soldAt' => now(),
            'expiryDate' => now()->addDays(30),
        ])->save();

        $bus->bookings()->create([
            'customer_id' => $customer->id,
            'depart_id' => $depart->id,
            'point_dep_id' => $pointDep->id,
            'destination_id' => $destination->id,
            'seat_id' => $busSeat->id,
            'ticket_id' => $ticket->id,
            'paye' => true,
        ]);

        return [
            'depart' => $depart->fresh(),
            'bus' => $bus->fresh(),
            'customer' => $customer,
            'ticket' => $ticket,
        ];
    }

    /**
     * @return array{depart: Depart, bus: Bus, otherBus: Bus, schedules: array<int, HeureDepart>}
     */
    private function createUpcomingDepartWithBusStopSchedules(): array
    {
        $trajet = Trajet::query()
            ->has('pointDeps', '>=', 2)
            ->firstOrFail();

        [$firstPointDep, $secondPointDep] = $trajet->pointDeps()->take(2)->get()->all();

        $depart = Depart::create([
            'name' => 'DEPART RDV '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);

        $bus = $depart->buses()->create([
            'name' => 'Bus RDV Un',
            'nombre_place' => 57,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        $otherBus = $depart->buses()->create([
            'name' => 'Bus RDV Deux',
            'nombre_place' => 57,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        $schedules = [
            HeureDepart::create([
                'depart_id' => $depart->id,
                'bus_id' => $bus->id,
                'point_dep_id' => $firstPointDep->id,
                'heureDepart' => '07:00:00',
                'arretBus' => 'Devant la pharmacie',
            ]),
            HeureDepart::create([
                'depart_id' => $depart->id,
                'bus_id' => $bus->id,
                'point_dep_id' => $secondPointDep->id,
                'heureDepart' => '07:45:00',
                'arretBus' => 'Rond-point',
            ]),
        ];

        HeureDepart::create([
            'depart_id' => $depart->id,
            'bus_id' => $otherBus->id,
            'point_dep_id' => $firstPointDep->id,
            'heureDepart' => '09:00:00',
            'arretBus' => 'Station essence',
        ]);

        return [
            'depart' => $depart->fresh(),
            'bus' => $bus->fresh(),
            'otherBus' => $otherBus->fresh(),
            'schedules' => $schedules,
        ];
    }

    public function test_the_gestion_des_rendez_vous_dialog_loads_the_first_bus_schedules(): void
    {
        ['depart' => $depart, 'bus' => $bus] = $this->createUpcomingDepartWithBusStopSchedules();
        $firstPointDepName = $depart->trajet->pointDeps()->take(1)->firstOrFail()->name;

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openScheduleManagement', $depart->id)
            ->assertSet('showScheduleManagementModal', true)
            ->assertSet('scheduleManagementScope', 'bus:'.$bus->id)
            ->assertCount('scheduleManagementRows', 2)
            ->assertSet('scheduleManagementRows.0.rendezVousPoint', 'Devant la pharmacie')
            ->assertSet('scheduleManagementRows.0.rendezVousSchedule', '07:00')
            ->assertSet('scheduleManagementRows.0.isActive', true)
            ->assertSet('scheduleManagementRows.1.rendezVousPoint', 'Rond-point')
            ->assertSee($firstPointDepName)
            ->assertSee('Bus RDV Un')
            ->assertSee('Bus RDV Deux');
    }

    public function test_the_gestion_des_rendez_vous_dialog_excludes_schedules_of_disabled_point_departs(): void
    {
        ['depart' => $depart, 'schedules' => $schedules] = $this->createUpcomingDepartWithBusStopSchedules();
        $schedules[0]->pointDep->update(['disabled' => true]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openScheduleManagement', $depart->id)
            ->assertCount('scheduleManagementRows', 1)
            ->assertSet('scheduleManagementRows.0.rendezVousPoint', 'Rond-point');
    }

    public function test_switching_the_scope_loads_the_other_bus_schedules(): void
    {
        ['depart' => $depart, 'otherBus' => $otherBus] = $this->createUpcomingDepartWithBusStopSchedules();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openScheduleManagement', $depart->id)
            ->set('scheduleManagementScope', 'bus:'.$otherBus->id)
            ->assertCount('scheduleManagementRows', 1)
            ->assertSet('scheduleManagementRows.0.rendezVousPoint', 'Station essence');
    }

    public function test_saving_updates_the_rendez_vous_point_time_and_active_state(): void
    {
        ['depart' => $depart, 'schedules' => $schedules] = $this->createUpcomingDepartWithBusStopSchedules();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openScheduleManagement', $depart->id)
            ->set('scheduleManagementRows.0.rendezVousPoint', 'Nouveau point')
            ->set('scheduleManagementRows.0.rendezVousSchedule', '06:30')
            ->set('scheduleManagementRows.1.isActive', false)
            ->call('saveScheduleManagementRows')
            ->assertHasNoErrors()
            ->assertSee('Les rendez-vous ont été enregistrés.');

        $this->assertDatabaseHas('heure_departs', [
            'id' => $schedules[0]->id,
            'arretBus' => 'Nouveau point',
            'heureDepart' => '06:30:00',
            'disabled' => 0,
        ]);
        $this->assertDatabaseHas('heure_departs', [
            'id' => $schedules[1]->id,
            'disabled' => 1,
        ]);
    }

    public function test_saving_requires_a_rendez_vous_point_for_every_row(): void
    {
        ['depart' => $depart, 'schedules' => $schedules] = $this->createUpcomingDepartWithBusStopSchedules();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openScheduleManagement', $depart->id)
            ->set('scheduleManagementRows.0.rendezVousPoint', '')
            ->call('saveScheduleManagementRows')
            ->assertHasErrors('scheduleManagementRows.0.rendezVousPoint');

        $this->assertDatabaseHas('heure_departs', [
            'id' => $schedules[0]->id,
            'arretBus' => 'Devant la pharmacie',
        ]);
    }

    public function test_cancelling_a_depart_without_bookings_deletes_it_after_confirmation(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $departLabel = $depart->identifier(with_trajet_prefix: true);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('askToCancelDepart', $depart->id)
            ->assertSet('showCancelDepartModal', true)
            ->assertSee('Annuler ce départ ?')
            ->call('confirmCancelDepart')
            ->assertRedirect(route('back-office.departs.index'));

        $this->assertDatabaseMissing('departs', ['id' => $depart->id]);

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'))
            ->assertSee('Le départ '.$departLabel.' a été annulé.');
    }

    public function test_cancelling_a_depart_with_bookings_soft_cancels_it_and_hides_it_from_the_list(): void
    {
        ['depart' => $depart, 'bus' => $bus] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();
        $departLabel = $depart->identifier(with_trajet_prefix: true);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->assertSee($departLabel)
            ->call('askToCancelDepart', $depart->id)
            ->call('confirmCancelDepart')
            ->assertRedirect(route('back-office.departs.index'));

        $this->assertDatabaseHas('departs', [
            'id' => $depart->id,
            'canceled' => 1,
            'closed' => 1,
            'locked' => 1,
        ]);
        $this->assertDatabaseHas('buses', ['id' => $bus->id]);

        // The global "notCanceled" scope keeps the cancelled départ off the list.
        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'))
            ->assertSee('a été annulé')
            ->assertDontSee($bus->name);
    }

    public function test_the_cancel_depart_action_is_wired_on_the_menu(): void
    {
        $depart = $this->createUpcomingDepartWithBus();

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'))
            ->assertSee('askToCancelDepart('.$depart->id.')', false);
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->createUpcomingDepartWithBus();

        $this->get(route('back-office.departs.index'))->assertRedirect(route('login'));
    }

    public function test_it_lists_upcoming_departs_with_their_buses_and_actions(): void
    {
        $depart = $this->createUpcomingDepartWithBus();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'));

        $response->assertOk();
        $response->assertSeeLivewire(DepartList::class);
        $response->assertSee($depart->identifier(with_trajet_prefix: true));
        $response->assertSee('Bus Test Alpha');
        $response->assertSee('Ajouter un bus');
        $response->assertSee('Ventes de billets');
        $response->assertSee('Répartition des clients');
        // The two dialogs are wired to their opener actions.
        $response->assertSee('openTicketSales('.$depart->id.')', false);
        $response->assertSee('openBookingsRepartition('.$depart->id.')', false);

        // Each depart and each bus links to its dedicated pages.
        $response->assertSee(route('back-office.departs.add-bus', $depart->id), false);
        $response->assertSee(route('back-office.departs.bookings-export', $depart->id), false);
        $response->assertSee(route('back-office.buses.bookings', $depart->buses()->firstOrFail()), false);
        $response->assertSee(route('back-office.buses.bookings-export', $depart->buses()->firstOrFail()), false);
    }

    public function test_a_closed_bus_is_flagged_with_an_icon_and_not_the_word_ferme(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $depart->buses()->firstOrFail()->update(['closed' => true]);

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'));

        $response->assertOk();
        $response->assertDontSee('>Fermé<', false);
        $response->assertSee('Fermé'); // present only as the tooltip label
    }

    public function test_the_ventes_de_billets_dialog_shows_ticket_sales_grouped_by_seller(): void
    {
        ['depart' => $depart, 'ticket' => $ticket] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openTicketSales', $depart->id)
            ->assertSet('showTicketSalesModal', true)
            ->assertSee('agence keur massar')
            ->assertSee(number_format($ticket->price, 0, ',', ' ').' FCFA')
            ->call('closeTicketSales')
            ->assertSet('showTicketSalesModal', false);
    }

    public function test_the_repartition_des_clients_dialog_counts_paid_bookings_per_point_de_depart(): void
    {
        ['depart' => $depart] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();
        $pointDepName = $depart->trajet->pointDeps()->firstOrFail()->name;

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBookingsRepartition', $depart->id)
            ->assertSet('showBookingsRepartitionModal', true)
            ->assertSee($pointDepName)
            ->assertSeeText('Total');
    }

    public function test_the_bus_actions_menu_wires_the_bus_scoped_dialogs(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'));

        $response->assertOk();
        $response->assertSee('Actions du bus');
        $response->assertSee('Chiffres');
        $response->assertSee('openBusTicketSales('.$bus->id.')', false);
        $response->assertSee('openScheduleManagement('.$depart->id.', '.$bus->id.')', false);
        $response->assertSee('openBookingsRepartition('.$depart->id.', '.$bus->id.')', false);
    }

    /**
     * @return array{depart: Depart, bus: Bus, seats: Collection<int, BusSeat>}
     */
    private function createUpcomingDepartWithBusSeats(int $numberOfSeats = 4): array
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        $seats = Seat::query()->orderBy('number')->take($numberOfSeats)->get()
            ->map(fn (Seat $seat) => $bus->seats()->create([
                'seat_id' => $seat->id,
                'booked' => false,
                'price' => 3550,
            ]));

        return ['depart' => $depart->fresh(), 'bus' => $bus->fresh(), 'seats' => $seats];
    }

    public function test_the_bus_menu_merges_itineraire_and_rendez_vous_into_one_bus_scoped_item(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'));

        $response->assertOk();
        $response->assertSee('Itinéraire / rendez-vous');
        $response->assertSee('openScheduleManagement('.$depart->id.', '.$bus->id.')', false);
        // The legacy split "Itinéraire" + "Gérer les RV" is gone.
        $response->assertDontSee('Gérer les RV');
    }

    public function test_adding_all_bus_stops_creates_a_rendez_vous_row_per_point_de_depart(): void
    {
        $trajet = Trajet::query()->has('pointDeps', '>=', 2)->firstOrFail();
        $horaire = Horaire::query()->where('periode', Horaire::PERIODE_MATIN)->firstOrFail();

        $depart = Depart::create([
            'name' => 'DEPART ARRETS '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $trajet->id,
            'horaire_id' => $horaire->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
        $bus = $depart->buses()->create([
            'name' => 'Bus Arrets',
            'nombre_place' => 57,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openScheduleManagement', $depart->id, $bus->id)
            ->assertCount('scheduleManagementRows', 0)
            ->call('addAllBusStopSchedules')
            ->assertSee('Les arrêts ont été ajoutés.')
            ->assertCount('scheduleManagementRows', $trajet->pointDeps()->where('disabled', false)->count());
    }

    public function test_the_gestion_des_sieges_dialog_lists_the_bus_seats_with_their_state(): void
    {
        ['bus' => $bus, 'seats' => $seats] = $this->createUpcomingDepartWithBusSeats();
        $seats[0]->update(['booked' => true]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusSeats', $bus->id)
            ->assertSet('showBusSeatsModal', true)
            ->assertSee($bus->full_name)
            ->assertCount('busSeatRows', 4)
            ->assertSee('Réservé : 1')
            ->assertSee('Libre : 3');
    }

    public function test_the_gestion_des_sieges_bulk_action_locks_the_selected_seats(): void
    {
        ['bus' => $bus, 'seats' => $seats] = $this->createUpcomingDepartWithBusSeats();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusSeats', $bus->id)
            ->call('toggleBusSeatSelection', $seats[0]->id)
            ->call('toggleBusSeatSelection', $seats[1]->id)
            ->assertCount('selectedBusSeatIds', 2)
            ->call('performBusSeatsBulkAction', 'lock')
            ->assertCount('selectedBusSeatIds', 0)
            ->assertSee('siège(s) verrouillé(s)');

        $this->assertEquals(1, $seats[0]->fresh()->locked);
        $this->assertEquals(1, $seats[1]->fresh()->locked);
    }

    /**
     * @return array{depart: Depart, bus: Bus, seats: Collection<int, BusSeat>}
     */
    private function createBusWithSeatsUpToNumber(int $numberOfSeats): array
    {
        return $this->createUpcomingDepartWithBusSeats($numberOfSeats);
    }

    private function seatNumbersOfBus(Bus $bus): array
    {
        return $bus->seats()->join('seats', 'seats.id', '=', 'bus_seats.seat_id')
            ->orderBy('seats.number')->pluck('seats.number')->map(fn ($number) => (int) $number)->all();
    }

    public function test_adding_seats_picks_the_next_seat_numbers_and_updates_the_seat_count(): void
    {
        ['bus' => $bus] = $this->createBusWithSeatsUpToNumber(10);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusSeats', $bus->id)
            ->call('toggleBusSeatCountForm')
            ->set('busSeatCountChangeType', 'add')
            ->set('busSeatCountChangeAmount', 2)
            ->call('applyBusSeatCountChange')
            ->assertSee('Sièges ajoutés : 11, 12')
            ->assertSet('showBusSeatCountForm', false);

        $this->assertSame(range(1, 12), $this->seatNumbersOfBus($bus));
        $this->assertSame(12, $bus->fresh()->nombre_place);
    }

    public function test_removing_seats_skips_booked_seats_and_takes_the_next_free_one_below(): void
    {
        ['bus' => $bus, 'seats' => $seats] = $this->createBusWithSeatsUpToNumber(10);
        $seats[9]->update(['booked' => true]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusSeats', $bus->id)
            ->set('busSeatCountChangeType', 'remove')
            ->set('busSeatCountChangeAmount', 1)
            ->call('applyBusSeatCountChange')
            ->assertSee('Sièges retirés : 9');

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 10], $this->seatNumbersOfBus($bus));
        $this->assertSame(9, $bus->fresh()->nombre_place);
    }

    public function test_removing_more_seats_than_are_free_is_refused_and_changes_nothing(): void
    {
        ['bus' => $bus, 'seats' => $seats] = $this->createBusWithSeatsUpToNumber(3);
        $seats[1]->update(['booked' => true]);
        $seats[2]->update(['booked' => true]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusSeats', $bus->id)
            ->call('toggleBusSeatCountForm')
            ->set('busSeatCountChangeType', 'remove')
            ->set('busSeatCountChangeAmount', 2)
            ->call('applyBusSeatCountChange')
            ->assertSee('Seulement 1 siège(s) libre(s)');

        $this->assertSame([1, 2, 3], $this->seatNumbersOfBus($bus));
        $this->assertSame(57, $bus->fresh()->nombre_place);
    }

    public function test_adding_seats_reopens_a_closed_bus_that_has_room_again(): void
    {
        ['bus' => $bus] = $this->createBusWithSeatsUpToNumber(3);
        $bus->close()->save();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusSeats', $bus->id)
            ->set('busSeatCountChangeAmount', 1)
            ->call('applyBusSeatCountChange')
            ->assertSee('Le bus a été rouvert.');

        $this->assertFalse($bus->fresh()->closed);
    }

    public function test_the_manager_is_alerted_when_a_seat_change_leaves_one_ticket_to_sell(): void
    {
        ['bus' => $bus] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();
        Seat::query()->orderBy('number')->skip(1)->take(2)->get()->each(fn (Seat $seat) => $bus->seats()->create([
            'seat_id' => $seat->id,
            'booked' => false,
            'price' => 3550,
        ]));

        $notificationService = $this->mock(NotificationService::class);
        $notificationService->shouldReceive('notifyOneSeatLeft')->once();

        // 1 ticket sold on 3 seats; removing one free seat leaves 2 seats, so 1 ticket to sell.
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusSeats', $bus->id)
            ->set('busSeatCountChangeType', 'remove')
            ->set('busSeatCountChangeAmount', 1)
            ->call('applyBusSeatCountChange');

        $this->assertSame(2, $bus->fresh()->nombre_place);
    }

    public function test_changing_seats_requires_the_edit_bus_permission(): void
    {
        ['bus' => $bus] = $this->createBusWithSeatsUpToNumber(3);

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(DepartList::class)
            ->call('openBusSeats', $bus->id)
            ->call('toggleBusSeatCountForm')
            ->set('busSeatCountChangeAmount', 1)
            ->call('applyBusSeatCountChange')
            ->assertSee('autorisation');

        $this->assertSame([1, 2, 3], $this->seatNumbersOfBus($bus));
    }

    public function test_the_gestion_des_sieges_action_is_wired_on_the_bus_menu(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'))
            ->assertSee('openBusSeats('.$bus->id.')', false)
            ->assertSee('Sièges du bus');
    }

    public function test_transferring_paid_bookings_moves_them_to_the_target_bus(): void
    {
        ['depart' => $depart, 'bus' => $sourceBus] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();
        $transferredBooking = $sourceBus->bookings()->firstOrFail();
        $sourceSeatNumber = $transferredBooking->seat_number;
        $actingUser = $this->createUserWithFullAccess();

        $targetBus = $depart->buses()->create([
            'name' => 'Bus Cible',
            'nombre_place' => 5,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);
        Seat::query()->orderBy('number')->take(3)->get()->each(fn (Seat $seat) => $targetBus->seats()->create([
            'seat_id' => $seat->id,
            'booked' => false,
            'price' => 3550,
        ]));

        Livewire::actingAs($actingUser)
            ->test(DepartList::class)
            ->call('openBusBookingsTransfer', $sourceBus->id)
            ->assertSet('showBusTransferModal', true)
            ->set('transferTargetBusId', $targetBus->id)
            ->set('transferType', 2)
            ->set('transferCount', -1)
            ->call('confirmBusBookingsTransfer')
            ->assertHasNoErrors()
            ->assertSet('showBusTransferModal', false)
            ->assertSee('Les réservations ont été transférées.');

        $this->assertSame(0, $sourceBus->bookings()->count());
        $this->assertSame(1, $targetBus->bookings()->count());

        $transferLog = BookingTransfer::where('booking_id', $transferredBooking->id)->firstOrFail();
        $this->assertSame($sourceBus->id, $transferLog->source_bus_id);
        $this->assertSame($targetBus->id, $transferLog->target_bus_id);
        $this->assertSame((string) $sourceSeatNumber, $transferLog->source_seat_number);
        $this->assertNotNull($transferLog->target_seat_number);
        $this->assertSame(BookingTransferType::Bulk, $transferLog->transfer_type);
        $this->assertSame($actingUser->id, $transferLog->user_id);
        $this->assertNotNull($transferLog->transferred_at);
    }

    public function test_transfer_is_refused_when_the_target_bus_lacks_seats(): void
    {
        ['depart' => $depart, 'bus' => $sourceBus] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        $targetBus = $depart->buses()->create([
            'name' => 'Bus Plein',
            'nombre_place' => 5,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusBookingsTransfer', $sourceBus->id)
            ->set('transferTargetBusId', $targetBus->id)
            ->set('transferType', 2)
            ->set('transferCount', -1)
            ->call('confirmBusBookingsTransfer')
            ->assertSet('busTransferErrorMessage', "Il n'y a pas assez de places dans le bus cible");

        $this->assertSame(1, $sourceBus->bookings()->count());
        $this->assertSame(0, BookingTransfer::count());
    }

    public function test_the_transfer_action_is_wired_on_the_bus_menu(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'))
            ->assertSee('openBusBookingsTransfer('.$bus->id.')', false)
            ->assertSee('Transférer les réservations');
    }

    public function test_deleting_a_bus_without_bookings_removes_it_after_confirmation(): void
    {
        ['depart' => $depart, 'seats' => $seats] = $this->createUpcomingDepartWithBusSeats();
        $bus = $depart->buses()->firstOrFail();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('askToDeleteBus', $bus->id)
            ->assertSet('showDeleteBusModal', true)
            ->assertSee('Supprimer ce bus ?')
            ->call('confirmDeleteBus')
            ->assertSee('a été supprimé');

        $this->assertDatabaseMissing('buses', ['id' => $bus->id]);
        $this->assertDatabaseMissing('bus_seats', ['id' => $seats[0]->id]);
    }

    public function test_deleting_a_bus_with_bookings_is_refused_with_the_legacy_message(): void
    {
        ['bus' => $bus] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('askToDeleteBus', $bus->id)
            ->call('confirmDeleteBus')
            ->assertSee('transférer');

        $this->assertDatabaseHas('buses', ['id' => $bus->id]);
    }

    public function test_the_delete_bus_action_is_wired_on_the_bus_menu(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'))
            ->assertSee('askToDeleteBus('.$bus->id.')', false)
            ->assertSee('Supprimer le bus');
    }

    public function test_the_cloturer_reouvrir_switch_toggles_the_bus_closed_state(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();
        $this->assertFalse((bool) $bus->closed);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('toggleBusClosed', $bus->id)
            ->assertSee('ont été clôturées');

        $this->assertTrue((bool) $bus->fresh()->closed);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('toggleBusClosed', $bus->id)
            ->assertSee('ont été réouvertes');

        $this->assertFalse((bool) $bus->fresh()->closed);
    }

    public function test_the_cloturer_reouvrir_action_is_wired_on_the_bus_menu(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'))
            ->assertSee('toggleBusClosed('.$bus->id.')', false)
            ->assertSee('Clôturer les réservations');
    }

    public function test_the_chiffres_dialog_shows_bus_ticket_sales_grouped_by_seller(): void
    {
        ['bus' => $bus, 'ticket' => $ticket] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBusTicketSales', $bus->id)
            ->assertSet('showTicketSalesModal', true)
            ->assertSet('ticketSalesBusId', $bus->id)
            ->assertSee($bus->full_name)
            ->assertSee('agence keur massar')
            ->assertSee(number_format($ticket->price, 0, ',', ' ').' FCFA')
            ->call('closeTicketSales')
            ->assertSet('showTicketSalesModal', false)
            ->assertSet('ticketSalesBusId', null);
    }

    public function test_the_ventes_de_billets_dialog_and_the_bus_chiffres_dialog_share_the_same_modal(): void
    {
        ['depart' => $depart, 'bus' => $bus, 'ticket' => $ticket] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        // Départ scope: DepartController@ticketSales, no bus id.
        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openTicketSales', $depart->id)
            ->assertSet('ticketSalesBusId', null)
            ->assertSee($depart->identifier(with_trajet_prefix: true))
            ->assertSee(number_format($ticket->price, 0, ',', ' ').' FCFA');

        // Same modal, now bus scope: BusController@busTicketSales.
        $component->call('openBusTicketSales', $bus->id)
            ->assertSet('showTicketSalesModal', true)
            ->assertSet('ticketSalesBusId', $bus->id)
            ->assertSee($bus->full_name);
    }

    public function test_the_repartition_dialog_can_be_scoped_to_a_single_bus(): void
    {
        ['depart' => $depart, 'bus' => $bus] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();
        $pointDepName = $depart->trajet->pointDeps()->firstOrFail()->name;

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openBookingsRepartition', $depart->id, $bus->id)
            ->assertSet('bookingsRepartitionBusId', $bus->id)
            ->assertSee($bus->name)
            ->assertSee($pointDepName);

        // The répartition rows carry a running cumulative count.
        $rows = $component->get('bookingsRepartitionRows');
        $this->assertSame(1, $rows[0]['bookingsCount']);
        $this->assertSame(1, $rows[0]['cumulativeCount']);

        // Scoping to the other (empty) bus yields no rows.
        $otherBus = $depart->buses()->create([
            'name' => 'Bus Vide',
            'nombre_place' => 5,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);
        $component->call('openBookingsRepartition', $depart->id, $otherBus->id)
            ->assertCount('bookingsRepartitionRows', 0);
    }

    public function test_the_format_de_contact_dialog_lists_the_customers_phone_number_for_the_depart(): void
    {
        ['depart' => $depart, 'customer' => $customer] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openContactExport', $depart->id)
            ->assertSet('showContactExportModal', true);

        $phoneSuffix = substr((string) $customer->phone_number, -9);
        $this->assertSame([$phoneSuffix], $component->get('contactExportPhoneNumbers'));
        $component->assertSee($phoneSuffix);
    }

    public function test_the_format_de_contact_dialog_can_be_scoped_to_a_single_bus(): void
    {
        ['depart' => $depart, 'bus' => $bus, 'customer' => $customer] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openContactExport', $depart->id, $bus->id)
            ->assertSet('contactExportBusId', $bus->id);

        $this->assertSame([substr((string) $customer->phone_number, -9)], $component->get('contactExportPhoneNumbers'));

        // Scoping to another (empty) bus of the same départ yields no numbers.
        $otherBus = $depart->buses()->create([
            'name' => 'Bus Vide',
            'nombre_place' => 5,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        $component->call('openContactExport', $depart->id, $otherBus->id)
            ->assertCount('contactExportPhoneNumbers', 0);
    }

    public function test_unchecking_a_point_de_depart_narrows_the_numbers_to_the_remaining_ones(): void
    {
        $trajet = Trajet::query()->has('pointDeps', '>=', 2)->has('destinations')->firstOrFail();
        [$firstPointDep, $secondPointDep] = $trajet->pointDeps()->take(2)->get()->all();
        $destination = $trajet->destinations()->firstOrFail();

        $depart = Depart::create([
            'name' => 'DEPART CONTACTS '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);

        $bus = $depart->buses()->create([
            'name' => 'Bus Contacts',
            'nombre_place' => 57,
            'ticket_price' => 3550,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        $firstCustomer = Customer::create(['prenom' => 'premier', 'nom' => 'client', 'phone_number' => 770000001]);
        $secondCustomer = Customer::create(['prenom' => 'second', 'nom' => 'client', 'phone_number' => 770000002]);

        Booking::create([
            'customer_id' => $firstCustomer->id,
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'point_dep_id' => $firstPointDep->id,
            'destination_id' => $destination->id,
            'paye' => false,
        ]);
        Booking::create([
            'customer_id' => $secondCustomer->id,
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'point_dep_id' => $secondPointDep->id,
            'destination_id' => $destination->id,
            'paye' => false,
        ]);

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openContactExport', $depart->id)
            ->assertCount('contactExportSelectedPointDepIds', 2);

        $this->assertEqualsCanonicalizing(['770000001', '770000002'], $component->get('contactExportPhoneNumbers'));

        $component->set('contactExportSelectedPointDepIds', [$firstPointDep->id])
            ->assertSet('contactExportPhoneNumbers', ['770000001']);
    }

    public function test_the_depart_and_bus_menus_wire_the_format_de_contact_action(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'));

        $response->assertOk();
        $response->assertSee('Format de contact');
        $response->assertSee('openContactExport('.$depart->id.')', false);
        $response->assertSee('openContactExport('.$depart->id.', '.$bus->id.')', false);
    }

    public function test_the_schedule_management_dialog_opens_on_the_given_bus_scope(): void
    {
        ['depart' => $depart, 'otherBus' => $otherBus] = $this->createUpcomingDepartWithBusStopSchedules();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openScheduleManagement', $depart->id, $otherBus->id)
            ->assertSet('scheduleManagementScope', 'bus:'.$otherBus->id)
            ->assertCount('scheduleManagementRows', 1)
            ->assertSet('scheduleManagementRows.0.rendezVousPoint', 'Station essence');
    }

    public function test_the_depart_export_renders_a_printable_bookings_document(): void
    {
        ['depart' => $depart, 'customer' => $customer] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.bookings-export', $depart->id));

        $response->assertOk();
        $response->assertSee('Réservations — '.$depart->identifier(with_trajet_prefix: true));
        $response->assertSee('Départ : '.$depart->identifier(with_trajet_prefix: true));
        $response->assertSee('Siège');
        $response->assertSee('Payé par');
        // Name is normalised: capitalised first names, UPPERCASE last name.
        $response->assertSee('Awa Fatou NDIAYE');
        $response->assertSee((string) $customer->phone_number);
        $response->assertSee('wave');
    }

    public function test_the_depart_export_shows_the_customer_tags_next_to_the_name(): void
    {
        ['depart' => $depart, 'customer' => $customer] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();
        $customer->tags()->attach(CustomerTag::factory()->create(['name' => 'Fidèle test', 'color' => '#123456']));

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.bookings-export', $depart->id))
            ->assertOk()
            ->assertSee('Fidèle test')
            ->assertSee('background-color: #123456', false);
    }

    public function test_the_depart_export_shows_the_booking_note(): void
    {
        ['depart' => $depart, 'customer' => $customer] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();
        $customer->bookings()->update(['agent_note' => 'Rappeler avant le départ']);

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.bookings-export', $depart->id))
            ->assertOk()
            ->assertSee('Rappeler avant le départ');
    }

    public function test_the_depart_export_filters_to_paid_bookings_only(): void
    {
        ['depart' => $depart, 'bus' => $bus] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        $unpaidCustomer = Customer::create([
            'prenom' => 'moussa',
            'nom' => 'sarr',
            'phone_number' => 780000000 + random_int(1, 9999999),
        ]);
        $unpaidBusSeat = $bus->seats()->create([
            'seat_id' => Seat::query()->orderBy('number')->skip(1)->firstOrFail()->id,
            'booked' => true,
            'price' => 3550,
        ]);
        $bus->bookings()->create([
            'customer_id' => $unpaidCustomer->id,
            'depart_id' => $depart->id,
            'point_dep_id' => $depart->trajet->pointDeps()->firstOrFail()->id,
            'destination_id' => $depart->trajet->destinations()->firstOrFail()->id,
            'seat_id' => $unpaidBusSeat->id,
            'paye' => false,
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('back-office.departs.bookings-export', ['depart' => $depart->id, 'paye' => 1, 'format' => 'pdf']))
            ->assertOk()
            ->assertSee('Filtre : réservations payées')
            ->assertSee('Awa Fatou NDIAYE')
            ->assertDontSee('Moussa SARR');

        $this->actingAs($user)
            ->get(route('back-office.departs.bookings-export', ['depart' => $depart->id, 'paye' => 0, 'format' => 'pdf']))
            ->assertOk()
            ->assertSee('Filtre : réservations non payées')
            ->assertSee('Moussa SARR')
            ->assertDontSee('Awa Fatou NDIAYE');
    }

    public function test_the_bus_export_can_be_downloaded_as_a_text_file(): void
    {
        ['bus' => $bus, 'customer' => $customer] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.buses.bookings-export', ['bus' => $bus->id, 'paye' => 1, 'format' => 'text']));

        $response->assertOk();
        $response->assertHeader('content-type', 'text/plain; charset=UTF-8');
        $this->assertStringContainsString('.txt', $response->headers->get('content-disposition'));
        $textContent = $response->streamedContent();
        $this->assertStringContainsString((string) $customer->phone_number, $textContent);
        $this->assertStringContainsString('https://globeone.site/payer/', $textContent);
    }

    public function test_the_bus_menu_exposes_the_four_filtered_export_links(): void
    {
        $this->createUpcomingDepartWithBus();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'));

        $response->assertOk();
        $response->assertSee('paye=1&amp;format=pdf', false);
        $response->assertSee('paye=0&amp;format=pdf', false);
        $response->assertSee('paye=1&amp;format=text', false);
        $response->assertSee('paye=0&amp;format=text', false);
        $response->assertSee('Payés (PDF)');
        $response->assertSee('Non payés (texte)');
    }

    public function test_the_bus_export_header_mentions_both_the_depart_and_the_bus(): void
    {
        ['bus' => $bus] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.buses.bookings-export', $bus->id));

        $response->assertOk();
        $response->assertSee('Réservations — '.$bus->name);
        $response->assertSee('Bus : '.$bus->name);
        $response->assertSee('Départ : '.$bus->depart->identifier(with_trajet_prefix: true));
        $response->assertSee('Awa Fatou NDIAYE');
    }

    public function test_the_shared_controller_still_returns_json_for_the_legacy_api(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $bus = $depart->buses()->firstOrFail();

        Sanctum::actingAs($this->createUserWithFullAccess());

        $response = $this->getJson('/api/departs');

        $response->assertOk();

        $departRow = collect($response->json('data'))->firstWhere('id', $depart->id);

        $this->assertNotNull($departRow, 'The created depart is missing from the JSON payload.');
        $this->assertSame($depart->identifier(with_trajet_prefix: true), $departRow['name']);
        $this->assertSame($bus->id, $departRow['buses'][0]['id']);
        $this->assertArrayHasKey('numberOfBookings', $departRow['buses'][0]);
    }

    public function test_the_header_navigation_shows_the_finances_departs_and_admin_menus(): void
    {
        $this->createUpcomingDepartWithBus();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'));

        $response->assertOk();
        $response->assertSee('data-flux-navbar', false);

        foreach (['Finances', 'Caisses', 'Paiements OM', 'Paiements Wave'] as $financesMenuLabel) {
            $response->assertSee($financesMenuLabel);
        }

        foreach (['Départs', 'Liste des départs', 'Nouveau départ', 'Points de départ', 'Itinéraires', 'Horaires'] as $departsMenuLabel) {
            $response->assertSee($departsMenuLabel);
        }

        foreach (['Admin', 'Employés', 'Trajets', 'Véhicule', 'Paramètres'] as $adminMenuLabel) {
            $response->assertSee($adminMenuLabel);
        }
    }

    public function test_the_layout_keeps_a_visible_sidebar_for_the_upcoming_departs_stats(): void
    {
        $this->createUpcomingDepartWithBus();

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.index'));

        $response->assertOk();
        $response->assertSee('data-flux-sidebar', false);
        $response->assertSee('Statistiques des départs');
    }

    public function test_the_list_is_paginated_soonest_first_with_the_configured_page_size(): void
    {
        config(['app.back_office_departs_per_page' => 2]);
        $farFutureDepart = $this->createUpcomingDepartWithBus();
        $farFutureDepart->update(['date' => now()->addYears(10)]);
        $this->createUpcomingDepartWithBus();
        $this->createUpcomingDepartWithBus();

        $component = Livewire::actingAs($this->createUserWithFullAccess())->test(DepartList::class);
        $firstPage = $component->instance()->departsPage;
        $firstPageDates = collect($firstPage->items())->map(fn (Depart $depart): string => $depart->date->format('Y-m-d H:i:s'));

        $this->assertCount(2, $firstPage->items());
        $this->assertTrue($firstPage->hasPages());
        $this->assertSame($firstPageDates->sort()->values()->all(), $firstPageDates->values()->all());
        $component->assertDontSee($farFutureDepart->identifier(with_trajet_prefix: true));

        $component->call('gotoPage', $firstPage->lastPage())
            ->assertSee($farFutureDepart->identifier(with_trajet_prefix: true));
    }

    private function createDepartOfTrajet(Trajet $trajet, string $name, Carbon $date): Depart
    {
        return Depart::create([
            'name' => $name,
            'date' => $date,
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
    }

    public function test_the_trajet_filter_only_offers_trajets_that_have_departs_and_narrows_the_list(): void
    {
        config(['app.back_office_departs_per_page' => 1000]);
        $trajetWithDeparts = Trajet::create(['name' => 'Trajet Avec Departs '.uniqid(), 'departure_city' => 'A', 'arrival_city' => 'B']);
        $trajetWithoutDeparts = Trajet::create(['name' => 'Trajet Sans Departs '.uniqid(), 'departure_city' => 'A', 'arrival_city' => 'C']);
        $otherTrajet = Trajet::create(['name' => 'Trajet Autre '.uniqid(), 'departure_city' => 'A', 'arrival_city' => 'D']);
        $keptDepart = $this->createDepartOfTrajet($trajetWithDeparts, 'DEPART GARDE '.uniqid(), now()->addDays(2));
        $hiddenDepart = $this->createDepartOfTrajet($otherTrajet, 'DEPART MASQUE '.uniqid(), now()->addDays(2));

        $component = Livewire::actingAs($this->createUserWithFullAccess())->test(DepartList::class);

        $offeredTrajetIds = collect($component->instance()->trajetFilterOptions)->pluck('id');
        $this->assertTrue($offeredTrajetIds->contains($trajetWithDeparts->id));
        $this->assertFalse($offeredTrajetIds->contains($trajetWithoutDeparts->id));

        $component->set('trajetFilter', (string) $trajetWithDeparts->id)
            ->assertSee($keptDepart->name)
            ->assertDontSee($hiddenDepart->name);

        $component->set('trajetFilter', '')
            ->assertSee($keptDepart->name)
            ->assertSee($hiddenDepart->name);
    }

    public function test_the_past_filter_lists_past_departs_latest_first_and_drops_upcoming_ones(): void
    {
        config(['app.back_office_departs_per_page' => 1000]);
        $trajet = Trajet::create(['name' => 'Trajet Passe '.uniqid(), 'departure_city' => 'A', 'arrival_city' => 'B']);
        $upcomingDepart = $this->createDepartOfTrajet($trajet, 'DEPART FUTUR '.uniqid(), now()->addDays(2));
        $olderPastDepart = $this->createDepartOfTrajet($trajet, 'DEPART ANCIEN '.uniqid(), now()->subDays(20));
        $recentPastDepart = $this->createDepartOfTrajet($trajet, 'DEPART RECENT '.uniqid(), now()->subDays(2));

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->set('trajetFilter', (string) $trajet->id);
        $component->assertSee($upcomingDepart->name)->assertDontSee($recentPastDepart->name);

        $component->set('showPastDeparts', true)
            ->assertSee('Départs passés')
            ->assertSee($recentPastDepart->name)
            ->assertDontSee($upcomingDepart->name);

        $pastDepartNames = collect($component->instance()->departsPage->items())->pluck('name');
        $this->assertLessThan(
            $pastDepartNames->search($olderPastDepart->name),
            $pastDepartNames->search($recentPastDepart->name),
        );
    }

    public function test_switching_to_past_departs_clears_a_trajet_filter_that_has_no_past_departs(): void
    {
        $trajetWithOnlyUpcomingDeparts = Trajet::create(['name' => 'Trajet Futur '.uniqid(), 'departure_city' => 'A', 'arrival_city' => 'B']);
        $this->createDepartOfTrajet($trajetWithOnlyUpcomingDeparts, 'DEPART FUTUR '.uniqid(), now()->addDays(2));

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->set('trajetFilter', (string) $trajetWithOnlyUpcomingDeparts->id)
            ->set('showPastDeparts', true)
            ->assertSet('trajetFilter', '');
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_buses(): void
    {
        $depart = $this->createUpcomingDepartWithBus();
        $user = $this->createUserWithFullAccess();
        $countQueriesToRenderTheList = function () use ($user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($user)->test(DepartList::class);

            return count(DB::getQueryLog());
        };

        // Warm-up render: the first one lazily loads the user's permissions, a one-off cost unrelated to the bus count.
        $countQueriesToRenderTheList();
        $queriesWithOneBus = $countQueriesToRenderTheList();
        foreach (range(1, 5) as $extraBusNumber) {
            $depart->buses()->create([
                'name' => 'Bus Extra '.$extraBusNumber,
                'nombre_place' => 57,
                'ticket_price' => 3550,
                'gp_ticket_price' => 6000,
                'closed' => false,
            ]);
        }

        $this->assertSame($queriesWithOneBus, $countQueriesToRenderTheList());
    }

    public function test_the_legacy_json_list_reports_each_buss_booking_figures_ignoring_cancelled_bookings(): void
    {
        ['depart' => $depart, 'bus' => $bus, 'customer' => $customer] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();
        $paidSeatedBooking = $bus->bookings()->firstOrFail();
        $freeSeat = $bus->seats()->create([
            'seat_id' => Seat::query()->orderBy('number')->skip(1)->firstOrFail()->id,
            'booked' => false,
            'price' => 3550,
        ]);
        $bookingAttributes = [
            'customer_id' => $customer->id,
            'depart_id' => $depart->id,
            'point_dep_id' => $paidSeatedBooking->point_dep_id,
            'destination_id' => $paidSeatedBooking->destination_id,
            'paye' => false,
        ];
        $bus->bookings()->create($bookingAttributes);
        $cancelledBookingOnTheFreeSeat = $bus->bookings()->create($bookingAttributes + ['seat_id' => $freeSeat->id]);
        $cancelledBookingOnTheFreeSeat->delete();

        Sanctum::actingAs($this->createUserWithFullAccess());
        $departRow = collect($this->getJson('/api/departs')->assertOk()->json('data'))->firstWhere('id', $depart->id);
        $busRow = collect($departRow['buses'])->firstWhere('id', $bus->id);

        $this->assertSame(2, $busRow['numberOfBookings']);
        $this->assertSame(1, $busRow['numberOfBookedSeats']);
        $this->assertSame(1, $busRow['numberOfTicketSold']);
        $this->assertSame(1, $busRow['seatLeft']);
        $this->assertFalse($busRow['full']);
    }

    public function test_the_legacy_json_export_endpoint_is_unchanged(): void
    {
        ['depart' => $depart] = $this->createUpcomingDepartWithOnePaidSeatedPassenger();

        Sanctum::actingAs($this->createUserWithFullAccess());

        $this->getJson("/api/departs/{$depart->id}/bookings_for_export")
            ->assertOk()
            ->assertJsonStructure([['id', 'seatNumber', 'client', 'phoneNumber', 'pointDep', 'ticketSoldBy']]);
    }
}
