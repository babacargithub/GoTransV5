<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\CreatePointDep;
use App\Models\Depart;
use App\Models\HeureDepart;
use App\Models\Horaire;
use App\Models\Itinerary;
use App\Models\PointDep;
use App\Models\Trajet;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class CreatePointDepPageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('back-office.point-deps.create'))->assertRedirect(route('login'));
    }

    public function test_the_depart_list_links_to_the_new_point_depart_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('back-office.departs.index'))
            ->assertSee(route('back-office.point-deps.create'));
    }

    public function test_a_point_depart_is_created_through_the_legacy_controller(): void
    {
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);

        Livewire::actingAs(User::factory()->create())
            ->test(CreatePointDep::class)
            ->set('trajetId', $trajet->id)
            ->set('pointDepName', 'Thies')
            ->set('morningSchedule', '08:00')
            ->set('eveningSchedule', '17:00')
            ->set('busStop', 'devant la mairie')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('back-office.point-deps.index'));

        $this->assertDatabaseHas('point_deps', [
            'trajet_id' => $trajet->id,
            'name' => 'Thies',
            'arret_bus' => 'devant la mairie',
        ]);
    }

    public function test_required_fields_are_validated(): void
    {
        Livewire::actingAs(User::factory()->create())
            ->test(CreatePointDep::class)
            ->call('save')
            ->assertHasErrors(['trajetId', 'pointDepName', 'morningSchedule', 'eveningSchedule', 'busStop']);

        $this->assertSame(0, PointDep::where('name', '')->count());
    }

    public function test_the_new_point_gets_a_pickup_time_on_upcoming_departs_of_its_trajet_only_and_joins_the_chosen_itinerary(): void
    {
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $otherTrajet = Trajet::create(['name' => 'Autre '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'TOUBA']);
        $morningHoraire = Horaire::where('periode', Horaire::PERIODE_MATIN)->firstOrFail();
        $makeDepart = fn (Trajet $departTrajet, $date) => Depart::create([
            'name' => 'DEPART '.uniqid(),
            'date' => $date,
            'trajet_id' => $departTrajet->id,
            'horaire_id' => $morningHoraire->id,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
        $upcomingDepart = $makeDepart($trajet, now()->addDays(2));
        $pastDepart = $makeDepart($trajet, now()->subDays(2));
        $otherTrajetDepart = $makeDepart($otherTrajet, now()->addDays(2));
        $bus = $upcomingDepart->buses()->create(['name' => 'Bus', 'nombre_place' => 50, 'ticket_price' => 4000, 'closed' => false]);
        $itinerary = Itinerary::create(['name' => 'Itinéraire', 'trajet_id' => $trajet->id, 'point_deps' => [999999]]);

        Livewire::actingAs(User::factory()->create())
            ->test(CreatePointDep::class)
            ->set('trajetId', $trajet->id)
            ->assertSet('itineraryId', null)
            ->set('itineraryId', $itinerary->id)
            ->set('pointDepName', 'Tivaouane')
            ->set('morningSchedule', '08:00')
            ->set('eveningSchedule', '17:00')
            ->set('busStop', 'gare')
            ->call('save')
            ->assertHasNoErrors();

        $pointDep = PointDep::where('name', 'Tivaouane')->firstOrFail();
        $this->assertDatabaseHas('heure_departs', ['depart_id' => $upcomingDepart->id, 'bus_id' => $bus->id, 'point_dep_id' => $pointDep->id, 'arretBus' => 'gare']);
        $this->assertSame('08:00', HeureDepart::where('point_dep_id', $pointDep->id)->firstOrFail()->heureDepart->format('H:i'));
        $this->assertDatabaseMissing('heure_departs', ['depart_id' => $pastDepart->id, 'point_dep_id' => $pointDep->id]);
        $this->assertDatabaseMissing('heure_departs', ['depart_id' => $otherTrajetDepart->id, 'point_dep_id' => $pointDep->id]);
        $this->assertContains($pointDep->id, $itinerary->fresh()->point_deps);
    }

    public function test_an_itinerary_of_another_trajet_is_rejected(): void
    {
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $otherTrajet = Trajet::create(['name' => 'Autre '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'TOUBA']);
        $foreignItinerary = Itinerary::create(['name' => 'Autre itinéraire', 'trajet_id' => $otherTrajet->id, 'point_deps' => []]);

        Livewire::actingAs(User::factory()->create())
            ->test(CreatePointDep::class)
            ->set('trajetId', $trajet->id)
            ->set('itineraryId', $foreignItinerary->id)
            ->set('pointDepName', 'X')
            ->set('morningSchedule', '08:00')
            ->set('eveningSchedule', '17:00')
            ->set('busStop', 'gare')
            ->call('save')
            ->assertHasErrors(['itineraryId']);
    }
}
