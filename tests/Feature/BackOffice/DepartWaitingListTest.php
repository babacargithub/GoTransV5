<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\DepartList;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\Trajet;
use App\Models\WaitingCustomer;
use App\Services\WaitingCustomerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class DepartWaitingListTest extends TestCase
{
    use DatabaseTransactions;

    private function createDepart(): Depart
    {
        return Depart::create([
            'name' => 'DEPART ATTENTE '.uniqid(),
            'date' => now()->addDay()->format('Y-m-d H:i:s'),
            'trajet_id' => Trajet::query()->firstOrFail()->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
    }

    public function test_the_waiting_list_dialog_shows_the_customers_of_the_depart_with_their_booking_time(): void
    {
        $depart = $this->createDepart();
        $otherDepart = $this->createDepart();
        $bus = $depart->buses()->create([
            'name' => 'Bus Attente',
            'nombre_place' => 57,
            'ticket_price' => 8000,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);
        $waitingCustomer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diallo', 'phone_number' => '771110001']);
        $customerOfOtherDepart = Customer::create(['prenom' => 'Moussa', 'nom' => 'Sarr', 'phone_number' => '771110002']);

        WaitingCustomer::create([
            'customer_id' => $waitingCustomer->id,
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'data' => ['reason' => WaitingCustomerService::REASON_BUS_FULL],
        ])->forceFill(['created_at' => '2026-11-20 14:35:00'])->save();
        WaitingCustomer::create([
            'customer_id' => $customerOfOtherDepart->id,
            'depart_id' => $otherDepart->id,
            'bus_id' => null,
            'data' => [],
        ]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openWaitingCustomers', $depart->id)
            ->assertSet('showWaitingCustomersModal', true)
            ->assertSee($waitingCustomer->full_name)
            ->assertSee($waitingCustomer->phone_number)
            ->assertSee('Bus Attente')
            ->assertSee('Bus complet')
            ->assertSee('20/11/2026 à 14:35:00')
            ->assertSee('1 client en attente')
            ->assertDontSee($customerOfOtherDepart->full_name)
            ->call('closeWaitingCustomers')
            ->assertSet('showWaitingCustomersModal', false);
    }

    public function test_the_waiting_list_dialog_says_so_when_nobody_is_waiting(): void
    {
        $depart = $this->createDepart();

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openWaitingCustomers', $depart->id)
            ->assertSee("Aucun client en liste d'attente pour ce départ.", false);
    }

    public function test_the_waiting_list_can_be_exported_as_a_printable_pdf_page(): void
    {
        $depart = $this->createDepart();
        $waitingCustomer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diallo', 'phone_number' => '771110001']);
        WaitingCustomer::create([
            'customer_id' => $waitingCustomer->id,
            'depart_id' => $depart->id,
            'bus_id' => null,
            'data' => ['reason' => WaitingCustomerService::REASON_BUS_CLOSED],
        ])->forceFill(['created_at' => '2026-11-20 14:35:12'])->save();

        $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.waiting-customers-export', $depart))
            ->assertOk()
            ->assertSee($waitingCustomer->full_name)
            ->assertSee('1 client en attente')
            ->assertSee('Bus clôturé')
            ->assertSee('20/11/2026 à 14:35:12');
    }

    public function test_the_waiting_list_can_be_exported_as_a_text_file(): void
    {
        $depart = $this->createDepart();
        $waitingCustomer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diallo', 'phone_number' => '771110001']);
        WaitingCustomer::create([
            'customer_id' => $waitingCustomer->id,
            'depart_id' => $depart->id,
            'bus_id' => null,
            'data' => ['reason' => WaitingCustomerService::REASON_BUS_FULL],
        ]);

        $response = $this->actingAs($this->createUserWithFullAccess())
            ->get(route('back-office.departs.waiting-customers-export', ['depart' => $depart, 'format' => 'text']))
            ->assertOk();

        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="liste-attente-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString($waitingCustomer->full_name.' | 771110001 | — | Bus complet |', $response->getContent());
    }

    public function test_the_contact_format_lists_the_distinct_local_phone_numbers_of_the_waiting_customers_like_the_bookings_export(): void
    {
        $depart = $this->createDepart();
        $firstCustomer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diallo', 'phone_number' => '771110001']);
        $secondCustomer = Customer::create(['prenom' => 'Modou', 'nom' => 'Fall', 'phone_number' => '781110002']);
        foreach ([$firstCustomer, $secondCustomer, $firstCustomer] as $waitingCustomer) {
            WaitingCustomer::create([
                'customer_id' => $waitingCustomer->id,
                'depart_id' => $depart->id,
                'bus_id' => null,
                'data' => ['reason' => WaitingCustomerService::REASON_BUS_FULL],
            ]);
        }

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openWaitingCustomers', $depart->id)
            ->assertDontSee('771110001,781110002')
            ->call('toggleWaitingCustomersContactFormat')
            ->assertSet('showWaitingCustomersContactFormat', true)
            ->assertSee('2 numéro(s)')
            ->assertSee('771110001,781110002');
    }

    public function test_the_export_options_sit_above_the_waiting_list(): void
    {
        $depart = $this->createDepart();
        $waitingCustomer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diallo', 'phone_number' => '771110001']);
        WaitingCustomer::create([
            'customer_id' => $waitingCustomer->id,
            'depart_id' => $depart->id,
            'bus_id' => null,
            'data' => ['reason' => WaitingCustomerService::REASON_BUS_FULL],
        ]);

        $html = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(DepartList::class)
            ->call('openWaitingCustomers', $depart->id)
            ->assertSee('Exporter en PDF')
            ->assertSee('Exporter en texte')
            ->assertSee('Format de contact')
            ->html();

        $this->assertLessThan(strpos($html, $waitingCustomer->full_name), strpos($html, 'Format de contact'));
    }
}
