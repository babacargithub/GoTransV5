<?php

namespace Tests\Feature\BackOffice;

use App\Enums\IncidentFollowUpStatus;
use App\Enums\IncidentScope;
use App\Enums\IncidentStatus;
use App\Enums\PermissionName;
use App\Jobs\SendIncidentCustomerSmsJob;
use App\Livewire\BackOffice\BusBookings;
use App\Livewire\BackOffice\IncidentList;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Customer;
use App\Models\CustomerDiscount;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\HeureDepart;
use App\Models\Incident;
use App\Models\IncidentCustomer;
use App\Models\IncidentType;
use App\Models\PointDep;
use App\Models\Trajet;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use ReflectionClass;
use Tests\TestCase;

class IncidentListPageTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * A départ with two buses: bus 7 carries two passengers, the other bus one.
     *
     * @return array{depart: Depart, busSeven: Bus, otherBus: Bus, bookingsOfBusSeven: array<int, Booking>, bookingOfOtherBus: Booking}
     */
    private function createDepartWithTwoBuses(): array
    {
        $trajet = Trajet::create(['name' => 'Trajet Incident '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $pointDep = PointDep::create([
            'name' => 'Gare '.uniqid(),
            'trajet_id' => $trajet->id,
            'disabled' => false,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
        ]);
        $destination = Destination::create(['name' => 'Centre', 'trajet_id' => $trajet->id]);

        $depart = Depart::create([
            'name' => 'DEPART INCIDENT '.uniqid(),
            'date' => now()->addDay(),
            'trajet_id' => $trajet->id,
            'closed' => false, 'locked' => false, 'canceled' => false,
        ]);
        $busSeven = $depart->buses()->create(['name' => 'Bus Nº7', 'nombre_place' => 50, 'ticket_price' => 3900, 'gp_ticket_price' => 6000, 'closed' => false]);
        $otherBus = $depart->buses()->create(['name' => 'Bus Nº8', 'nombre_place' => 50, 'ticket_price' => 3900, 'gp_ticket_price' => 6000, 'closed' => false]);

        foreach ([$busSeven, $otherBus] as $bus) {
            HeureDepart::create([
                'depart_id' => $depart->id,
                'bus_id' => $bus->id,
                'point_dep_id' => $pointDep->id,
                'heureDepart' => '07:00:00',
                'arretBus' => 'Station principale',
            ]);
        }

        $bookBus = function (Bus $bus, string $firstName) use ($depart, $pointDep, $destination): Booking {
            $customer = Customer::create(['prenom' => $firstName, 'nom' => 'Testeur', 'phone_number' => 770000000 + random_int(1, 8999999)]);

            return $bus->bookings()->create([
                'customer_id' => $customer->id,
                'depart_id' => $depart->id,
                'point_dep_id' => $pointDep->id,
                'destination_id' => $destination->id,
                'paye' => false,
            ]);
        };

        return [
            'depart' => $depart,
            'busSeven' => $busSeven,
            'otherBus' => $otherBus,
            'bookingsOfBusSeven' => [$bookBus($busSeven, 'Awa'), $bookBus($busSeven, 'Modou')],
            'bookingOfOtherBus' => $bookBus($otherBus, 'Fatou'),
        ];
    }

    private function managerUser()
    {
        return $this->createUserWithPermissions([PermissionName::ManageIncidents->value]);
    }

    public function test_the_page_is_reserved_to_users_allowed_to_manage_incidents(): void
    {
        $this->get(route('back-office.incidents.index'))->assertRedirect(route('login'));

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(IncidentList::class)
            ->assertForbidden();

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->assertOk()
            ->assertSee('Rapporter un incident');
    }

    public function test_the_starting_incident_types_exist(): void
    {
        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->assertSee('Voyage annulé')
            ->assertSee('Retard du bus');
    }

    public function test_an_incident_is_reported_for_the_ticked_passengers_of_a_depart_and_bus(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incidentType = IncidentType::query()->where('name', 'Retard du bus')->firstOrFail();

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openReportModal')
            ->set('reportTitle', 'Bus Nº7 retardé de 8h')
            ->set('reportTypeId', $incidentType->id)
            ->set('reportDepartId', $depart->id)
            ->set('reportBusId', $busSeven->id)
            ->set('reportBookingIds', collect($bookings)->pluck('id')->all())
            ->call('saveIncident')
            ->assertHasNoErrors()
            ->assertSet('showReportModal', false)
            ->assertSee('Bus Nº7 retardé de 8h');

        $incident = Incident::query()->where('title', 'Bus Nº7 retardé de 8h')->firstOrFail();
        $this->assertSame($depart->id, $incident->depart_id);
        $this->assertSame($busSeven->id, $incident->bus_id);
        $this->assertSame(IncidentStatus::Open, $incident->status);
        $this->assertSame(2, $incident->incidentCustomers()->count());
        $this->assertSame(2, $incident->incidentCustomers()->where('follow_up_status', IncidentFollowUpStatus::OngoingHandling)->count());
    }

    public function test_an_incident_needs_at_least_one_affected_customer(): void
    {
        ['depart' => $depart] = $this->createDepartWithTwoBuses();

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openReportModal')
            ->set('reportTitle', 'Panne')
            ->set('reportTypeId', IncidentType::query()->firstOrFail()->id)
            ->set('reportDepartId', $depart->id)
            ->call('saveIncident')
            ->assertHasErrors(['reportBookingIds']);

        $this->assertSame(0, Incident::query()->where('title', 'Panne')->count());
    }

    public function test_choosing_a_bus_narrows_the_passengers_offered_and_drops_the_ticks_of_other_buses(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'bookingsOfBusSeven' => $bookings, 'bookingOfOtherBus' => $bookingOfOtherBus] = $this->createDepartWithTwoBuses();

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openReportModal')
            ->set('reportDepartId', $depart->id)
            ->assertSee('Fatou')
            ->set('reportBookingIds', [$bookings[0]->id, $bookingOfOtherBus->id])
            ->set('reportBusId', $busSeven->id)
            ->assertDontSee('Fatou')
            ->assertSet('reportBookingIds', [$bookings[0]->id]);
    }

    public function test_the_form_is_prefilled_from_the_bookings_ticked_on_the_bus_page(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'bookingsOfBusSeven' => $bookings, 'bookingOfOtherBus' => $bookingOfOtherBus] = $this->createDepartWithTwoBuses();

        Livewire::actingAs($this->managerUser())
            ->withQueryParams([
                'depart' => $depart->id,
                'bus' => $busSeven->id,
                'bookings' => $bookings[1]->id.','.$bookingOfOtherBus->id,
            ])
            ->test(IncidentList::class)
            ->assertSet('showReportModal', true)
            ->assertSet('reportDepartId', $depart->id)
            ->assertSet('reportBusId', $busSeven->id)
            ->assertSet('reportBookingIds', [$bookings[1]->id]);
    }

    public function test_a_long_description_is_truncated_in_the_list_and_shown_in_full_in_a_dialog(): void
    {
        ['depart' => $depart] = $this->createDepartWithTwoBuses();
        $longDescription = str_repeat('Le bus est tombé en panne près de Thiès. ', 6).'FIN-DE-LA-DESCRIPTION';
        $longIncident = Incident::factory()->create(['depart_id' => $depart->id, 'description' => $longDescription]);
        $shortIncident = Incident::factory()->create(['depart_id' => $depart->id, 'description' => 'Courte description']);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->assertSee('Courte description')
            ->assertDontSee('FIN-DE-LA-DESCRIPTION')
            ->assertSee('Voir plus')
            ->call('openDescriptionModal', $longIncident->id)
            ->assertSet('showDescriptionModal', true)
            ->assertSee('FIN-DE-LA-DESCRIPTION')
            ->call('closeDescriptionModal')
            ->assertSet('showDescriptionModal', false);

        $this->assertNotNull($shortIncident);
    }

    public function test_an_incident_can_be_edited_and_its_affected_customers_resynced(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'bus_id' => $busSeven->id, 'title' => 'Ancien titre']);
        $keptCustomer = IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $bookings[0]->customer_id,
            'booking_id' => $bookings[0]->id,
            'notes' => 'À conserver',
        ]);
        $removedCustomer = IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $bookings[1]->customer_id,
            'booking_id' => $bookings[1]->id,
        ]);
        $newType = IncidentType::query()->where('name', 'Accident')->firstOrFail();

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openEditModal', $incident->id)
            ->assertSet('editingIncidentId', $incident->id)
            ->assertSet('reportTitle', 'Ancien titre')
            ->assertSet('reportBookingIds', [$bookings[0]->id, $bookings[1]->id])
            ->set('reportTitle', 'Nouveau titre')
            ->set('reportTypeId', $newType->id)
            ->set('reportBookingIds', [$bookings[0]->id])
            ->call('saveIncident')
            ->assertHasNoErrors()
            ->assertSet('showReportModal', false)
            ->assertSee('Nouveau titre');

        $incident->refresh();
        $this->assertSame('Nouveau titre', $incident->title);
        $this->assertSame($newType->id, $incident->incident_type_id);
        $this->assertNotNull($keptCustomer->fresh());
        $this->assertSame('À conserver', $keptCustomer->fresh()->notes);
        $this->assertNull($removedCustomer->fresh());
    }

    public function test_an_edited_incident_keeps_at_least_one_customer_and_cannot_move_to_another_depart(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'bus_id' => $busSeven->id]);
        IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $bookings[0]->customer_id,
            'booking_id' => $bookings[0]->id,
        ]);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openEditModal', $incident->id)
            ->set('reportBookingIds', [])
            ->call('saveIncident')
            ->assertHasErrors(['reportBookingIds']);

        $this->assertSame(1, $incident->incidentCustomers()->count());
        $this->assertSame($depart->id, $incident->fresh()->depart_id);
    }

    public function test_an_incident_is_deleted_with_its_customers_after_confirmation(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'À supprimer']);
        IncidentCustomer::factory()->create(['incident_id' => $incident->id, 'customer_id' => $bookings[0]->customer_id]);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('askToDeleteIncident', $incident->id)
            ->assertSet('showDeleteIncidentModal', true)
            ->assertSee('1 client(s) touché(s)')
            ->call('confirmDeleteIncident')
            ->assertSet('showDeleteIncidentModal', false)
            ->assertSee('a été supprimé');

        $this->assertNull(Incident::query()->find($incident->id));
        $this->assertSame(0, IncidentCustomer::query()->where('incident_id', $incident->id)->count());
    }

    public function test_an_incident_is_not_deleted_without_the_permission(): void
    {
        ['depart' => $depart] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);

        $page = Livewire::actingAs($this->managerUser())->test(IncidentList::class)->call('askToDeleteIncident', $incident->id);

        auth()->user()->revokePermissionTo(PermissionName::ManageIncidents->value);
        auth()->user()->forgetCachedPermissions();

        $page->call('confirmDeleteIncident');

        $this->assertNotNull(Incident::query()->find($incident->id));
    }

    public function test_a_single_customer_incident_is_saved_with_its_scope_and_refuses_several_customers(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $lostLuggageType = IncidentType::query()->where('name', 'Bagage perdu')->firstOrFail();

        $page = Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openReportModal')
            ->set('reportTitle', 'Valise perdue')
            ->set('reportTypeId', $lostLuggageType->id)
            ->set('reportDepartId', $depart->id)
            ->set('reportScope', 'single_customer')
            ->set('reportBookingIds', [$bookings[0]->id, $bookings[1]->id])
            ->call('saveIncident')
            ->assertHasErrors(['reportBookingIds']);

        $this->assertNull(Incident::query()->where('title', 'Valise perdue')->first());

        $page->set('reportSingleBookingId', $bookings[0]->id)
            ->call('saveIncident')
            ->assertHasNoErrors();

        $incident = Incident::query()->where('title', 'Valise perdue')->firstOrFail();
        $this->assertSame(IncidentScope::SingleCustomer, $incident->scope);
        $this->assertSame(1, $incident->incidentCustomers()->count());
    }

    public function test_switching_to_single_customer_keeps_only_one_ticked_booking_and_the_list_filters_by_scope(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Incident groupe']);
        Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Incident solo', 'scope' => IncidentScope::SingleCustomer]);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openReportModal')
            ->set('reportDepartId', $depart->id)
            ->set('reportBookingIds', [$bookings[0]->id, $bookings[1]->id])
            ->set('reportScope', 'single_customer')
            ->assertSet('reportBookingIds', [$bookings[0]->id])
            ->assertSet('reportSingleBookingId', $bookings[0]->id)
            ->set('scopeFilter', 'single_customer')
            ->assertSee('Incident solo')
            ->assertDontSee('Incident groupe')
            ->set('scopeFilter', 'multiple_customers')
            ->assertSee('Incident groupe')
            ->assertDontSee('Incident solo');
    }

    public function test_an_incident_can_be_reclassified_in_edit_only_when_the_customer_count_matches(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);
        foreach ([$bookings[0], $bookings[1]] as $booking) {
            IncidentCustomer::factory()->create(['incident_id' => $incident->id, 'customer_id' => $booking->customer_id, 'booking_id' => $booking->id]);
        }

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openEditModal', $incident->id)
            ->set('reportScope', 'single_customer')
            ->set('reportBookingIds', [$bookings[0]->id, $bookings[1]->id])
            ->call('saveIncident')
            ->assertHasErrors(['reportBookingIds']);

        $this->assertSame(IncidentScope::MultipleCustomers, $incident->fresh()->scope);
    }

    public function test_ticked_incident_customers_give_a_contact_format_and_exports_limited_to_them(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings, 'bookingOfOtherBus' => $foreignBooking] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Panne moteur']);
        $incidentCustomers = collect([$bookings[0], $bookings[1]])->map(fn ($booking) => IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $booking->customer_id,
            'booking_id' => $booking->id,
        ]));
        $otherIncident = Incident::factory()->create(['depart_id' => $depart->id]);
        $foreignIncidentCustomer = IncidentCustomer::factory()->create([
            'incident_id' => $otherIncident->id,
            'customer_id' => $foreignBooking->customer_id,
            'booking_id' => $foreignBooking->id,
        ]);
        $firstPhoneNumber = substr((string) $bookings[0]->customer->phone_number, -9);

        $page = Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('selectedIncidentCustomerIds', [$incidentCustomers[0]->id, $foreignIncidentCustomer->id])
            ->assertSet('selectedCustomerIdsOfViewedIncident', [$incidentCustomers[0]->id])
            ->call('toggleContactFormat')
            ->assertSet('selectedCustomerContactNumbers', [$firstPhoneNumber])
            ->call('selectAllIncidentCustomers')
            ->assertSet('selectedCustomerIdsOfViewedIncident', [$incidentCustomers[0]->id, $incidentCustomers[1]->id])
            ->call('clearSelectedIncidentCustomers')
            ->assertSet('selectedCustomerIdsOfViewedIncident', []);

        $this->assertNotNull($page);

        $exportUrl = fn (string $format) => route('back-office.incidents.customers-export', [
            'incident' => $incident->id,
            'format' => $format,
            'customers' => $incidentCustomers[0]->id.','.$foreignIncidentCustomer->id,
        ]);

        $this->actingAs($this->managerUser())
            ->get($exportUrl('text'))
            ->assertOk()
            ->assertHeader('Content-Disposition')
            ->assertSee('Panne moteur')
            ->assertSee('1 client(s)')
            ->assertSee($bookings[0]->customer->phone_number)
            ->assertDontSee((string) $foreignBooking->customer->phone_number);

        $this->actingAs($this->managerUser())
            ->get($exportUrl('pdf'))
            ->assertOk()
            ->assertSee('window.print()', false)
            ->assertSee('Panne moteur');
    }

    public function test_the_incident_customers_export_requires_the_permission(): void
    {
        ['depart' => $depart] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);

        $this->actingAs($this->createUserWithPermissions([]))
            ->get(route('back-office.incidents.customers-export', ['incident' => $incident->id, 'customers' => '1']))
            ->assertForbidden();
    }

    public function test_a_composed_sms_is_sent_to_the_customer_with_placeholders_filled(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Bus en retard', 'occurred_at' => '2026-12-20 08:00:00']);
        $incidentCustomer = IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $bookings[0]->customer_id,
            'booking_id' => $bookings[0]->id,
        ]);
        $phoneNumber = (string) $bookings[0]->customer->phone_number;

        $notificationService = Mockery::mock(NotificationService::class);
        $notificationService->shouldReceive('sendMessageToPhoneNumber')
            ->once()
            ->withArgs(fn (string $sentPhoneNumber, string $sentMessage): bool => $sentPhoneNumber === $phoneNumber
                && str_contains($sentMessage, 'Bus en retard')
                && str_contains($sentMessage, '20/12/2026')
                && ! str_contains($sentMessage, '{'))
            ->andReturn(true);
        $this->app->instance(NotificationService::class, $notificationService);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->call('openSmsModal', $incidentCustomer->id)
            ->assertSet('showSmsModal', true)
            ->set('smsMessage', '{client}, {incident} le {date} sur {depart}. Désolé.')
            ->assertSee('20/12/2026')
            ->call('sendSmsToRecipients')
            ->assertHasNoErrors()
            ->assertSet('showSmsModal', false);
    }

    public function test_the_sms_is_not_sent_when_empty_when_failing_or_without_the_permission(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);
        $incidentCustomer = IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $bookings[0]->customer_id,
            'booking_id' => $bookings[0]->id,
        ]);

        $notificationService = Mockery::mock(NotificationService::class);
        $notificationService->shouldReceive('sendMessageToPhoneNumber')->once()->andReturn(false);
        $this->app->instance(NotificationService::class, $notificationService);

        $page = Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->call('openSmsModal', $incidentCustomer->id)
            ->set('smsMessage', '')
            ->call('sendSmsToRecipients')
            ->assertHasErrors(['smsMessage'])
            ->set('smsMessage', 'Bonjour')
            ->call('sendSmsToRecipients')
            ->assertHasErrors(['smsMessage'])
            ->assertSet('showSmsModal', true);

        auth()->user()->revokePermissionTo(PermissionName::ManageIncidents->value);
        auth()->user()->forgetCachedPermissions();

        $page->call('sendSmsToRecipients')->assertSet('showSmsModal', false);
    }

    public function test_the_bus_passengers_list_shows_the_unresolved_incidents_of_each_customer_to_every_user(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $openIncident = Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Valise égarée']);
        $resolvedIncident = Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Ancien souci réglé']);
        IncidentCustomer::factory()->create(['incident_id' => $openIncident->id, 'customer_id' => $bookings[0]->customer_id, 'follow_up_status' => IncidentFollowUpStatus::NoSolution]);
        IncidentCustomer::factory()->create(['incident_id' => $resolvedIncident->id, 'customer_id' => $bookings[0]->customer_id, 'follow_up_status' => IncidentFollowUpStatus::Resolved]);

        Livewire::actingAs($this->managerUser())
            ->test(BusBookings::class, ['bus' => $busSeven])
            ->assertSee('Valise égarée')
            ->assertSee(IncidentFollowUpStatus::NoSolution->label())
            ->assertDontSee('Ancien souci réglé')
            ->assertDontSee('>'.IncidentFollowUpStatus::OngoingHandling->label().'<', false);

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(BusBookings::class, ['bus' => $busSeven])
            ->assertSee('Valise égarée')
            ->assertDontSee('Ancien souci réglé');
    }

    public function test_one_message_is_queued_for_each_ticked_customer_with_their_own_placeholders(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Panne de bus']);
        $incidentCustomers = collect([$bookings[0], $bookings[1]])->map(fn ($booking) => IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $booking->customer_id,
            'booking_id' => $booking->id,
        ]));

        Queue::fake();

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->call('openSmsModalForSelectedCustomers')
            ->assertSet('showSmsModal', false)
            ->set('selectedIncidentCustomerIds', [$incidentCustomers[0]->id, $incidentCustomers[1]->id])
            ->call('openSmsModalForSelectedCustomers')
            ->assertSet('showSmsModal', true)
            ->set('smsMessage', 'Bonjour {client}, {incident}.')
            ->call('sendSmsToRecipients')
            ->assertHasNoErrors()
            ->assertSet('showSmsModal', false);

        Queue::assertPushed(SendIncidentCustomerSmsJob::class, 2);
        Queue::assertPushed(SendIncidentCustomerSmsJob::class, function (SendIncidentCustomerSmsJob $job) use ($bookings): bool {
            $reflection = new ReflectionClass($job);
            $message = $reflection->getProperty('message')->getValue($job);

            return str_contains($message, 'Panne de bus') && ! str_contains($message, '{')
                && str_contains($message, normalize_passenger_display_name((string) $bookings[0]->customer->full_name));
        });
    }

    public function test_the_state_of_all_ticked_customers_changes_at_once_without_touching_the_others(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings, 'bookingOfOtherBus' => $thirdBooking] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);
        [$first, $second, $third] = collect([$bookings[0], $bookings[1], $thirdBooking])->map(fn ($booking) => IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $booking->customer_id,
            'booking_id' => $booking->id,
        ]))->all();
        $otherIncident = Incident::factory()->create(['depart_id' => $depart->id]);
        $foreign = IncidentCustomer::factory()->create(['incident_id' => $otherIncident->id, 'customer_id' => $bookings[0]->customer_id + 0 === $first->customer_id ? $bookings[0]->customer_id : $first->customer_id]);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('selectedIncidentCustomerIds', [$first->id, $second->id, $foreign->id])
            ->call('setFollowUpStatusForSelectedCustomers', 'solution_rejected_by_customer')
            ->call('setFollowUpStatusForSelectedCustomers', 'not-a-state');

        $this->assertSame(IncidentFollowUpStatus::SolutionRejectedByCustomer, $first->fresh()->follow_up_status);
        $this->assertSame(IncidentFollowUpStatus::SolutionRejectedByCustomer, $second->fresh()->follow_up_status);
        $this->assertNotNull($first->fresh()->status_updated_at);
        $this->assertSame(IncidentFollowUpStatus::OngoingHandling, $third->fresh()->follow_up_status);
        $this->assertSame(IncidentFollowUpStatus::OngoingHandling, $foreign->fresh()->follow_up_status);
    }

    public function test_ticked_customers_are_removed_from_the_incident_but_never_all_of_them(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);
        [$first, $second] = collect([$bookings[0], $bookings[1]])->map(fn ($booking) => IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $booking->customer_id,
            'booking_id' => $booking->id,
        ]))->all();
        $otherIncident = Incident::factory()->create(['depart_id' => $depart->id]);
        $foreign = IncidentCustomer::factory()->create(['incident_id' => $otherIncident->id, 'customer_id' => $bookings[0]->customer_id]);

        $page = Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('selectedIncidentCustomerIds', [$first->id, $second->id])
            ->call('removeSelectedCustomers');

        $this->assertNotNull($first->fresh());
        $this->assertNotNull($second->fresh());

        $page->set('selectedIncidentCustomerIds', [$first->id, $foreign->id])
            ->call('removeSelectedCustomers')
            ->assertSet('selectedIncidentCustomerIds', []);

        $this->assertNull($first->fresh());
        $this->assertNotNull($second->fresh());
        $this->assertNotNull($foreign->fresh());
    }

    public function test_ticked_passengers_of_a_bus_are_added_to_an_existing_incident_without_duplicating_customers(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'otherBus' => $otherBus, 'bookingsOfBusSeven' => $bookings, 'bookingOfOtherBus' => $otherBusBooking] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'bus_id' => $otherBus->id, 'title' => 'Bus Nº8 en panne']);
        $alreadyThere = IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $otherBusBooking->customer_id,
            'booking_id' => $otherBusBooking->id,
            'notes' => 'À garder',
        ]);

        $page = Livewire::actingAs($this->managerUser())
            ->test(BusBookings::class, ['bus' => $busSeven])
            ->set('selectedBookingIds', [$bookings[0]->id, $bookings[1]->id])
            ->call('openAddToIncidentModal')
            ->assertSet('showAddToIncidentModal', true)
            ->assertSee('Bus Nº8 en panne')
            ->call('addSelectedBookingsToIncident')
            ->assertHasErrors(['incidentToAddToId'])
            ->set('incidentToAddToId', $incident->id)
            ->call('addSelectedBookingsToIncident')
            ->assertHasNoErrors()
            ->assertSet('showAddToIncidentModal', false)
            ->assertSet('selectedBookingIds', []);

        $this->assertSame(3, $incident->incidentCustomers()->count());
        $this->assertSame('À garder', $alreadyThere->fresh()->notes);

        $page->set('selectedBookingIds', [$bookings[0]->id])
            ->call('openAddToIncidentModal')
            ->set('incidentToAddToId', $incident->id)
            ->call('addSelectedBookingsToIncident')
            ->assertHasErrors(['incidentToAddToId']);

        $this->assertSame(3, $incident->incidentCustomers()->count());
    }

    public function test_adding_passengers_to_an_incident_needs_the_permission_and_respects_a_single_customer_scope(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $singleCustomerIncident = Incident::factory()->create(['depart_id' => $depart->id, 'scope' => IncidentScope::SingleCustomer]);
        IncidentCustomer::factory()->create(['incident_id' => $singleCustomerIncident->id, 'customer_id' => $bookings[0]->customer_id]);

        Livewire::actingAs($this->managerUser())
            ->test(BusBookings::class, ['bus' => $busSeven])
            ->set('selectedBookingIds', [$bookings[1]->id])
            ->call('openAddToIncidentModal')
            ->set('incidentToAddToId', $singleCustomerIncident->id)
            ->call('addSelectedBookingsToIncident')
            ->assertHasErrors(['incidentToAddToId']);

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(BusBookings::class, ['bus' => $busSeven])
            ->set('selectedBookingIds', [$bookings[1]->id])
            ->call('openAddToIncidentModal')
            ->assertSet('showAddToIncidentModal', false);

        $this->assertSame(1, $singleCustomerIncident->incidentCustomers()->count());
    }

    public function test_follow_up_status_notes_and_compensation_decision_are_saved_per_customer(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);
        $incidentCustomer = IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $bookings[0]->customer_id,
            'booking_id' => $bookings[0]->id,
        ]);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->assertSee('Awa')
            ->call('setFollowUpStatus', $incidentCustomer->id, 'solution_rejected_by_customer')
            ->call('saveCustomerNotes', $incidentCustomer->id, 'Très mécontent, veut un remboursement')
            ->call('saveCompensationDecision', $incidentCustomer->id, 'Billet gratuit sur le prochain voyage');

        $incidentCustomer->refresh();
        $this->assertSame(IncidentFollowUpStatus::SolutionRejectedByCustomer, $incidentCustomer->follow_up_status);
        $this->assertNotNull($incidentCustomer->status_updated_at);
        $this->assertSame('Très mécontent, veut un remboursement', $incidentCustomer->notes);
        $this->assertSame('Billet gratuit sur le prochain voyage', $incidentCustomer->compensation_decision);
    }

    public function test_a_customer_of_another_incident_cannot_be_edited_through_the_opened_one(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $openedIncident = Incident::factory()->create(['depart_id' => $depart->id]);
        $otherIncident = Incident::factory()->create(['depart_id' => $depart->id]);
        $customerOfOtherIncident = IncidentCustomer::factory()->create([
            'incident_id' => $otherIncident->id,
            'customer_id' => $bookings[0]->customer_id,
        ]);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $openedIncident->id)
            ->call('setFollowUpStatus', $customerOfOtherIncident->id, 'resolved')
            ->assertStatus(404);

        $this->assertSame(IncidentFollowUpStatus::OngoingHandling, $customerOfOtherIncident->fresh()->follow_up_status);
    }

    public function test_an_incident_can_be_marked_resolved_and_reopened_and_filtered(): void
    {
        ['depart' => $depart] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Incident filtre']);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('toggleIncidentStatus', $incident->id)
            ->set('statusFilter', 'open')
            ->assertDontSee('Incident filtre')
            ->set('statusFilter', 'resolved')
            ->assertSee('Incident filtre')
            ->call('toggleIncidentStatus', $incident->id);

        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
    }

    public function test_incident_types_can_be_added_renamed_and_deleted_unless_used(): void
    {
        ['depart' => $depart] = $this->createDepartWithTwoBuses();
        $usedType = IncidentType::factory()->create(['name' => 'Type utilisé']);
        Incident::factory()->create(['depart_id' => $depart->id, 'incident_type_id' => $usedType->id]);

        $page = Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openTypesModal')
            ->set('typeName', 'Grève')
            ->call('saveType')
            ->assertHasNoErrors();

        $newType = IncidentType::query()->where('name', 'Grève')->firstOrFail();

        $page->call('editType', $newType->id)
            ->set('typeName', 'Grève des chauffeurs')
            ->call('saveType');
        $this->assertSame('Grève des chauffeurs', $newType->fresh()->name);

        $page->set('typeName', 'Accident')->call('saveType')->assertHasErrors(['typeName']);

        $page->call('deleteType', $usedType->id);
        $this->assertNotNull(IncidentType::query()->find($usedType->id));

        $page->call('deleteType', $newType->id);
        $this->assertNull(IncidentType::query()->find($newType->id));
    }

    public function test_a_user_without_permission_cannot_change_anything(): void
    {
        ['depart' => $depart] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);

        $page = Livewire::actingAs($this->managerUser())->test(IncidentList::class);

        // Permission removed between the page load and the click.
        auth()->user()->revokePermissionTo(PermissionName::ManageIncidents->value);
        auth()->user()->forgetCachedPermissions();

        $page->call('toggleIncidentStatus', $incident->id);

        $this->assertSame(IncidentStatus::Open, $incident->fresh()->status);
    }

    public function test_the_bus_passengers_page_sends_the_ticked_bookings_to_the_incident_form(): void
    {
        ['depart' => $depart, 'busSeven' => $busSeven, 'bookingsOfBusSeven' => $bookings, 'bookingOfOtherBus' => $bookingOfOtherBus] = $this->createDepartWithTwoBuses();

        Livewire::actingAs($this->managerUser())
            ->test(BusBookings::class, ['bus' => $busSeven])
            ->assertSee('Tout sélectionner')
            ->set('selectedBookingIds', [(string) $bookings[0]->id, (string) $bookings[1]->id, (string) $bookingOfOtherBus->id])
            ->assertSee('Rapporter un incident (3)')
            ->call('reportIncidentForSelectedBookings')
            ->assertRedirect(route('back-office.incidents.index', [
                'depart' => $depart->id,
                'bus' => $busSeven->id,
                'bookings' => $bookings[0]->id.','.$bookings[1]->id,
            ]));
    }

    public function test_the_bus_passengers_page_hides_the_selection_without_the_permission(): void
    {
        ['busSeven' => $busSeven] = $this->createDepartWithTwoBuses();

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(BusBookings::class, ['bus' => $busSeven])
            ->assertDontSee('Tout sélectionner')
            ->call('reportIncidentForSelectedBookings')
            ->assertNoRedirect();
    }

    /**
     * @return array{incident: Incident, incidentCustomers: array<int, IncidentCustomer>}
     */
    private function createIncidentWithTwoCustomers(): array
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'title' => 'Panne de bus']);
        $incidentCustomers = collect([$bookings[0], $bookings[1]])->map(fn ($booking) => IncidentCustomer::factory()->create([
            'incident_id' => $incident->id,
            'customer_id' => $booking->customer_id,
            'booking_id' => $booking->id,
        ]))->all();

        return ['incident' => $incident, 'incidentCustomers' => $incidentCustomers];
    }

    private function discountManagerUser(): User
    {
        return $this->createUserWithPermissions([PermissionName::ManageIncidents->value, PermissionName::ManageCustomerDiscounts->value]);
    }

    public function test_a_discount_is_granted_to_the_ticked_customers_without_notifying_them(): void
    {
        ['incident' => $incident, 'incidentCustomers' => $incidentCustomers] = $this->createIncidentWithTwoCustomers();
        Queue::fake();

        Livewire::actingAs($this->discountManagerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('selectedIncidentCustomerIds', [$incidentCustomers[0]->id, $incidentCustomers[1]->id])
            ->call('openDiscountModalForSelectedCustomers')
            ->assertSet('showDiscountModal', true)
            ->set('discountAmount', 1500)
            ->set('discountReason', 'Bus tombé en panne')
            ->call('submitDiscountForm')
            ->assertHasNoErrors()
            ->assertSet('showDiscountModal', false);

        foreach ($incidentCustomers as $incidentCustomer) {
            $discount = CustomerDiscount::query()->where('incident_customer_id', $incidentCustomer->id)->sole();
            $this->assertSame($incidentCustomer->customer_id, $discount->customer_id);
            $this->assertSame(1500, $discount->amount);
            $this->assertSame('Bus tombé en panne', $discount->reason);
            $this->assertNull($discount->notification_sent_at);
            $this->assertStringContainsString('Réduction de 1 500 F', (string) $incidentCustomer->fresh()->compensation_decision);
        }
        Queue::assertNotPushed(SendIncidentCustomerSmsJob::class);
    }

    public function test_notifying_requires_the_amount_twice_then_a_confirmation_before_anything_is_saved_or_sent(): void
    {
        ['incident' => $incident, 'incidentCustomers' => $incidentCustomers] = $this->createIncidentWithTwoCustomers();
        Queue::fake();

        $page = Livewire::actingAs($this->discountManagerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('selectedIncidentCustomerIds', [$incidentCustomers[0]->id, $incidentCustomers[1]->id])
            ->call('openDiscountModalForSelectedCustomers')
            ->set('discountAmount', 1500)
            ->set('discountReason', 'Bus tombé en panne')
            ->set('notifyCustomersOfDiscount', true)
            ->call('submitDiscountForm')
            ->assertHasErrors('discountAmountRepeated')
            ->set('discountAmountRepeated', 15000)
            ->call('submitDiscountForm')
            ->assertHasErrors('discountAmountRepeated');

        $this->assertSame(0, CustomerDiscount::query()->whereIn('incident_customer_id', [$incidentCustomers[0]->id, $incidentCustomers[1]->id])->count());

        $page->set('discountAmountRepeated', 1500)
            ->call('submitDiscountForm')
            ->assertHasNoErrors()
            ->assertSet('isConfirmingDiscount', true)
            ->assertSet('showDiscountModal', true);

        $this->assertSame(0, CustomerDiscount::query()->whereIn('incident_customer_id', [$incidentCustomers[0]->id, $incidentCustomers[1]->id])->count());
        Queue::assertNotPushed(SendIncidentCustomerSmsJob::class);

        $page->call('submitDiscountForm')->assertSet('showDiscountModal', false);

        $this->assertSame(2, CustomerDiscount::query()->whereIn('incident_customer_id', [$incidentCustomers[0]->id, $incidentCustomers[1]->id])->whereNotNull('notification_sent_at')->count());
        Queue::assertPushed(SendIncidentCustomerSmsJob::class, 2);
        Queue::assertPushed(SendIncidentCustomerSmsJob::class, function (SendIncidentCustomerSmsJob $job): bool {
            $message = (new ReflectionClass($job))->getProperty('message')->getValue($job);

            return str_contains($message, 'une réduction de 1 500 F vous est accordée') && str_contains($message, 'pour motif : Bus tombé en panne');
        });
    }

    public function test_changing_the_amount_on_the_recap_step_sends_the_manager_back_to_the_form(): void
    {
        ['incident' => $incident, 'incidentCustomers' => $incidentCustomers] = $this->createIncidentWithTwoCustomers();

        Livewire::actingAs($this->discountManagerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('selectedIncidentCustomerIds', [$incidentCustomers[0]->id])
            ->call('openDiscountModalForSelectedCustomers')
            ->set('discountAmount', 1500)
            ->set('discountReason', 'Panne')
            ->set('notifyCustomersOfDiscount', true)
            ->set('discountAmountRepeated', 1500)
            ->call('submitDiscountForm')
            ->assertSet('isConfirmingDiscount', true)
            ->set('discountAmount', 9500)
            ->assertSet('isConfirmingDiscount', false);
    }

    public function test_a_customer_who_already_has_a_discount_for_the_incident_is_not_given_a_second_one(): void
    {
        ['incident' => $incident, 'incidentCustomers' => $incidentCustomers] = $this->createIncidentWithTwoCustomers();
        CustomerDiscount::factory()->create(['customer_id' => $incidentCustomers[0]->customer_id, 'incident_customer_id' => $incidentCustomers[0]->id, 'amount' => 500]);

        Livewire::actingAs($this->discountManagerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('selectedIncidentCustomerIds', [$incidentCustomers[0]->id, $incidentCustomers[1]->id])
            ->call('openDiscountModalForSelectedCustomers')
            ->set('discountAmount', 1500)
            ->set('discountReason', 'Panne')
            ->call('submitDiscountForm');

        $this->assertSame(1, CustomerDiscount::query()->where('incident_customer_id', $incidentCustomers[0]->id)->count());
        $this->assertSame(1500, CustomerDiscount::query()->where('incident_customer_id', $incidentCustomers[1]->id)->sole()->amount);
    }

    public function test_staff_without_the_discount_permission_cannot_grant_one(): void
    {
        ['incident' => $incident, 'incidentCustomers' => $incidentCustomers] = $this->createIncidentWithTwoCustomers();

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('selectedIncidentCustomerIds', [$incidentCustomers[0]->id])
            ->call('openDiscountModalForSelectedCustomers')
            ->assertSet('showDiscountModal', false);

        $this->assertSame(0, CustomerDiscount::query()->where('incident_customer_id', $incidentCustomers[0]->id)->count());
    }

    public function test_customers_are_searched_as_the_manager_types_and_the_picked_one_is_added_and_linked_to_their_booking(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);
        $customer = $bookings[0]->customer;
        IncidentCustomer::factory()->create(['incident_id' => $incident->id, 'customer_id' => $bookings[1]->customer_id, 'booking_id' => $bookings[1]->id]);

        $page = Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->call('toggleAddCustomerForm')
            ->set('addCustomerSearchQuery', '77')
            ->assertSet('addCustomerSearchResults', [])
            ->set('addCustomerSearchQuery', substr((string) $customer->phone_number, -7))
            ->assertSee(normalize_passenger_display_name((string) $customer->full_name))
            ->assertSee('Réservation sur ce départ : Bus Nº7');

        $this->assertSame([$customer->id], array_column($page->instance()->addCustomerSearchResults, 'id'));

        $page->call('addCustomerToViewedIncident', $customer->id)
            ->assertHasNoErrors()
            ->assertSet('showAddCustomerForm', false);

        $addedCustomer = IncidentCustomer::query()->where('incident_id', $incident->id)->where('customer_id', $customer->id)->sole();
        $this->assertSame($bookings[0]->id, $addedCustomer->booking_id);
    }

    public function test_a_customer_already_in_the_incident_is_not_offered_nor_added_twice(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id]);
        IncidentCustomer::factory()->create(['incident_id' => $incident->id, 'customer_id' => $bookings[0]->customer_id, 'booking_id' => $bookings[0]->id]);

        $page = Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->set('addCustomerSearchQuery', (string) $bookings[0]->customer->phone_number)
            ->assertSet('addCustomerSearchResults', [])
            ->call('addCustomerToViewedIncident', $bookings[0]->customer_id)
            ->assertHasErrors('addCustomerSearchQuery');

        $this->assertSame(1, IncidentCustomer::query()->where('incident_id', $incident->id)->count());
    }

    public function test_a_second_customer_cannot_be_added_to_a_single_customer_incident(): void
    {
        ['depart' => $depart, 'bookingsOfBusSeven' => $bookings] = $this->createDepartWithTwoBuses();
        $incident = Incident::factory()->create(['depart_id' => $depart->id, 'scope' => IncidentScope::SingleCustomer]);
        IncidentCustomer::factory()->create(['incident_id' => $incident->id, 'customer_id' => $bookings[0]->customer_id, 'booking_id' => $bookings[0]->id]);

        Livewire::actingAs($this->managerUser())
            ->test(IncidentList::class)
            ->call('openCustomersModal', $incident->id)
            ->call('addCustomerToViewedIncident', $bookings[1]->customer_id)
            ->assertHasErrors('addCustomerSearchQuery');

        $this->assertSame(1, IncidentCustomer::query()->where('incident_id', $incident->id)->count());
    }
}
