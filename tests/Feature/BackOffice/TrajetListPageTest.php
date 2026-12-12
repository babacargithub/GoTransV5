<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\TrajetList;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\HeureDepart;
use App\Models\Horaire;
use App\Models\PointDep;
use App\Models\Trajet;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class TrajetListPageTest extends TestCase
{
    use DatabaseTransactions;

    private function createTrajet(): Trajet
    {
        return Trajet::create([
            'name' => 'TRAJET TEST '.uniqid(),
            'public_name' => 'Trajet Test',
            'departure_city' => 'DAKAR',
            'arrival_city' => 'SAINT-LOUIS',
        ]);
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('back-office.trajets.index'))->assertRedirect(route('login'));
    }

    public function test_the_page_lists_trajets_with_point_dep_and_destination_counts(): void
    {
        $trajet = $this->createTrajet();
        PointDep::create([
            'name' => 'PD '.uniqid(),
            'trajet_id' => $trajet->id,
            'heure_point_dep' => '06:00',
            'heure_point_dep_soir' => '15:00',
            'arret_bus' => 'Gare',
            'position' => 1,
        ]);
        $trajet->destinations()->create(['name' => 'Destination Test']);

        Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->assertOk()
            ->assertSee($trajet->name)
            ->assertSee('1 point(s) de départ')
            ->assertSee('1 destination(s)');
    }

    public function test_toggling_a_row_switch_disables_and_re_enables_the_trajet(): void
    {
        $trajet = $this->createTrajet();

        $component = Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->assertSet('trajetActiveStates.'.$trajet->id, true)
            ->set('trajetActiveStates.'.$trajet->id, false);

        $this->assertTrue($trajet->fresh()->disabled);

        $component->set('trajetActiveStates.'.$trajet->id, true);

        $this->assertFalse($trajet->fresh()->disabled);
    }

    public function test_editing_a_trajet_updates_it_through_the_legacy_controller(): void
    {
        $trajet = $this->createTrajet();

        Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('openEditTrajet', $trajet->id)
            ->assertSet('showEditTrajetModal', true)
            ->set('editTrajetName', 'Trajet Renommé '.uniqid())
            ->set('editTrajetPublicName', 'Nouveau nom public')
            ->call('saveEditedTrajet')
            ->assertHasNoErrors()
            ->assertSet('showEditTrajetModal', false);

        $this->assertSame('Nouveau nom public', $trajet->fresh()->public_name);
    }

    public function test_editing_a_trajet_saves_its_display_position(): void
    {
        $trajet = $this->createTrajet();

        Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('openEditTrajet', $trajet->id)
            ->assertSet('editTrajetDisplayPosition', 0)
            ->set('editTrajetDisplayPosition', 5)
            ->call('saveEditedTrajet')
            ->assertHasNoErrors()
            ->assertSet('showEditTrajetModal', false);

        $this->assertSame(5, $trajet->fresh()->display_position);
    }

    public function test_editing_a_trajet_rejects_a_negative_display_position(): void
    {
        $trajet = $this->createTrajet();

        Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('openEditTrajet', $trajet->id)
            ->set('editTrajetDisplayPosition', -1)
            ->call('saveEditedTrajet')
            ->assertHasErrors(['editTrajetDisplayPosition']);
    }

    public function test_deleting_a_trajet_removes_it(): void
    {
        $trajet = $this->createTrajet();

        Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('askToDeleteTrajet', $trajet->id)
            ->assertSet('showDeleteTrajetModal', true)
            ->call('confirmDeleteTrajet');

        $this->assertDatabaseMissing('trajets', ['id' => $trajet->id]);
    }

    public function test_the_point_deps_dialog_adds_a_point_dep_to_the_trajet(): void
    {
        $trajet = $this->createTrajet();

        Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('openPointDepsDialog', $trajet->id)
            ->assertSet('showPointDepsDialog', true)
            ->call('startAddingPointDep')
            ->set('pointDepForm.name', 'Nouveau point')
            ->set('pointDepForm.morningSchedule', '07:00')
            ->set('pointDepForm.eveningSchedule', '16:00')
            ->set('pointDepForm.busStop', 'Terminus')
            ->call('savePointDepForm')
            ->assertHasNoErrors()
            ->assertSet('showPointDepForm', false);

        $this->assertDatabaseHas('point_deps', [
            'trajet_id' => $trajet->id,
            'name' => 'Nouveau point',
            'arret_bus' => 'Terminus',
        ]);
    }

    public function test_the_point_deps_dialog_edits_and_deletes_a_point_dep(): void
    {
        $trajet = $this->createTrajet();
        $pointDep = PointDep::create([
            'name' => 'PD Edit',
            'trajet_id' => $trajet->id,
            'heure_point_dep' => '06:00',
            'heure_point_dep_soir' => '15:00',
            'arret_bus' => 'Gare',
            'position' => 1,
        ]);

        $component = Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('openPointDepsDialog', $trajet->id)
            ->call('startEditingPointDep', $pointDep->id)
            ->assertSet('pointDepForm.name', 'PD Edit')
            ->set('pointDepForm.name', 'PD Modifié')
            ->call('savePointDepForm')
            ->assertHasNoErrors();

        $this->assertSame('PD Modifié', $pointDep->fresh()->name);

        $component->call('deletePointDep', $pointDep->id);

        $this->assertDatabaseMissing('point_deps', ['id' => $pointDep->id]);
    }

    public function test_new_destinations_default_to_the_last_position_and_the_dialog_orders_by_position(): void
    {
        $trajet = $this->createTrajet();
        $trajet->destinations()->create(['name' => 'Lointaine', 'position' => 20]);
        $trajet->destinations()->create(['name' => 'Proche', 'position' => 5]);

        $component = Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('openDestinationsDialog', $trajet->id);

        $this->assertSame(['Proche', 'Lointaine'], array_column($component->get('dialogDestinationRows'), 'name'));

        $component->call('startAddingDestination')->assertSet('destinationForm.position', 21);
    }

    public function test_a_destination_position_can_be_edited_and_must_be_a_non_negative_integer(): void
    {
        $trajet = $this->createTrajet();
        $destination = $trajet->destinations()->create(['name' => 'Pout', 'position' => 1]);

        $component = Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('openDestinationsDialog', $trajet->id)
            ->call('startEditingDestination', $destination->id)
            ->set('destinationForm.position', -3)
            ->call('saveDestinationForm')
            ->assertHasErrors(['destinationForm.position']);

        $component->set('destinationForm.position', 12)->call('saveDestinationForm')->assertHasNoErrors();

        $this->assertSame(12, (int) $destination->fresh()->position);
    }

    public function test_the_destinations_dialog_adds_edits_and_deletes_a_destination(): void
    {
        $trajet = $this->createTrajet();

        $component = Livewire::actingAs(User::factory()->create())
            ->test(TrajetList::class)
            ->call('openDestinationsDialog', $trajet->id)
            ->assertSet('showDestinationsDialog', true)
            ->call('startAddingDestination')
            ->set('destinationForm.name', 'Thiès')
            ->set('destinationForm.tarif', 3600)
            ->call('saveDestinationForm')
            ->assertHasNoErrors()
            ->assertSet('showDestinationForm', false);

        $destination = Destination::where('trajet_id', $trajet->id)->firstOrFail();
        $this->assertSame('Thiès', $destination->name);

        $component->call('startEditingDestination', $destination->id)
            ->set('destinationForm.name', 'Thiès Ville')
            ->call('saveDestinationForm')
            ->assertHasNoErrors();

        $this->assertSame('Thiès Ville', $destination->fresh()->name);

        $component->call('deleteDestination', $destination->id);

        $this->assertDatabaseMissing('destinations', ['id' => $destination->id]);
    }

    /**
     * A trajet with one point départ and, for each given [horaire, days ahead], a départ with a bus and a
     * 06:00 pickup time at that point.
     *
     * @param  array<int, array{0: Horaire, 1: int}>  $departSpecs
     * @return array{trajet: Trajet, pointDep: PointDep, heureDeparts: array<int, HeureDepart>}
     */
    private function createTrajetWithSchedules(array $departSpecs): array
    {
        $trajet = $this->createTrajet();
        $pointDep = PointDep::create([
            'name' => 'PD '.uniqid(),
            'trajet_id' => $trajet->id,
            'heure_point_dep' => '06:00',
            'heure_point_dep_soir' => '15:00',
            'position' => 1,
        ]);

        $heureDeparts = [];
        foreach ($departSpecs as [$horaire, $daysAhead]) {
            $depart = Depart::create([
                'name' => 'DEPART '.uniqid(),
                'date' => now()->addDays($daysAhead),
                'trajet_id' => $trajet->id,
                'horaire_id' => $horaire->id,
                'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
                'closed' => false,
                'locked' => false,
                'canceled' => false,
            ]);
            $bus = $depart->buses()->create(['name' => 'Bus', 'nombre_place' => 50, 'ticket_price' => 4000, 'closed' => false]);
            $heureDeparts[] = HeureDepart::create([
                'depart_id' => $depart->id,
                'bus_id' => $bus->id,
                'point_dep_id' => $pointDep->id,
                'heureDepart' => '06:00',
                'arretBus' => 'Ancien arrêt',
            ]);
        }

        return ['trajet' => $trajet, 'pointDep' => $pointDep, 'heureDeparts' => $heureDeparts];
    }

    public function test_updating_the_schedules_applies_to_every_upcoming_depart_of_the_chosen_horaire_only(): void
    {
        $morningHoraire = Horaire::where('periode', Horaire::PERIODE_MATIN)->firstOrFail();
        $eveningHoraire = Horaire::where('periode', Horaire::PERIODE_APRES_MIDI)->firstOrFail();
        [
            'trajet' => $trajet,
            'heureDeparts' => [$firstMorning, $secondMorning, $evening, $past],
        ] = $this->createTrajetWithSchedules([[$morningHoraire, 2], [$morningHoraire, 4], [$eveningHoraire, 3], [$morningHoraire, -3]]);

        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(TrajetList::class)
            ->call('openScheduleManagement', $trajet->id)
            ->assertSet('showScheduleManagementModal', true)
            ->assertSet('scheduleManagementHoraireId', $morningHoraire->id)
            ->assertCount('scheduleManagementRows', 1)
            ->set('scheduleManagementRows.0.rendezVousSchedule', '07:30')
            ->set('scheduleManagementRows.0.rendezVousPoint', 'Nouvel arrêt')
            ->call('saveScheduleManagementRows')
            ->assertHasNoErrors();

        foreach ([$firstMorning, $secondMorning] as $updatedHeureDepart) {
            $updatedHeureDepart->refresh();
            $this->assertSame('07:30', $updatedHeureDepart->heureDepart->format('H:i'));
            $this->assertSame('Nouvel arrêt', $updatedHeureDepart->arretBus);
        }
        foreach ([$evening, $past] as $untouchedHeureDepart) {
            $untouchedHeureDepart->refresh();
            $this->assertSame('06:00', $untouchedHeureDepart->heureDepart->format('H:i'));
            $this->assertSame('Ancien arrêt', $untouchedHeureDepart->arretBus);
        }
    }

    public function test_updating_the_schedules_requires_the_update_schedules_permission(): void
    {
        $morningHoraire = Horaire::where('periode', Horaire::PERIODE_MATIN)->firstOrFail();
        ['trajet' => $trajet, 'heureDeparts' => [$heureDepart]] = $this->createTrajetWithSchedules([[$morningHoraire, 2]]);

        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(TrajetList::class)
            ->call('openScheduleManagement', $trajet->id)
            ->set('scheduleManagementRows.0.rendezVousSchedule', '07:30')
            ->call('saveScheduleManagementRows');

        $this->assertSame('06:00', $heureDepart->fresh()->heureDepart->format('H:i'));
    }
}
