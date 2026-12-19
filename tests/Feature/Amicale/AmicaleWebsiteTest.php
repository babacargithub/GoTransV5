<?php

namespace Tests\Feature\Amicale;

use App\Models\Amicale;
use App\Models\Depart;
use App\Models\Trajet;
use App\Services\AmicaleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AmicaleWebsiteTest extends TestCase
{
    use DatabaseTransactions;

    private function amicaleSiteUrl(string $slug, string $path = '/'): string
    {
        return 'http://'.$slug.'.'.config('app.public_website_domain').$path;
    }

    public function test_an_active_amicale_site_shows_its_name_in_the_partnership_banner(): void
    {
        $amicale = Amicale::factory()->create(['slug' => 'amicale-lettres', 'name' => 'Amicale des Lettres']);

        $this->get($this->amicaleSiteUrl('amicale-lettres'))
            ->assertOk()
            ->assertSee('En partenariat avec')
            ->assertSee('Amicale des Lettres')
            ->assertSee('data-globe-one-logo', false);
    }

    public function test_the_welcome_message_chosen_by_the_amicale_replaces_the_default_one(): void
    {
        Amicale::factory()->create(['slug' => 'amicale-droit', 'welcome_message' => 'Bienvenue aux juristes !']);

        $this->get($this->amicaleSiteUrl('amicale-droit'))
            ->assertOk()
            ->assertSee('Bienvenue aux juristes !');
    }

    public function test_links_on_an_amicale_site_stay_on_the_amicale_subdomain(): void
    {
        Amicale::factory()->create(['slug' => 'amicale-sciences']);

        $this->get($this->amicaleSiteUrl('amicale-sciences'))
            ->assertOk()
            ->assertSee($this->amicaleSiteUrl('amicale-sciences', '/yobante'), false);
    }

    public function test_www_redirects_permanently_to_the_public_domain_keeping_path_and_query(): void
    {
        $this->get('http://www.'.config('app.public_website_domain').'/yobante?utm_source=sms')
            ->assertStatus(301)
            ->assertRedirect('http://'.config('app.public_website_domain').'/yobante?utm_source=sms');
    }

    public function test_an_unknown_subdomain_answers_404(): void
    {
        $this->get($this->amicaleSiteUrl('inconnue'))->assertNotFound();
    }

    public function test_a_deactivated_amicale_site_answers_404(): void
    {
        Amicale::factory()->inactive()->create(['slug' => 'amicale-eteinte']);

        $this->get($this->amicaleSiteUrl('amicale-eteinte'))->assertNotFound();
    }

    public function test_the_public_domain_shows_no_amicale_message(): void
    {
        $this->get('http://'.config('app.public_website_domain').'/')
            ->assertOk()
            ->assertDontSee('en partenariat avec Globe One Transports');
    }

    public function test_an_amicale_site_is_kept_out_of_search_engines(): void
    {
        Amicale::factory()->create(['slug' => 'amicale-seo']);

        $this->get($this->amicaleSiteUrl('amicale-seo'))
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
    }

    public function test_the_service_creates_an_amicale_with_an_account_carrying_the_amicale_role(): void
    {
        $amicale = app(AmicaleService::class)->createAmicaleWithAdminAccount(
            ['name' => 'Amicale Test', 'slug' => 'Amicale-Test', 'welcome_message' => null, 'commission_per_ticket' => 250],
            ['username' => 'AmicaleTest', 'password' => 'secret-password'],
        );

        $this->assertSame('amicale-test', $amicale->slug);
        $this->assertTrue($amicale->userAccount->hasRole(Amicale::ACCOUNT_ROLE_NAME));
        $this->assertSame('amicaletest', $amicale->userAccount->username);
    }

    private function createTrajet(string $publicName): Trajet
    {
        return Trajet::create(['name' => $publicName.uniqid(), 'public_name' => $publicName, 'departure_city' => 'DAKAR', 'arrival_city' => 'MBOUR']);
    }

    public function test_an_amicale_restricted_to_some_trajets_only_lists_those(): void
    {
        $servedTrajet = $this->createTrajet('Trajet-Servi-Unique');
        $hiddenTrajet = $this->createTrajet('Trajet-Cache-Unique');
        $amicale = Amicale::factory()->create(['slug' => 'amicale-filtree']);
        $amicale->trajets()->attach($servedTrajet->id);

        $this->get($this->amicaleSiteUrl('amicale-filtree'))
            ->assertOk()
            ->assertSee('Trajet-Servi-Unique')
            ->assertDontSee('Trajet-Cache-Unique');

        $this->get('http://'.config('app.public_website_domain').'/')
            ->assertSee('Trajet-Servi-Unique')
            ->assertSee('Trajet-Cache-Unique');
    }

    public function test_an_amicale_without_chosen_trajets_lists_all_of_them(): void
    {
        $this->createTrajet('Trajet-Libre-Unique');
        Amicale::factory()->create(['slug' => 'amicale-libre']);

        $this->get($this->amicaleSiteUrl('amicale-libre'))->assertSee('Trajet-Libre-Unique');
    }

    public function test_the_page_of_a_trajet_the_amicale_does_not_serve_answers_404(): void
    {
        $servedTrajet = $this->createTrajet('Servi');
        $hiddenTrajet = $this->createTrajet('Cache');
        Amicale::factory()->create(['slug' => 'amicale-404'])->trajets()->attach($servedTrajet->id);

        $this->get($this->amicaleSiteUrl('amicale-404', '/caravanes/'.$servedTrajet->slug))->assertOk();
        $this->get($this->amicaleSiteUrl('amicale-404', '/caravanes/'.$hiddenTrajet->slug))->assertNotFound();
    }

    public function test_booking_a_depart_of_a_trajet_the_amicale_does_not_serve_answers_404(): void
    {
        $servedTrajet = $this->createTrajet('Servi');
        $hiddenTrajet = $this->createTrajet('Cache');
        $hiddenDepart = Depart::create(['name' => 'DEPART CACHE', 'date' => now()->addDays(3), 'trajet_id' => $hiddenTrajet->id, 'closed' => false, 'locked' => false, 'canceled' => false]);
        Amicale::factory()->create(['slug' => 'amicale-resa'])->trajets()->attach($servedTrajet->id);

        $this->get($this->amicaleSiteUrl('amicale-resa', '/reserver/'.$hiddenDepart->id))->assertNotFound();
    }

    public function test_an_amicale_site_shows_the_amicale_logo_when_it_has_one(): void
    {
        Amicale::factory()->create(['slug' => 'amicale-logo', 'logo_path' => 'amicale-logos/logo.png']);
        Amicale::factory()->create(['slug' => 'amicale-sans-logo']);

        $this->get($this->amicaleSiteUrl('amicale-logo'))
            ->assertOk()
            ->assertSee('data-amicale-logo', false)
            ->assertSee('storage/amicale-logos/logo.png', false);

        $this->get($this->amicaleSiteUrl('amicale-sans-logo'))
            ->assertOk()
            ->assertDontSee('data-amicale-logo', false);
    }

    private function createUpcomingDepart(Trajet $trajet, string $name, int $visibility = Depart::VISIBILITE_ALL_CUSTOMERS): Depart
    {
        return Depart::create([
            'name' => $name,
            'date' => now()->addDays(3),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
            'visibilite' => $visibility,
        ]);
    }

    public function test_an_amicale_with_chosen_departs_only_lists_those_under_its_own_names(): void
    {
        $trajet = $this->createTrajet('Trajet-Departs');
        $chosenDepart = $this->createUpcomingDepart($trajet, 'MATIN-CHOISI-UNIQUE');
        $this->createUpcomingDepart($trajet, 'SOIR-ECARTE-UNIQUE');
        $amicale = Amicale::factory()->create(['slug' => 'amicale-departs']);
        app(AmicaleService::class)->syncServedDeparts($amicale, [$chosenDepart->id => ['custom_name' => 'Départ UGB pour AREPA', 'special_ticket_price' => null]]);

        $this->get($this->amicaleSiteUrl('amicale-departs', '/caravanes/'.$trajet->slug))
            ->assertOk()
            ->assertSee('Départ UGB pour AREPA')
            ->assertDontSee('MATIN-CHOISI-UNIQUE')
            ->assertDontSee('SOIR-ECARTE-UNIQUE');

        $this->get('http://'.config('app.public_website_domain').'/caravanes/'.$trajet->slug)
            ->assertSee('MATIN-CHOISI-UNIQUE')
            ->assertSee('SOIR-ECARTE-UNIQUE')
            ->assertDontSee('Départ UGB pour AREPA');
    }

    public function test_a_chosen_depart_without_custom_name_keeps_its_own_name_and_unchosen_departs_never_show(): void
    {
        $restrictedTrajet = $this->createTrajet('Trajet-Restreint');
        $freeTrajet = $this->createTrajet('Trajet-Libre');
        $keptNameDepart = $this->createUpcomingDepart($restrictedTrajet, 'NOM-CONSERVE-UNIQUE');
        $this->createUpcomingDepart($freeTrajet, 'DEPART-LIBRE-UNIQUE');
        $amicale = Amicale::factory()->create(['slug' => 'amicale-mixte']);
        app(AmicaleService::class)->syncServedDeparts($amicale, [$keptNameDepart->id => ['custom_name' => null, 'special_ticket_price' => null]]);

        $this->get($this->amicaleSiteUrl('amicale-mixte', '/caravanes/'.$restrictedTrajet->slug))->assertSee('NOM-CONSERVE-UNIQUE');
        $this->get($this->amicaleSiteUrl('amicale-mixte', '/caravanes/'.$freeTrajet->slug))->assertDontSee('DEPART-LIBRE-UNIQUE');
    }

    public function test_booking_a_depart_the_amicale_did_not_choose_answers_404(): void
    {
        $trajet = $this->createTrajet('Trajet-Resa');
        $chosenDepart = $this->createUpcomingDepart($trajet, 'CHOISI');
        $chosenDepart->buses()->create(['name' => 'Bus', 'nombre_place' => 50, 'ticket_price' => 4000, 'gp_ticket_price' => 6000, 'closed' => false]);
        $otherDepart = $this->createUpcomingDepart($trajet, 'AUTRE');
        $amicale = Amicale::factory()->create(['slug' => 'amicale-resa-depart']);
        app(AmicaleService::class)->syncServedDeparts($amicale, [$chosenDepart->id => ['custom_name' => null, 'special_ticket_price' => null]]);

        $this->get($this->amicaleSiteUrl('amicale-resa-depart', '/reserver/'.$chosenDepart->id))->assertOk();
        $this->get($this->amicaleSiteUrl('amicale-resa-depart', '/reserver/'.$otherDepart->id))->assertNotFound();
    }

    public function test_an_amicale_only_depart_is_listed_only_on_the_sites_of_the_amicales_it_was_given_to(): void
    {
        $trajet = $this->createTrajet('Trajet-Amicale-Only');
        $this->createUpcomingDepart($trajet, 'DEPART-PUBLIC-UNIQUE');
        $amicaleOnlyDepart = $this->createUpcomingDepart($trajet, 'DEPART-MEMBRES-UNIQUE', Depart::VISIBILITE_AMICALE_ONLY);
        $givenAmicale = Amicale::factory()->create(['slug' => 'amicale-donnee']);
        Amicale::factory()->create(['slug' => 'amicale-autre']);
        app(AmicaleService::class)->syncServedDeparts($givenAmicale, [$amicaleOnlyDepart->id => ['custom_name' => null, 'special_ticket_price' => null]]);
        $caravanePath = '/caravanes/'.$trajet->slug;

        // The amicale it was given to sees it, and only it: the regular départ was not given to that amicale.
        $this->get($this->amicaleSiteUrl('amicale-donnee', $caravanePath))
            ->assertOk()
            ->assertSee('DEPART-MEMBRES-UNIQUE')
            ->assertDontSee('DEPART-PUBLIC-UNIQUE');

        $this->get($this->amicaleSiteUrl('amicale-autre', $caravanePath))
            ->assertDontSee('DEPART-PUBLIC-UNIQUE')
            ->assertDontSee('DEPART-MEMBRES-UNIQUE');

        $this->get('http://'.config('app.public_website_domain').$caravanePath)
            ->assertSee('DEPART-PUBLIC-UNIQUE')
            ->assertDontSee('DEPART-MEMBRES-UNIQUE');
    }

    public function test_an_amicale_only_depart_can_only_be_booked_from_the_site_of_an_amicale_it_was_given_to(): void
    {
        $trajet = $this->createTrajet('Trajet-Reservation-Membres');
        $amicaleOnlyDepart = $this->createUpcomingDepart($trajet, 'MEMBRES', Depart::VISIBILITE_AMICALE_ONLY);
        $amicaleOnlyDepart->buses()->create(['name' => 'Bus', 'nombre_place' => 50, 'ticket_price' => 4000, 'gp_ticket_price' => 6000, 'closed' => false]);
        $givenAmicale = Amicale::factory()->create(['slug' => 'amicale-reservante']);
        Amicale::factory()->create(['slug' => 'amicale-exclue']);
        app(AmicaleService::class)->syncServedDeparts($givenAmicale, [$amicaleOnlyDepart->id => ['custom_name' => null, 'special_ticket_price' => null]]);
        $bookingPath = '/reserver/'.$amicaleOnlyDepart->id;

        $this->get($this->amicaleSiteUrl('amicale-reservante', $bookingPath))->assertOk();
        $this->get($this->amicaleSiteUrl('amicale-exclue', $bookingPath))->assertNotFound();
        $this->get('http://'.config('app.public_website_domain').$bookingPath)->assertNotFound();
    }

    public function test_an_amicale_site_lists_regular_and_amicale_only_departs_only_when_they_were_given_to_it(): void
    {
        $trajet = $this->createTrajet('Trajet-Mixte-Donne');
        $givenRegularDepart = $this->createUpcomingDepart($trajet, 'REGULIER-DONNE-UNIQUE');
        $this->createUpcomingDepart($trajet, 'REGULIER-NON-DONNE-UNIQUE');
        $givenAmicaleOnlyDepart = $this->createUpcomingDepart($trajet, 'RESERVE-DONNE-UNIQUE', Depart::VISIBILITE_AMICALE_ONLY);
        $amicale = Amicale::factory()->create(['slug' => 'amicale-mixte-donnee']);
        $noSpecialSettings = ['custom_name' => null, 'special_ticket_price' => null];
        app(AmicaleService::class)->syncServedDeparts($amicale, [$givenRegularDepart->id => $noSpecialSettings, $givenAmicaleOnlyDepart->id => $noSpecialSettings]);

        $this->get($this->amicaleSiteUrl('amicale-mixte-donnee', '/caravanes/'.$trajet->slug))
            ->assertSee('REGULIER-DONNE-UNIQUE')
            ->assertSee('RESERVE-DONNE-UNIQUE')
            ->assertDontSee('REGULIER-NON-DONNE-UNIQUE');
    }
}
