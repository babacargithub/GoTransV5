<?php

namespace Tests\Feature;

use App\Enums\BookingType;
use App\Livewire\Website\StudentBooking;
use App\Manager\BookingManager;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerDiscount;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\HeureDepart;
use App\Models\Itinerary;
use App\Models\PointDep;
use App\Models\Ticket;
use App\Models\Trajet;
use App\Models\Vehicule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class StudentBookingFormTest extends TestCase
{
    use DatabaseTransactions;

    private function websiteUrl(string $path = '/'): string
    {
        return 'http://'.config('app.public_website_domain').$path;
    }

    /**
     * @return array{trajet: Trajet, depart: Depart, pointDep: PointDep}
     */
    private function createBookableDepart(): array
    {
        $trajet = Trajet::create([
            'name' => 'Caravane '.uniqid(),
            'departure_city' => 'DAKAR',
            'arrival_city' => 'SAINT-LOUIS',
        ]);

        $depart = Depart::create([
            'name' => 'DEPART WEB '.uniqid(),
            'date' => now()->addDays(5),
            'trajet_id' => $trajet->id,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);

        $bus = $depart->buses()->create([
            'name' => 'Bus Web Test',
            'nombre_place' => 50,
            'ticket_price' => 4000,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);

        // seatsLeft() counts unbooked bus_seats rows, so a bookable bus needs real seats.
        $bus->seats()->createMany(
            collect(range(1, 10))->map(fn (int $position) => [
                'booked' => false,
                'price' => 4000,
                'position_in_bus' => $position,
            ])->all()
        );

        $pointDep = PointDep::create([
            'name' => 'Gare routière '.uniqid(),
            'trajet_id' => $trajet->id,
            'disabled' => false,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
        ]);

        Destination::create([
            'name' => 'Dakar centre',
            'trajet_id' => $trajet->id,
        ]);

        return ['trajet' => $trajet, 'depart' => $depart, 'pointDep' => $pointDep];
    }

    private function fakeWaveCheckout(): void
    {
        Http::fake([
            'api.wave.com/*' => Http::response([
                'id' => 'cos-test123',
                'wave_launch_url' => 'https://pay.wave.com/c/cos-test123?a=8000',
            ], 200),
        ]);
    }

    public function test_the_booking_page_renders_the_passenger_count_selector(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        $this->get($this->websiteUrl('/reserver/'.$depart->id))
            ->assertStatus(200)
            ->assertSee('Combien de personnes souhaites-tu réserver ?')
            ->assertSee('Wave')
            ->assertSee('Orange Money')
            ->assertSee('<meta name="robots" content="noindex, follow">', false);
    }

    public function test_the_destination_preview_shows_the_farthest_destination_by_position(): void
    {
        ['trajet' => $trajet, 'depart' => $depart] = $this->createBookableDepart();

        Destination::where('trajet_id', $trajet->id)->delete();
        Destination::create(['name' => 'Tivaoune EDK', 'trajet_id' => $trajet->id, 'position' => 1]);
        Destination::create(['name' => 'DAKAR-THIES', 'trajet_id' => $trajet->id, 'position' => 9]);
        Destination::create(['name' => 'Pout', 'trajet_id' => $trajet->id, 'position' => 3]);

        $bookingComponent = Livewire::test(StudentBooking::class, ['depart' => $depart]);

        $this->assertSame('DAKAR-THIES', $bookingComponent->instance()->guessedDestinationName());
    }

    public function test_choosing_a_passenger_count_renders_that_many_rows(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 3)
            ->assertCount('passengers', 3)
            ->assertSee('Passager 1')
            ->assertSee('Passager 3');
    }

    public function test_the_passenger_count_is_capped_at_ten(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 25)
            ->assertCount('passengers', 10);
    }

    public function test_phone_number_is_validated_as_the_customer_types(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.phone_number', '123')
            ->assertHasErrors('passengers.0.phone_number')
            ->set('passengers.0.phone_number', '771234567')
            ->assertHasNoErrors('passengers.0.phone_number');
    }

    public function test_a_passenger_with_a_saved_discount_sees_it_with_its_reason_and_the_reduced_total(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();
        $customer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => '771234599', 'last_active' => now()]);
        CustomerDiscount::factory()->create(['customer_id' => $customer->id, 'amount' => 1000, 'reason' => 'Bus en panne le 24/12']);

        $form = Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 2)
            ->set('passengers.0.phone_number', '771234599')
            ->set('passengers.1.phone_number', '781234588');

        $form->assertSee('Une réduction de 1 000 CFA est accordée à ce client au prochain ticket pour motif : Bus en panne le 24/12');
        $this->assertSame(7000, $form->instance()->totalToPayAfterDiscounts());
    }

    public function test_the_summary_totals_are_laid_out_as_tickets_fees_discounts_and_total_to_pay(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();
        $customer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => '771234599', 'last_active' => now()]);
        CustomerDiscount::factory()->create(['customer_id' => $customer->id, 'amount' => 1000, 'reason' => 'Bus en panne le 24/12']);

        $form = Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 2)
            ->set('passengers.0.phone_number', '771234599')
            ->set('passengers.1.phone_number', '781234588')
            ->set('paymentMethod', 'om')
            ->set('orangeMoneyNumber', '771234500');

        $pointDepId = PointDep::where('trajet_id', $depart->trajet_id)->firstOrFail()->id;
        $form->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.1.full_name', 'Modou Fall')
            ->set('passengers.0.point_dep_id', $pointDepId)
            ->set('passengers.1.point_dep_id', $pointDepId)
            ->call('reviewBooking')
            ->assertHasNoErrors()
            ->assertSee('Prix des billets (2 × 4 000 CFA)')
            ->assertSee('Frais de paiement Orange Money (1 %)')
            ->assertSee('Réduction pour motif : Bus en panne le 24/12')
            ->assertSee('Total à payer')
            ->assertSee('7 080 CFA');

        $this->assertSame([
            'tickets_total' => 8000,
            'fees_total' => 80,
            'fees_percent' => 1,
            'discount_lines' => [['reason' => 'Bus en panne le 24/12', 'amount' => 1000]],
            'discounts_total' => 1000,
            'total_to_pay' => 7080,
        ], $form->instance()->priceBreakdown());
    }

    public function test_no_discount_is_shown_for_an_incomplete_phone_number_or_a_customer_without_discount(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();
        $customer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => '771234599', 'last_active' => now()]);
        CustomerDiscount::factory()->create(['customer_id' => $customer->id, 'amount' => 1000, 'reason' => 'Bus en panne']);

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.phone_number', '7712345')
            ->assertDontSee('Une réduction de')
            ->set('passengers.0.phone_number', '781234588')
            ->assertDontSee('Une réduction de');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function senegalMobilePrefixPhoneNumbers(): array
    {
        return [
            'prefix 70' => ['701234567'],
            'prefix 71' => ['711234567'],
            'prefix 75' => ['751234567'],
            'prefix 76' => ['761234567'],
            'prefix 77' => ['771234567'],
            'prefix 78' => ['781234567'],
        ];
    }

    #[DataProvider('senegalMobilePrefixPhoneNumbers')]
    public function test_every_senegal_mobile_prefix_is_accepted(string $phoneNumber): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.phone_number', $phoneNumber)
            ->assertHasNoErrors('passengers.0.phone_number');
    }

    public function test_an_unknown_mobile_prefix_is_rejected(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.phone_number', '731234567')
            ->assertHasErrors('passengers.0.phone_number');
    }

    public function test_full_name_is_validated_as_the_customer_types(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa')
            ->assertHasErrors('passengers.0.full_name')
            ->set('passengers.0.full_name', 'Awa Diop')
            ->assertHasNoErrors('passengers.0.full_name');
    }

    public function test_a_last_name_with_an_apostrophe_or_space_is_rejected_before_submission(): void
    {
        // The legacy backend validates the customer's last name as `alpha_num`, so the form must
        // catch "N'Diaye" / "Ba Sow" itself instead of letting confirmBooking blow up.
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', "Awa N'Diaye")
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->assertHasErrors('passengers.0.full_name')
            ->assertSet('showSummary', false);
    }

    public function test_a_backend_rejection_shows_a_form_error_and_never_leaves_the_modal_stuck(): void
    {
        $this->fakeWaveCheckout();
        ['trajet' => $trajet, 'depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        // A passenger who already has a PAID booking on this trajet -> the backend's hard
        // "déjà réservé" branch (unlike an unpaid conflict, this one still rejects outright).
        $phone = '77'.random_int(1000000, 9999999);
        $existingCustomer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => $phone, 'last_active' => now()]);
        $ticket = new Ticket;
        $ticket->number = random_int(100000000, 999999999);
        $ticket->expiryDate = now()->addDays(30);
        $ticket->soldAt = now();
        $ticket->used = true;
        $ticket->price = 4000;
        $ticket->soldBy = 'system';
        $ticket->payment_method = 'wave';
        $ticket->save();
        Booking::create([
            'customer_id' => $existingCustomer->id,
            'depart_id' => $depart->id,
            'bus_id' => $depart->buses()->first()->id,
            'point_dep_id' => $pointDep->id,
            'destination_id' => Destination::where('trajet_id', $trajet->id)->value('id'),
            'paye' => true,
            'ticket_id' => $ticket->id,
            'group_id' => (int) BookingManager::generateBookingGroupId(),
        ]);

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', $phone)
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking')
            ->assertSet('showSummary', false)
            ->assertSet('showNonRefundableWarning', false)
            ->assertSet('showUnpaidConflictModal', false)
            ->assertNoRedirect()
            ->assertSet('formError', fn ($error) => filled($error));
    }

    /**
     * @return array{trajet: Trajet, depart: Depart, pointDep: PointDep, phone: string, groupId: string, booking: Booking}
     */
    private function createUnpaidConflictingBooking(): array
    {
        ['trajet' => $trajet, 'depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        $phone = '77'.random_int(1000000, 9999999);
        $existingCustomer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => $phone, 'last_active' => now()]);
        $groupId = BookingManager::generateBookingGroupId();
        $booking = Booking::create([
            'customer_id' => $existingCustomer->id,
            'depart_id' => $depart->id,
            'bus_id' => $depart->buses()->first()->id,
            'point_dep_id' => $pointDep->id,
            'destination_id' => Destination::where('trajet_id', $trajet->id)->value('id'),
            'paye' => false,
            'group_id' => (int) $groupId,
        ]);

        return compact('trajet', 'depart', 'pointDep', 'phone', 'groupId', 'booking');
    }

    public function test_an_unpaid_existing_booking_opens_a_pay_or_replace_dialog_instead_of_rejecting(): void
    {
        ['depart' => $depart, 'pointDep' => $pointDep, 'phone' => $phone, 'groupId' => $groupId] = $this->createUnpaidConflictingBooking();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', $phone)
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking')
            ->assertSet('showSummary', false)
            ->assertSet('showNonRefundableWarning', false)
            ->assertNoRedirect()
            ->assertSet('formError', null)
            ->assertSet('showUnpaidConflictModal', true)
            ->assertSet('unpaidConflictGroupId', (string) $groupId)
            ->assertSee('Payer la réservation')
            ->assertSee('Remplacer par une nouvelle');

        $this->assertNotNull(Booking::where('group_id', $groupId)->value('uuid'));
    }

    public function test_paying_the_existing_booking_redirects_to_its_reservation_page(): void
    {
        ['depart' => $depart, 'pointDep' => $pointDep, 'phone' => $phone, 'groupId' => $groupId] = $this->createUnpaidConflictingBooking();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', $phone)
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking')
            ->call('payExistingBooking')
            ->assertRedirect(route('website.bookings.show', ['uuid' => Booking::where('group_id', $groupId)->value('uuid')]));
    }

    public function test_replacing_the_existing_booking_cancels_it_and_creates_a_new_one(): void
    {
        $this->fakeWaveCheckout();
        ['depart' => $depart, 'pointDep' => $pointDep, 'phone' => $phone, 'groupId' => $groupId, 'booking' => $oldBooking] =
            $this->createUnpaidConflictingBooking();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', $phone)
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking')
            ->assertSet('showUnpaidConflictModal', true)
            ->call('replaceWithNewBooking')
            ->assertSet('showUnpaidConflictModal', false)
            ->assertRedirect('https://pay.wave.com/c/cos-test123?a=8000');

        $this->assertSoftDeleted($oldBooking);
        $newBooking = Booking::where('depart_id', $depart->id)
            ->where('group_id', '!=', $groupId)
            ->whereHas('customer', fn ($query) => $query->where('phone_number', $phone))
            ->first();
        $this->assertNotNull($newBooking, 'The replacement booking should have been created.');
    }

    public function test_a_duplicate_phone_number_in_the_form_is_rejected(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 2)
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.1.phone_number', '771234567')
            ->assertHasErrors('passengers.1.phone_number');
    }

    public function test_changing_a_field_clears_its_stale_submission_error(): void
    {
        ['depart' => $depart] = $this->createBookableDepart();

        $component = Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->call('reviewBooking')
            ->assertHasErrors('passengers.0.full_name');

        $component->set('passengers.0.full_name', 'Awa Diop')
            ->assertHasNoErrors('passengers.0.full_name');
    }

    public function test_the_summary_reveals_the_non_refundable_warning_from_params(): void
    {
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->assertSet('showSummary', true)
            ->call('acknowledgeSummary')
            ->assertSet('showNonRefundableWarning', true)
            ->assertSee("n'est pas remboursable");
    }

    public function test_the_point_depart_choices_show_the_bus_schedule(): void
    {
        ['trajet' => $trajet, 'depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();
        $pointDep->update(['name' => 'Thies', 'arret_bus' => 'devant la mairie']);
        $bus = $depart->buses()->first();
        $bus->update(['itinerary_id' => Itinerary::create([
            'name' => 'Itinéraire',
            'trajet_id' => $trajet->id,
            'point_deps' => [$pointDep->id],
        ])->id]);
        HeureDepart::create([
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'point_dep_id' => $pointDep->id,
            'heureDepart' => '08:00',
        ]);

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->assertSee('Thies -- 8h00 devant la mairie');
    }

    public function test_a_successful_wave_booking_creates_the_bookings_with_a_shared_uuid_and_redirects_to_wave(): void
    {
        $this->fakeWaveCheckout();
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 2)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('passengers.1.full_name', 'Modou Fall')
            ->set('passengers.1.phone_number', '781234567')
            ->set('passengers.1.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking')
            ->assertRedirect('https://pay.wave.com/c/cos-test123?a=8000');

        $bookings = Booking::where('depart_id', $depart->id)->get();
        $this->assertCount(2, $bookings);
        $this->assertNotNull($bookings->first()->uuid);
        $this->assertCount(1, $bookings->pluck('uuid')->unique());
        $this->assertTrue(Customer::where('phone_number', '771234567')->exists());
    }

    public function test_a_booking_made_for_the_selected_bus_is_saved_on_that_bus_not_on_the_first_one(): void
    {
        $this->fakeWaveCheckout();
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();
        $firstBus = $depart->buses()->first();
        $airConditionedVehicule = Vehicule::create([
            'name' => 'Bus VIP Climatisé',
            'chauffeur' => 'Chauffeur Test',
            'description' => 'Bus climatisé',
            'nombre_place' => 50,
            'vehicule_type' => Vehicule::VEHICULE_TYPE_CLIMATISE,
        ]);
        $selectedBus = $depart->buses()->create([
            'name' => 'Bus Climatisé Test',
            'vehicule_id' => $airConditionedVehicule->id,
            'nombre_place' => 50,
            'ticket_price' => 5500,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);
        $selectedBus->seats()->createMany(
            collect(range(1, 10))->map(fn (int $position) => [
                'booked' => false,
                'price' => 5500,
                'position_in_bus' => $position,
            ])->all()
        );

        Livewire::withQueryParams(['bus_id' => $selectedBus->id])
            ->test(StudentBooking::class, ['depart' => $depart])
            ->assertSee('Bus VIP Climatisé')
            ->assertSee('5 500')
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking');

        $booking = Booking::where('depart_id', $depart->id)->firstOrFail();
        $this->assertSame($selectedBus->id, $booking->bus_id);
        $this->assertNotSame($firstBus->id, $booking->bus_id);

        app(BookingManager::class)->saveTicketPaymentMultipleBooking(
            $depart,
            null,
            Booking::where('group_id', $booking->group_id)->get(),
            app(LoggerInterface::class),
            'wave',
            []
        );

        $paidBooking = $booking->fresh();
        $this->assertTrue($paidBooking->hasTicket());
        $this->assertSame($selectedBus->id, $paidBooking->bus_id);
        $this->assertSame($selectedBus->id, $paidBooking->seat->bus_id);
    }

    public function test_the_wave_checkout_of_a_website_booking_returns_to_the_reservation_result_pages(): void
    {
        $this->fakeWaveCheckout();
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 2)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('passengers.1.full_name', 'Modou Fall')
            ->set('passengers.1.phone_number', '781234567')
            ->set('passengers.1.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking');

        $bookingUuid = Booking::where('depart_id', $depart->id)->firstOrFail()->uuid;
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'checkout/sessions')
            && $request['success_url'] === route('website.bookings.payment-success', ['uuid' => $bookingUuid])
            && $request['error_url'] === route('website.bookings.payment-error', ['uuid' => $bookingUuid]));
    }

    public function test_a_two_passenger_booking_is_typed_group_with_the_first_passenger_as_its_only_main_booking(): void
    {
        $this->fakeWaveCheckout();
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 2)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('passengers.1.full_name', 'Modou Fall')
            ->set('passengers.1.phone_number', '781234567')
            ->set('passengers.1.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking');

        $firstPassengerBooking = Booking::where('depart_id', $depart->id)
            ->whereHas('customer', fn ($query) => $query->where('phone_number', '771234567'))
            ->firstOrFail();
        $secondPassengerBooking = Booking::where('depart_id', $depart->id)
            ->whereHas('customer', fn ($query) => $query->where('phone_number', '781234567'))
            ->firstOrFail();

        $this->assertSame(BookingType::Group, $firstPassengerBooking->booking_type);
        $this->assertSame(BookingType::Group, $secondPassengerBooking->booking_type);
        $this->assertTrue($firstPassengerBooking->is_main_booking);
        $this->assertFalse($secondPassengerBooking->is_main_booking);
    }

    public function test_a_one_passenger_booking_is_typed_single_and_has_no_main_booking(): void
    {
        $this->fakeWaveCheckout();
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking');

        $booking = Booking::where('depart_id', $depart->id)->firstOrFail();

        $this->assertSame(BookingType::Single, $booking->booking_type);
        $this->assertFalse($booking->is_main_booking);
    }

    public function test_a_wave_gateway_error_is_shown_to_the_customer_verbatim(): void
    {
        Http::fake([
            'api.wave.com/*' => Http::response([
                'code' => 'insufficient-funds',
                'message' => "Le portefeuille marchand n'a pas assez de fonds.",
            ], 422),
            '*' => Http::response([], 500),
        ]);
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'wave')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking')
            ->assertNoRedirect()
            ->assertSet('formError', "Le portefeuille marchand n'a pas assez de fonds.");
    }

    public function test_an_orange_money_gateway_error_is_shown_to_the_customer_verbatim(): void
    {
        Http::fake([
            'api.orange-sonatel.com/oauth/token' => Http::response([
                'access_token' => 'test-token',
                'expires_in' => 3600,
            ], 200),
            'api.orange-sonatel.com/api/eWallet/v1/payments' => Http::response([
                'detail' => 'Le solde du compte Orange Money est insuffisant.',
            ], 400),
            '*' => Http::response([], 500),
        ]);
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'om')
            ->set('orangeMoneyNumber', '771234567')
            ->call('reviewBooking')
            ->call('acknowledgeSummary')
            ->call('confirmBooking')
            ->assertNoRedirect()
            ->assertSet('formError', 'Le solde du compte Orange Money est insuffisant.');
    }

    public function test_orange_money_requires_the_paying_number(): void
    {
        ['depart' => $depart, 'pointDep' => $pointDep] = $this->createBookableDepart();

        Livewire::test(StudentBooking::class, ['depart' => $depart])
            ->set('passengersCount', 1)
            ->set('passengers.0.full_name', 'Awa Diop')
            ->set('passengers.0.phone_number', '771234567')
            ->set('passengers.0.point_dep_id', $pointDep->id)
            ->set('paymentMethod', 'om')
            ->call('reviewBooking')
            ->assertHasErrors('orangeMoneyNumber')
            ->assertSet('showSummary', false);
    }

    public function test_the_caravane_page_links_to_the_booking_route(): void
    {
        ['trajet' => $trajet, 'depart' => $depart] = $this->createBookableDepart();

        $this->get($this->websiteUrl('/caravanes/'.$trajet->slug))
            ->assertStatus(200)
            ->assertSee($this->websiteUrl('/reserver/'.$depart->id), false);
    }
}
