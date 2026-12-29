<?php

namespace Tests\Feature\Amicale;

use App\Enums\AmicalePartnershipType;
use App\Enums\PermissionName;
use App\Livewire\Amicale\Home;
use App\Livewire\Auth\Login;
use App\Livewire\BackOffice\AmicaleList;
use App\Models\Ambassador;
use App\Models\Amicale;
use App\Models\Booking;
use App\Models\Depart;
use App\Models\Ticket;
use App\Models\Trajet;
use App\Models\User;
use App\Services\AmbassadorEarningService;
use App\Services\AmicaleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CreatesCustomersWithBookings;
use Tests\TestCase;

class AmicaleSpaceTest extends TestCase
{
    use CreatesCustomersWithBookings;
    use DatabaseTransactions;

    private function amicaleSpaceUrl(): string
    {
        return 'http://'.config('app.amicale_admin_domain').'/';
    }

    /**
     * @param  array<string, mixed>  $amicaleAttributes
     * @return array{user: User, amicale: Amicale}
     */
    private function createAmicaleWithAccount(array $amicaleAttributes = []): array
    {
        $user = User::factory()->create();
        $user->assignRole(Amicale::ACCOUNT_ROLE_NAME);
        $amicale = Amicale::factory()->create(array_merge(['user_account_id' => $user->id], $amicaleAttributes));

        return ['user' => $user, 'amicale' => $amicale];
    }

    private function createBookingOfAmicale(Amicale $amicale, bool $isPaid = true, bool $isCancelled = false): Booking
    {
        $booking = $this->createBookingOfCustomer($this->createCustomerBroughtBy(null), $isCancelled);
        $booking->forceFill(['amicale_id' => $amicale->id])->save();

        if ($isPaid) {
            $this->markBookingPaidLikeAWavePaymentFromTheMobileApp($booking);

            if (! $isCancelled) {
                app(AmbassadorEarningService::class)->recordAmicaleCommissionEarning($booking->refresh());
            }
        }

        return $booking;
    }

    /**
     * Wave payments from the mobile app give the booking its ticket but leave the `paye` flag false.
     */
    private function markBookingPaidLikeAWavePaymentFromTheMobileApp(Booking $booking): void
    {
        $ticket = new Ticket;
        $ticket->forceFill([
            'number' => random_int(1_000_000, 9_999_999_999),
            'price' => 3989,
            'payment_method' => 'wave',
            'used' => false,
            'soldBy' => 'appli_mobile',
            'soldAt' => now(),
            'expiryDate' => now()->addDays(30),
        ])->save();

        $booking->forceFill(['paye' => false])->ticket()->associate($ticket)->save();
    }

    // ---------------------------------------------------------------- access

    public function test_a_guest_is_redirected_to_login(): void
    {
        $this->get($this->amicaleSpaceUrl())->assertRedirect();
    }

