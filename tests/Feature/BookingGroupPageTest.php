<?php

namespace Tests\Feature;

use App\Livewire\Website\BookingGroupShow;
use App\Manager\BookingManager;
use App\Models\AppParams;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Customer;
use App\Models\CustomerDiscount;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\HeureDepart;
use App\Models\PointDep;
use App\Models\Ticket;
use App\Models\Trajet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class BookingGroupPageTest extends TestCase
{
    use DatabaseTransactions;

    private function websiteUrl(string $path = '/'): string
    {
        return 'http://'.config('app.public_website_domain').$path;
    }

    /**
     * @return array{uuid: string, groupId: int, bookings: Collection<int, Booking>, depart: Depart}
     */
    private function createBookingGroup(bool $paid = false, bool $departPassed = false): array
    {
        $trajet = Trajet::create([
            'name' => 'Caravane '.uniqid(),
            'departure_city' => 'DAKAR',
            'arrival_city' => 'SAINT-LOUIS',
        ]);

        $depart = Depart::create([
            'name' => 'DEPART WEB '.uniqid(),
            'date' => $departPassed ? now()->subDays(2) : now()->addDays(5),
            'trajet_id' => $trajet->id,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);

        /** @var Bus $bus */
        $bus = $depart->buses()->create([
            'name' => 'Bus Web Test',
            'nombre_place' => 50,
            'ticket_price' => 4000,
            'gp_ticket_price' => 6000,
            'closed' => false,
        ]);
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
        $destination = Destination::create(['name' => 'Dakar centre', 'trajet_id' => $trajet->id]);

        $uuid = (string) Str::uuid();
        $groupId = (int) BookingManager::generateBookingGroupId();

        $bookings = collect([
            'Awa Diop' => '77'.random_int(1000000, 9999999),
            'Modou Fall' => '78'.random_int(1000000, 9999999),
        ])
            ->map(function (string $phone, string $name) use ($depart, $bus, $pointDep, $destination, $uuid, $groupId, $paid) {
                [$firstName, $lastName] = [explode(' ', $name)[0], explode(' ', $name)[1]];
                $customer = Customer::create([
                    'prenom' => $firstName,
                    'nom' => $lastName,
                    'phone_number' => $phone,
                    'last_active' => now(),
                ]);

                $ticketId = null;
                if ($paid) {
                    $ticket = (new Ticket)->forceFill([
                        'number' => random_int(1000000, 9999999),
                        'price' => 4000,
                        'soldBy' => 'test',
                        'soldAt' => now(),
                        'used' => false,
                        'canceled' => false,
                    ]);
                    $ticket->save();
                    $ticketId = $ticket->id;
                }

                return Booking::create([
                    'customer_id' => $customer->id,
                    'depart_id' => $depart->id,
                    'bus_id' => $bus->id,
                    'point_dep_id' => $pointDep->id,
                    'destination_id' => $destination->id,
                    'paye' => $paid,
                    'ticket_id' => $ticketId,
                    'group_id' => $groupId,
                    'uuid' => $uuid,
                    'booked_with_platform' => 'website',
                ]);
            });

        return ['uuid' => $uuid, 'groupId' => $groupId, 'bookings' => $bookings, 'depart' => $depart];
    }

    public function test_an_unknown_uuid_returns_404(): void
    {
        $this->get($this->websiteUrl('/reservations/'.Str::uuid()))->assertNotFound();
    }

    public function test_an_unpaid_group_shows_the_payment_buttons_and_the_non_refundable_reminder(): void
    {
        ['uuid' => $uuid] = $this->createBookingGroup(paid: false);

        $this->get($this->websiteUrl('/reservations/'.$uuid))
            ->assertStatus(200)
            ->assertSee('En attente de paiement')
            ->assertSee('Payer par Wave')
            ->assertSee('Payer par Orange Money')
            ->assertSee("n'est pas remboursable")
            ->assertSee('Awa Diop')
            ->assertDontSee('Télécharger mon ticket');
    }

    public function test_a_paid_group_shows_the_ticket_download_link(): void
    {
        ['uuid' => $uuid, 'groupId' => $groupId] = $this->createBookingGroup(paid: true);

        $this->get($this->websiteUrl('/reservations/'.$uuid))
            ->assertStatus(200)
            ->assertSee('Réservation payée')
            ->assertSee('Télécharger mon ticket')
            ->assertSee(route('tickets.group.show', $groupId), false)
            ->assertDontSee('Payer par Wave');
    }

    public function test_the_ticket_shows_the_bus_agent_number_when_set(): void
    {
        ['groupId' => $groupId, 'bookings' => $bookings] = $this->createBookingGroup(paid: true);
        $this->setDefaultAgentNumber('771112233');
        $this->addPickupSchedule($bookings->first());
        $bookings->first()->bus->update(['agent_numbers' => '770000001 / 780000002']);

        $this->get(route('tickets.group.show', $groupId))
            ->assertOk()
            ->assertSee('Contact')
            ->assertSee('770000001 / 780000002')
            ->assertDontSee('771112233');
    }

    public function test_the_ticket_falls_back_to_the_default_agent_number_when_the_bus_has_none(): void
    {
        ['groupId' => $groupId, 'bookings' => $bookings] = $this->createBookingGroup(paid: true);
        $this->setDefaultAgentNumber('771112233');
        $this->addPickupSchedule($bookings->first());
        $bookings->first()->bus->update(['agent_numbers' => null]);

        $this->get(route('tickets.group.show', $groupId))
            ->assertOk()
            ->assertSee('771112233');
    }

    private function addPickupSchedule(Booking $booking): void
    {
        HeureDepart::create([
            'depart_id' => $booking->depart_id,
            'point_dep_id' => $booking->point_dep_id,
            'bus_id' => $booking->bus_id,
            'heureDepart' => '08:00:00',
        ]);
    }

    private function setDefaultAgentNumber(string $number): void
    {
        $appParams = AppParams::first() ?? new AppParams;
        $appParams->data = array_merge($appParams->data ?? [], ['bus_agent_default_number' => $number]);
        $appParams->save();
    }

    public function test_paying_the_group_by_wave_redirects_to_the_wave_checkout(): void
    {
        Http::fake([
            'api.wave.com/*' => Http::response([
                'id' => 'cos-grp1',
                'wave_launch_url' => 'https://pay.wave.com/c/cos-grp1?a=8000',
            ], 200),
        ]);

        ['uuid' => $uuid] = $this->createBookingGroup(paid: false);

        Livewire::test(BookingGroupShow::class, ['uuid' => $uuid])
            ->call('payWithWave')
            ->assertRedirect('https://pay.wave.com/c/cos-grp1?a=8000');
    }

    public function test_the_wave_checkout_of_a_website_booking_returns_to_the_website_payment_pages(): void
    {
        Http::fake([
            'api.wave.com/*' => Http::response([
                'id' => 'cos-grp2',
                'wave_launch_url' => 'https://pay.wave.com/c/cos-grp2?a=8000',
            ], 200),
        ]);
        ['uuid' => $uuid] = $this->createBookingGroup(paid: false);

        Livewire::test(BookingGroupShow::class, ['uuid' => $uuid])->call('payWithWave');

        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://api.wave.com')
            && $request['success_url'] === route('website.bookings.payment-success', ['uuid' => $uuid])
            && $request['error_url'] === route('website.bookings.payment-error', ['uuid' => $uuid]));
    }

    public function test_the_success_page_of_a_paid_group_shows_the_success_message_and_the_ticket_download(): void
    {
        ['uuid' => $uuid, 'groupId' => $groupId] = $this->createBookingGroup(paid: true);

        $this->get(route('website.bookings.payment-success', ['uuid' => $uuid]))
            ->assertOk()
            ->assertSee('Paiement réussi')
            ->assertSee('Télécharger mon ticket')
            ->assertSee(route('tickets.group.show', $groupId), false)
            ->assertDontSee('confirmation en cours');
    }

    public function test_the_success_page_polls_while_the_wave_confirmation_has_not_arrived_yet(): void
    {
        ['uuid' => $uuid] = $this->createBookingGroup(paid: false);

        $this->get(route('website.bookings.payment-success', ['uuid' => $uuid]))
            ->assertOk()
            ->assertSee('confirmation en cours')
            ->assertSee('wire:poll.3s', false)
            ->assertDontSee('Paiement réussi');
    }

    public function test_the_error_page_explains_the_failure_and_offers_to_pay_again(): void
    {
        ['uuid' => $uuid] = $this->createBookingGroup(paid: false);

        $this->get(route('website.bookings.payment-error', ['uuid' => $uuid]))
            ->assertOk()
            ->assertSee("Le paiement n'a pas abouti", false)
            ->assertSee('Payer par Wave');
    }

    public function test_the_payment_pages_return_404_for_an_unknown_uuid(): void
    {
        $this->get(route('website.bookings.payment-success', ['uuid' => Str::uuid()]))->assertNotFound();
        $this->get(route('website.bookings.payment-error', ['uuid' => Str::uuid()]))->assertNotFound();
    }

    public function test_paying_by_orange_money_requires_the_paying_number(): void
    {
        ['uuid' => $uuid] = $this->createBookingGroup(paid: false);

        Livewire::test(BookingGroupShow::class, ['uuid' => $uuid])
            ->call('payWithOrangeMoney')
            ->assertHasErrors('orangeMoneyNumber');
    }

    public function test_a_passed_departure_cannot_be_paid(): void
    {
        ['uuid' => $uuid] = $this->createBookingGroup(paid: false, departPassed: true);

        $this->get($this->websiteUrl('/reservations/'.$uuid))
            ->assertStatus(200)
            ->assertSee('Départ passé')
            ->assertDontSee('Payer par Wave');
    }

    public function test_the_unpaid_group_page_shows_the_discount_with_its_reason_in_the_total_to_pay(): void
    {
        $group = $this->createBookingGroup();
        CustomerDiscount::factory()->create([
            'customer_id' => $group['bookings']->first()->customer_id,
            'amount' => 1000,
            'reason' => 'Bus en panne le 24/12',
        ]);

        Livewire::test(BookingGroupShow::class, ['uuid' => $group['uuid']])
            ->assertSee('Total à payer')
            ->assertSee('Réduction pour motif : Bus en panne le 24/12')
            ->assertSee('− 1 000 F')
            ->assertSee('7 000 F');
    }

    public function test_the_group_page_without_discount_shows_the_plain_total(): void
    {
        $group = $this->createBookingGroup();

        Livewire::test(BookingGroupShow::class, ['uuid' => $group['uuid']])
            ->assertSee('8 000 F')
            ->assertDontSee('Réduction pour motif :');
    }

    public function test_the_paid_group_page_shows_the_discount_that_was_deducted(): void
    {
        $group = $this->createBookingGroup(paid: true);
        $firstBooking = $group['bookings']->first();
        $firstBooking->ticket->forceFill(['price' => 3000])->save();
        CustomerDiscount::factory()->create([
            'customer_id' => $firstBooking->customer_id,
            'amount' => 1000,
            'reason' => 'Bagage endommagé',
            'used_at' => now(),
            'used_on_booking_id' => $firstBooking->id,
            'applied_amount' => 1000,
        ]);

        Livewire::test(BookingGroupShow::class, ['uuid' => $group['uuid']])
            ->assertSee('Montant payé')
            ->assertSee('Réduction pour motif : Bagage endommagé')
            ->assertDontSee('Total à payer');
    }
}
