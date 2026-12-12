<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\CreatePointDep;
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
}
