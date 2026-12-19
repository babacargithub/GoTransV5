<?php

namespace Tests\Feature\Amicale;

use App\Manager\TicketManager;
use App\Models\Amicale;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Depart;
use App\Models\Trajet;
use App\Services\AmicaleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AmicaleSpecialTicketPriceTest extends TestCase
{
    use DatabaseTransactions;

    private const STANDARD_PRICE = 4000;

    private const SPECIAL_PRICE = 3000;

    private function createDepartWithBus(): array
    {
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'public_name' => 'Trajet-Prix-'.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'MBOUR']);
        $depart = Depart::create(['name' => 'DEPART-PRIX', 'date' => now()->addDays(3), 'trajet_id' => $trajet->id, 'closed' => false, 'locked' => false, 'canceled' => false, 'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS]);
        $bus = $depart->buses()->create(['name' => 'Bus', 'nombre_place' => 50, 'ticket_price' => self::STANDARD_PRICE, 'gp_ticket_price' => 6000, 'closed' => false]);

        return [$trajet, $depart, $bus];
    }

    private function makeBooking(Depart $depart, Bus $bus, ?Amicale $amicale): Booking
    {
        return (new Booking)->forceFill(['depart_id' => $depart->id, 'bus_id' => $bus->id, 'amicale_id' => $amicale?->id]);
    }

    public function test_a_booking_made_on_an_amicale_site_pays_the_special_price_of_its_depart_plus_fees(): void
    {
        [, $depart, $bus] = $this->createDepartWithBus();
        $amicale = Amicale::factory()->create();
        app(AmicaleService::class)->syncServedDeparts($amicale, [$depart->id => ['custom_name' => null, 'special_ticket_price' => self::SPECIAL_PRICE]]);
        $ticketManager = app(TicketManager::class);
        $amicaleBooking = $this->makeBooking($depart, $bus, $amicale);

        $this->assertSame(self::SPECIAL_PRICE, $ticketManager->calculateTicketPriceForBooking($amicaleBooking));
        $this->assertSame((int) (self::SPECIAL_PRICE * 1.01), $ticketManager->calculateTicketPriceForBooking($amicaleBooking, 'wave'));
    }

    public function test_other_bookings_keep_the_standard_price(): void
    {
        [, $depart, $bus] = $this->createDepartWithBus();
        $amicaleWithPrice = Amicale::factory()->create();
        $amicaleWithoutPrice = Amicale::factory()->create();
        app(AmicaleService::class)->syncServedDeparts($amicaleWithPrice, [$depart->id => ['custom_name' => null, 'special_ticket_price' => self::SPECIAL_PRICE]]);
        app(AmicaleService::class)->syncServedDeparts($amicaleWithoutPrice, [$depart->id => ['custom_name' => null, 'special_ticket_price' => null]]);
        $ticketManager = app(TicketManager::class);

        $this->assertSame(self::STANDARD_PRICE, $ticketManager->calculateTicketPriceForBooking($this->makeBooking($depart, $bus, null)));
        $this->assertSame(self::STANDARD_PRICE, $ticketManager->calculateTicketPriceForBooking($this->makeBooking($depart, $bus, $amicaleWithoutPrice)));
    }

    public function test_the_special_price_only_applies_to_its_own_depart(): void
    {
        [$trajet, $depart, $bus] = $this->createDepartWithBus();
        $otherDepart = Depart::create(['name' => 'AUTRE', 'date' => now()->addDays(4), 'trajet_id' => $trajet->id, 'closed' => false, 'locked' => false, 'canceled' => false, 'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS]);
        $otherBus = $otherDepart->buses()->create(['name' => 'Bus', 'nombre_place' => 50, 'ticket_price' => self::STANDARD_PRICE, 'gp_ticket_price' => 6000, 'closed' => false]);
        $amicale = Amicale::factory()->create();
        app(AmicaleService::class)->syncServedDeparts($amicale, [
            $depart->id => ['custom_name' => null, 'special_ticket_price' => self::SPECIAL_PRICE],
            $otherDepart->id => ['custom_name' => null, 'special_ticket_price' => null],
        ]);

        $this->assertSame(self::STANDARD_PRICE, app(TicketManager::class)->calculateTicketPriceForBooking($this->makeBooking($otherDepart, $otherBus, $amicale)));
    }

    public function test_the_amicale_site_shows_the_special_price_and_the_main_site_the_standard_one(): void
    {
        [$trajet, $depart] = $this->createDepartWithBus();
        $amicale = Amicale::factory()->create(['slug' => 'amicale-prix']);
        app(AmicaleService::class)->syncServedDeparts($amicale, [$depart->id => ['custom_name' => null, 'special_ticket_price' => self::SPECIAL_PRICE]]);

        $this->get('http://amicale-prix.'.config('app.public_website_domain').'/caravanes/'.$trajet->slug)
            ->assertOk()
            ->assertSee('3 000')
            ->assertDontSee('4 000');

        $this->get('http://'.config('app.public_website_domain').'/caravanes/'.$trajet->slug)
            ->assertSee('4 000')
            ->assertDontSee('3 000');
    }
}