    public function test_a_user_without_the_amicale_role_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create())->get($this->amicaleSpaceUrl())->assertForbidden();
    }

    public function test_an_ambassador_account_cannot_open_the_amicale_space(): void
    {
        $ambassadorUser = User::factory()->create();
        $ambassadorUser->assignRole(Ambassador::ACCOUNT_ROLE_NAME);

        $this->actingAs($ambassadorUser)->get($this->amicaleSpaceUrl())->assertForbidden();
    }

    public function test_an_amicale_account_cannot_open_the_back_office(): void
    {
        ['user' => $user] = $this->createAmicaleWithAccount();

        $this->actingAs($user)->get(route('back-office.departs.index'))->assertForbidden();
    }

    public function test_a_deactivated_amicale_is_signed_out_of_its_space(): void
    {
        ['user' => $user] = $this->createAmicaleWithAccount(['is_active' => false]);

        $this->actingAs($user)->get($this->amicaleSpaceUrl())->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ---------------------------------------------------------------- login

    public function test_an_amicale_account_signs_in_on_the_amicale_domain_and_lands_on_its_space(): void
    {
        $user = User::factory()->create(['username' => 'amicale_gaston', 'password' => Hash::make('password')]);
        $user->assignRole(Amicale::ACCOUNT_ROLE_NAME);
        Amicale::factory()->create(['user_account_id' => $user->id]);
        request()->headers->set('HOST', config('app.amicale_admin_domain'));

        Livewire::test(Login::class)
            ->set('username', 'amicale_gaston')
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('amicale.home'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_an_amicale_account_cannot_sign_in_on_the_back_office_domain(): void
    {
        $user = User::factory()->create(['username' => 'amicale_ailleurs', 'password' => Hash::make('password')]);
        $user->assignRole(Amicale::ACCOUNT_ROLE_NAME);
        Amicale::factory()->create(['user_account_id' => $user->id]);

        Livewire::test(Login::class)
            ->set('username', 'amicale_ailleurs')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors('username');

        $this->assertGuest();
    }

    public function test_a_staff_account_cannot_sign_in_on_the_amicale_domain(): void
    {
        User::factory()->create(['username' => 'staff_member', 'password' => Hash::make('password')]);
        request()->headers->set('HOST', config('app.amicale_admin_domain'));

        Livewire::test(Login::class)
            ->set('username', 'staff_member')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors('username');

        $this->assertGuest();
    }

    public function test_a_deactivated_amicale_cannot_sign_in(): void
    {
        $user = User::factory()->create(['username' => 'amicale_eteinte', 'password' => Hash::make('password')]);
        $user->assignRole(Amicale::ACCOUNT_ROLE_NAME);
        Amicale::factory()->inactive()->create(['user_account_id' => $user->id]);
        request()->headers->set('HOST', config('app.amicale_admin_domain'));

        Livewire::test(Login::class)
            ->set('username', 'amicale_eteinte')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors('username');

        $this->assertGuest();
    }

    // ---------------------------------------------------------------- balance and bookings

    public function test_the_balance_is_the_paid_bookings_times_the_commission_per_ticket(): void
    {
        ['user' => $user, 'amicale' => $amicale] = $this->createAmicaleWithAccount(['commission_per_ticket' => 250]);
        $this->createBookingOfAmicale($amicale);
        $this->createBookingOfAmicale($amicale);
        $this->createBookingOfAmicale($amicale);

        Livewire::actingAs($user)->test(Home::class)
            ->assertSeeInOrder(['Solde de votre amicale', '750', 'FCFA', 'Billets payés', '3']);
    }

    public function test_unpaid_and_cancelled_bookings_earn_nothing(): void
    {
        ['user' => $user, 'amicale' => $amicale] = $this->createAmicaleWithAccount(['commission_per_ticket' => 250]);
        $this->createBookingOfAmicale($amicale);
        $this->createBookingOfAmicale($amicale, isPaid: false);
        $this->createBookingOfAmicale($amicale, isCancelled: true);

        Livewire::actingAs($user)->test(Home::class)
            ->assertSeeInOrder(['Solde de votre amicale', '250', 'FCFA', 'Billets payés', '1']);
    }

    public function test_an_amicale_only_sees_its_own_bookings(): void
    {
        ['user' => $user, 'amicale' => $amicale] = $this->createAmicaleWithAccount(['commission_per_ticket' => 250]);
        $otherAmicale = Amicale::factory()->create();
        $ownBooking = $this->createBookingOfAmicale($amicale);
        $otherBooking = $this->createBookingOfAmicale($otherAmicale);
        $ownBooking->customer->update(['prenom' => 'Moussa', 'nom' => 'Propre']);
        $otherBooking->customer->update(['prenom' => 'Fatou', 'nom' => 'Etrangere']);

        Livewire::actingAs($user)->test(Home::class)
            ->assertSee('Moussa Propre')
            ->assertDontSee('Fatou Etrangere')
            ->assertSeeInOrder(['Solde de votre amicale', '250', 'FCFA']);
    }

    public function test_an_amicale_without_bookings_sees_a_zero_balance(): void
    {
        ['user' => $user] = $this->createAmicaleWithAccount();

        Livewire::actingAs($user)->test(Home::class)
            ->assertSeeInOrder(['Solde de votre amicale', '0', 'FCFA'])
            ->assertSee('Aucune réservation pour le moment.');
    }

    // ---------------------------------------------------------------- back office

    public function test_a_back_office_user_with_the_permission_creates_an_amicale_and_its_account(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->set('amicaleName', 'Amicale des Sciences')
            ->set('amicaleSlug', 'Amicale-Sciences')
            ->set('commissionPerTicket', 300)
            ->set('accountUsername', 'amicale.sciences')
            ->set('accountPassword', 'un-mot-de-passe')
            ->call('saveAmicale')
            ->assertHasNoErrors();

        $amicale = Amicale::where('slug', 'amicale-sciences')->firstOrFail();
        $this->assertSame(300, $amicale->commission_per_ticket);
        $this->assertTrue($amicale->userAccount->hasRole(Amicale::ACCOUNT_ROLE_NAME));
        $this->assertTrue(Hash::check('un-mot-de-passe', $amicale->userAccount->password));
    }

    public function test_a_logo_can_be_uploaded_while_creating_an_amicale(): void
    {
        Storage::fake('public');
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->set('amicaleName', 'Amicale Logo')
            ->set('amicaleSlug', 'amicale-logo-creation')
            ->set('commissionPerTicket', 300)
            ->set('newAmicaleLogoUpload', UploadedFile::fake()->image('logo.png'))
            ->set('accountUsername', 'amicale.logo.creation')
            ->set('accountPassword', 'un-mot-de-passe')
            ->call('saveAmicale')
            ->assertHasNoErrors();

        $logoPath = Amicale::where('slug', 'amicale-logo-creation')->firstOrFail()->logo_path;
        $this->assertNotNull($logoPath);
        Storage::disk('public')->assertExists($logoPath);
    }

    public function test_a_reserved_or_taken_subdomain_is_refused(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        Amicale::factory()->create(['slug' => 'deja-prise']);

        foreach (['amicales', 'deja-prise', 'Pas Valide'] as $refusedSlug) {
            Livewire::actingAs($staffUser)->test(AmicaleList::class)
                ->set('amicaleName', 'Amicale X')
                ->set('amicaleSlug', $refusedSlug)
                ->set('commissionPerTicket', 300)
                ->set('accountUsername', 'amicale.x.'.md5($refusedSlug))
                ->set('accountPassword', 'un-mot-de-passe')
                ->call('saveAmicale')
                ->assertHasErrors('amicaleSlug');
        }
    }

    public function test_a_back_office_user_without_the_permission_cannot_open_or_create_amicales(): void
    {
        $staffUser = $this->createUserWithPermissions([]);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)->assertForbidden();
    }

    public function test_the_served_trajets_of_an_amicale_can_be_changed_from_the_back_office(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        $amicale = Amicale::factory()->create();
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'MBOUR']);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditTrajets', $amicale->id)
            ->set('servedTrajetIds', [(string) $trajet->id])
            ->call('saveServedTrajets')
            ->assertHasNoErrors();

        $this->assertSame([$trajet->id], $amicale->trajets()->pluck('trajets.id')->all());
    }

    public function test_a_logo_can_be_uploaded_replaced_and_removed_from_the_back_office(): void
    {
        Storage::fake('public');
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        $amicale = Amicale::factory()->create();

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditLogo', $amicale->id)
            ->set('logoUpload', UploadedFile::fake()->image('first.png'))
            ->call('saveLogo')
            ->assertHasNoErrors();

        $firstLogoPath = $amicale->fresh()->logo_path;
        Storage::disk('public')->assertExists($firstLogoPath);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditLogo', $amicale->id)
            ->set('logoUpload', UploadedFile::fake()->image('second.jpg'))
            ->call('saveLogo');

        $secondLogoPath = $amicale->fresh()->logo_path;
        Storage::disk('public')->assertMissing($firstLogoPath);
        Storage::disk('public')->assertExists($secondLogoPath);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditLogo', $amicale->id)
            ->call('removeLogo');

        $this->assertNull($amicale->fresh()->logo_path);
        Storage::disk('public')->assertMissing($secondLogoPath);
    }

    public function test_a_logo_that_is_not_an_image_is_refused(): void
    {
        Storage::fake('public');
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        $amicale = Amicale::factory()->create();

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditLogo', $amicale->id)
            ->set('logoUpload', UploadedFile::fake()->create('logo.pdf', 100, 'application/pdf'))
            ->call('saveLogo')
            ->assertHasErrors('logoUpload');

        $this->assertNull($amicale->fresh()->logo_path);
    }

    public function test_the_departs_of_an_amicale_and_their_custom_names_can_be_changed_from_the_back_office(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        $amicale = Amicale::factory()->create();
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'MBOUR']);
        $amicale->trajets()->attach($trajet->id);
        $makeDepart = fn (): Depart => Depart::create(['name' => 'D'.uniqid(), 'date' => now()->addDays(2), 'trajet_id' => $trajet->id, 'closed' => false, 'locked' => false, 'canceled' => false, 'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS]);
        $chosenDepart = $makeDepart();
        $otherDepart = $makeDepart();

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditDeparts', $amicale->id)
            ->set("departSelections.{$chosenDepart->id}", ['enabled' => true, 'name' => 'Départ pour AREPA', 'price' => 3000])
            ->set("departSelections.{$otherDepart->id}", ['enabled' => false, 'name' => 'ignoré'])
            ->call('saveServedDeparts')
            ->assertHasNoErrors();

        $savedDeparts = $amicale->departs()->get();
        $this->assertSame([$chosenDepart->id], $savedDeparts->pluck('id')->all());
        $this->assertSame('Départ pour AREPA', $savedDeparts->first()->pivot->custom_name);
        $this->assertSame(3000, $savedDeparts->first()->pivot->special_ticket_price);
    }

    // ---------------------------------------------------------------- partnership types

    public function test_a_commission_amicale_sees_its_balance_and_commission(): void
    {
        ['user' => $user, 'amicale' => $amicale] = $this->createAmicaleWithAccount(['commission_per_ticket' => 300]);
        $this->createBookingOfAmicale($amicale);
        $this->createBookingOfAmicale($amicale);

        $this->actingAs($user)->get($this->amicaleSpaceUrl())
            ->assertOk()
            ->assertSee('Solde de votre amicale')
            ->assertSee('600')
            ->assertSee('Commission par billet');
    }

    public function test_a_bonus_amicale_balance_is_its_fixed_bonus_whatever_the_tickets_sold(): void
    {
        ['user' => $user, 'amicale' => $amicale] = $this->createAmicaleWithAccount(['partnership_type' => AmicalePartnershipType::Bonus, 'commission_per_ticket' => 0, 'bonus_amount' => 50000]);
        $this->createBookingOfAmicale($amicale);

        $this->actingAs($user)->get($this->amicaleSpaceUrl())
            ->assertOk()
            ->assertSee('Solde de votre amicale')
            ->assertSee('50 000')
            ->assertDontSee('Commission par billet');
    }

    public function test_an_amicale_with_better_conditions_only_sees_counts_and_no_balance(): void
    {
        ['user' => $user, 'amicale' => $amicale] = $this->createAmicaleWithAccount(['partnership_type' => AmicalePartnershipType::BetterConditions, 'commission_per_ticket' => 0]);
        $this->createBookingOfAmicale($amicale);
        $this->createBookingOfAmicale($amicale, isPaid: false);

        $this->actingAs($user)->get($this->amicaleSpaceUrl())
            ->assertOk()
            ->assertDontSee('Solde de votre amicale')
            ->assertDontSee('FCFA')
            ->assertSee('Réservations')
            ->assertSee('Billets payés');
    }

    public function test_the_amicale_space_lists_its_planned_departs_under_their_custom_names(): void
    {
        ['user' => $user, 'amicale' => $amicale] = $this->createAmicaleWithAccount();
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'MBOUR']);
        $makeDepart = fn (string $name, int $daysFromNow): Depart => Depart::create(['name' => $name, 'date' => now()->addDays($daysFromNow), 'trajet_id' => $trajet->id, 'closed' => false, 'locked' => false, 'canceled' => false, 'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS]);
        $chosenDepart = $makeDepart('DEPART-CHOISI-UNIQUE', 2);
        $makeDepart('DEPART-ECARTE-UNIQUE', 3);
        $makeDepart('DEPART-PASSE-UNIQUE', -2);
        app(AmicaleService::class)->syncServedDeparts($amicale, [$chosenDepart->id => ['custom_name' => 'Départ pour AREPA', 'special_ticket_price' => null]]);

        $this->actingAs($user)->get($this->amicaleSpaceUrl())
            ->assertOk()
            ->assertSee('Départs programmés')
            ->assertSee('Départ pour AREPA')
            ->assertDontSee('DEPART-ECARTE-UNIQUE')
            ->assertDontSee('DEPART-PASSE-UNIQUE');
    }

    public function test_a_back_office_user_creates_a_bonus_amicale_without_commission(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->set('amicaleName', 'Amicale Bonus')
            ->set('amicaleSlug', 'amicale-bonus')
            ->set('partnershipType', 'bonus')
            ->set('bonusAmount', 75000)
            ->set('accountUsername', 'amicale.bonus')
            ->set('accountPassword', 'un-mot-de-passe')
            ->call('saveAmicale')
            ->assertHasNoErrors();

        $amicale = Amicale::where('slug', 'amicale-bonus')->firstOrFail();
        $this->assertSame(AmicalePartnershipType::Bonus, $amicale->partnership_type);
        $this->assertSame(75000, $amicale->bonus_amount);
        $this->assertSame(0, $amicale->commission_per_ticket);
    }

    public function test_the_amount_matching_the_partnership_type_is_required_when_creating_an_amicale(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);

        foreach (['commission' => 'commissionPerTicket', 'bonus' => 'bonusAmount'] as $partnershipType => $requiredField) {
            Livewire::actingAs($staffUser)->test(AmicaleList::class)
                ->set('amicaleName', 'Amicale X')
                ->set('amicaleSlug', 'amicale-x-'.$partnershipType)
                ->set('partnershipType', $partnershipType)
                ->set('accountUsername', 'amicale.x.'.$partnershipType)
                ->set('accountPassword', 'un-mot-de-passe')
                ->call('saveAmicale')
                ->assertHasErrors($requiredField);
        }
    }

    public function test_an_invalid_special_ticket_price_is_refused(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        $amicale = Amicale::factory()->create();
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'MBOUR']);
        $amicale->trajets()->attach($trajet->id);
        $depart = Depart::create(['name' => 'D'.uniqid(), 'date' => now()->addDays(2), 'trajet_id' => $trajet->id, 'closed' => false, 'locked' => false, 'canceled' => false, 'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS]);

        foreach ([0, -500, 'abc', 100001] as $refusedPrice) {
            Livewire::actingAs($staffUser)->test(AmicaleList::class)
                ->call('openEditDeparts', $amicale->id)
                ->set("departSelections.{$depart->id}", ['enabled' => true, 'name' => null, 'price' => $refusedPrice])
                ->call('saveServedDeparts')
                ->assertHasErrors("departSelections.{$depart->id}.price");
        }

        $this->assertSame(0, $amicale->departs()->count());
    }

    public function test_a_back_office_user_edits_an_amicale_and_its_partnership_terms(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        ['user' => $accountUser, 'amicale' => $amicale] = $this->createAmicaleWithAccount(['slug' => 'amicale-a-modifier']);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditAmicale', $amicale->id)
            ->assertSet('editAmicaleName', $amicale->name)
            ->assertSet('editCommissionPerTicket', 200)
            ->set('editAmicaleName', 'Nouvelle Amicale')
            ->set('editWelcomeMessage', 'Bienvenue !')
            ->set('editPartnershipType', 'bonus')
            ->set('editBonusAmount', 40000)
            ->call('saveEditedAmicale')
            ->assertHasNoErrors();

        $amicale->refresh();
        $this->assertSame('Nouvelle Amicale', $amicale->name);
        $this->assertSame('Bienvenue !', $amicale->welcome_message);
        $this->assertSame(AmicalePartnershipType::Bonus, $amicale->partnership_type);
        $this->assertSame(40000, $amicale->bonus_amount);
        $this->assertSame(0, $amicale->commission_per_ticket);
        $this->assertSame('amicale-a-modifier', $amicale->slug);
        $this->assertSame('Nouvelle Amicale', $accountUser->fresh()->name);
    }

    public function test_editing_an_amicale_requires_the_amount_of_its_partnership_type_and_the_permission(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        $amicale = Amicale::factory()->create();

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditAmicale', $amicale->id)
            ->set('editPartnershipType', 'bonus')
            ->set('editBonusAmount', null)
            ->call('saveEditedAmicale')
            ->assertHasErrors('editBonusAmount');

        $this->assertSame(AmicalePartnershipType::Commission, $amicale->fresh()->partnership_type);

        Livewire::actingAs($this->createUserWithPermissions([]))->test(AmicaleList::class)->assertForbidden();
    }

    public function test_amicale_only_departs_can_be_given_to_an_amicale_from_the_back_office_and_show_in_its_space(): void
    {
        $staffUser = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);
        ['user' => $accountUser, 'amicale' => $amicale] = $this->createAmicaleWithAccount();
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'MBOUR']);
        $amicale->trajets()->attach($trajet->id);
        $amicaleOnlyDepart = Depart::create(['name' => 'RESERVE-AMICALE-UNIQUE', 'date' => now()->addDays(2), 'trajet_id' => $trajet->id, 'closed' => false, 'locked' => false, 'canceled' => false, 'visibilite' => Depart::VISIBILITE_AMICALE_ONLY]);

        Livewire::actingAs($staffUser)->test(AmicaleList::class)
            ->call('openEditDeparts', $amicale->id)
            ->assertSee('RESERVE-AMICALE-UNIQUE')
            ->assertSee('Amicales uniquement')
            ->set("departSelections.{$amicaleOnlyDepart->id}", ['enabled' => true, 'name' => null, 'price' => null])
            ->call('saveServedDeparts');

        $this->actingAs($accountUser)->get($this->amicaleSpaceUrl())->assertOk()->assertSee('RESERVE-AMICALE-UNIQUE');
    }
}
