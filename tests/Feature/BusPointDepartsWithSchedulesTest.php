<?php

namespace Tests\Feature;

use App\Models\Bus;
use App\Models\Depart;
use App\Models\HeureDepart;
use App\Models\Itinerary;
use App\Models\PointDep;
use App\Models\Trajet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class BusPointDepartsWithSchedulesTest extends TestCase
{
    use DatabaseTransactions;

    private Trajet $trajet;

    private Depart $depart;

    private PointDep $thiesPointDep;

    private PointDep $kaolackPointDep;

    private Bus $bus;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $this->depart = Depart::create([
            'name' => 'DEPART '.uniqid(),
            'date' => now()->addDays(3),
            'trajet_id' => $this->trajet->id,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
        $this->thiesPointDep = PointDep::create(['name' => 'Thies', 'trajet_id' => $this->trajet->id, 'arret_bus' => 'devant la mairie', 'position' => 1]);
        $this->kaolackPointDep = PointDep::create(['name' => 'Kaolack', 'trajet_id' => $this->trajet->id, 'position' => 2]);

        $itinerary = Itinerary::create([
            'name' => 'Itinéraire',
            'trajet_id' => $this->trajet->id,
            'point_deps' => [$this->thiesPointDep->id, $this->kaolackPointDep->id],
        ]);
        $this->bus = $this->depart->buses()->create([
            'name' => 'Bus',
            'nombre_place' => 50,
            'ticket_price' => 4000,
            'closed' => false,
            'itinerary_id' => $itinerary->id,
        ]);
    }

    private function addScheduleRow(PointDep $pointDep, string $time, ?int $busId): void
    {
        HeureDepart::create([
            'depart_id' => $this->depart->id,
            'bus_id' => $busId,
            'point_dep_id' => $pointDep->id,
            'heureDepart' => $time,
        ]);
    }

    public function test_point_departs_are_formatted_with_their_bus_schedule_using_h_as_separator(): void
    {
        $this->addScheduleRow($this->thiesPointDep, '08:00', $this->bus->id);
        $this->addScheduleRow($this->kaolackPointDep, '10:30', $this->bus->id);

        $this->assertSame(
            [$this->thiesPointDep->id => 'Thies -- 8h00', $this->kaolackPointDep->id => 'Kaolack -- 10h30'],
            $this->bus->fresh()->pointDepartsWithSchedules()->all()
        );
    }

    public function test_the_bus_stop_is_appended_only_when_requested(): void
    {
        $this->addScheduleRow($this->thiesPointDep, '08:00', $this->bus->id);
        $this->addScheduleRow($this->kaolackPointDep, '10:30', $this->bus->id);

        $this->assertSame(
            [$this->thiesPointDep->id => 'Thies -- 8h00 devant la mairie', $this->kaolackPointDep->id => 'Kaolack -- 10h30'],
            $this->bus->fresh()->pointDepartsWithSchedules(include_arret_bus: true)->all()
        );
    }

    public function test_it_falls_back_to_the_depart_wide_schedule_when_the_bus_has_none(): void
    {
        $this->addScheduleRow($this->thiesPointDep, '07:45', null);

        $this->assertSame('Thies -- 7h45', $this->bus->fresh()->pointDepartsWithSchedules()->get($this->thiesPointDep->id));
    }

    public function test_a_point_depart_without_schedule_is_listed_by_name_and_a_disabled_one_is_left_out(): void
    {
        $this->kaolackPointDep->update(['disabled' => true]);

        $this->assertSame(
            [$this->thiesPointDep->id => 'Thies'],
            $this->bus->fresh()->pointDepartsWithSchedules()->all()
        );
    }
}
