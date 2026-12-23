<?php

namespace Tests\Feature\BackOffice;

use App\Livewire\BackOffice\GlobalSearch;
use App\Livewire\BackOffice\WavePaymentsPage;
use App\Manager\BookingManager;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\PointDep;
use App\Models\Trajet;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class WavePaymentsPageTest extends TestCase
{
    use DatabaseTransactions;

    private function fakeWaveTransactions(int $departId, string $groupId): void
    {
        Http::fake([
            'api.wave.com/v1/balance' => Http::response(['amount' => 250000], 200),
            'api.wave.com/v1/transactions*' => Http::response(['items' => [
                [
                    'transaction_id' => 'T_ABC123',
                    'amount' => 3939,
                    'fee' => 39,
                    'timestamp' => '2026-12-20T10:15:00Z',
                    'name' => 'Awa Diop',
                    'mobile' => '+221771234567',
                    'client_reference' => json_encode(['type' => 'multiple_booking', 'group_id' => $groupId, 'depart_id' => $departId]),
                ],
                [
                    'transaction_id' => 'T_PAYOUT7',
                    'amount' => -20000,
                    'fee' => 200,
                    'timestamp' => '2026-12-20T12:00:00Z',
                    'name' => 'Ambassadeur',
                    'mobile' => '+221761110000',
                    'client_reference' => 'ambassador-payout-3',
                ],
                [
                    'transaction_id' => 'T_OTHER9',
                    'amount' => 5000,
                    'fee' => 50,
                    'timestamp' => '2026-12-20T11:00:00Z',
                    'name' => 'Modou Fall',
                    'mobile' => '+221781112233',
                    'client_reference' => 'not json at all',
                ],
            ]], 200),
        ]);
    }

    private function createDepart(): Depart
    {
        $trajet = Trajet::create([
            'name' => 'Trajet Wave '.uniqid(),
            'departure_city' => 'DAKAR',
            'arrival_city' => 'SAINT-LOUIS',
        ]);
        $depart = Depart::create([
            'name' => 'DEPART WAVE '.uniqid(),
            'date' => now()->addDays(2),
            'trajet_id' => $trajet->id,
            'closed' => false, 'locked' => false, 'canceled' => false,
        ]);
        $depart->buses()->create([
            'name' => 'Bus Wave', 'nombre_place' => 50, 'ticket_price' => 3900, 'gp_ticket_price' => 6000, 'closed' => false,
        ]);

        return $depart;
    }

    public function test_the_transactions_show_the_clickable_group_id_depart_id_and_customer_phone(): void
    {
        $depart = $this->createDepart();
        $this->fakeWaveTransactions($depart->id, '233214082507');

        Livewire::actingAs(User::factory()->create())
            ->test(WavePaymentsPage::class)
            ->assertSee('250 000 FCFA')
            ->assertSee('T_ABC123')
            ->assertSee('233214082507')
            ->assertSeeHtml("searchQuery: '233214082507'")
            ->assertSeeHtml("searchQuery: '771234567'")
            ->assertSeeHtml('wire:click="openDepartDialog('.$depart->id.')"')
            ->assertSee('not json at all');
    }

    public function test_the_transactions_can_be_filtered_by_group_id_or_phone_number(): void
    {
        $depart = $this->createDepart();
        $this->fakeWaveTransactions($depart->id, '233214082507');

        Livewire::actingAs(User::factory()->create())
            ->test(WavePaymentsPage::class)
            ->set('transactionSearch', '233214082507')
            ->assertSee('T_ABC123')
            ->assertDontSee('T_OTHER9')
            ->set('transactionSearch', '78 111 22 33')
            ->assertSee('T_OTHER9')
            ->assertDontSee('T_ABC123');
    }

    public function test_clicking_a_depart_id_shows_the_depart_name_trajet_and_buses(): void
    {
        $depart = $this->createDepart();
        $this->fakeWaveTransactions($depart->id, '233214082507');

        Livewire::actingAs(User::factory()->create())
            ->test(WavePaymentsPage::class)
            ->call('openDepartDialog', $depart->id)
            ->assertSet('showDepartDialog', true)
            ->assertSee($depart->name)
            ->assertSee($depart->trajet->name)
            ->assertSee('Bus Wave')
            ->assertSee('3 900')
            ->call('closeDepartDialog')
            ->assertSet('showDepartDialog', false);
    }

    public function test_an_unknown_depart_id_says_the_depart_is_not_found(): void
    {
        $this->fakeWaveTransactions(1, '233214082507');

        Livewire::actingAs(User::factory()->create())
            ->test(WavePaymentsPage::class)
            ->call('openDepartDialog', 987654321)
            ->assertSee('Départ introuvable');
    }

    public function test_the_header_search_runs_the_value_clicked_on_the_wave_page(): void
    {
        $customer = Customer::create([
            'prenom' => 'Awa',
            'nom' => 'Diop',
            'phone_number' => 771234567,
        ]);

        Livewire::actingAs(User::factory()->create())
            ->test(GlobalSearch::class)
            ->dispatch('global-search-requested', searchQuery: '771234567')
            ->assertSet('showSearchInput', true)
            ->assertSet('searchQuery', '771234567')
            ->assertSet('foundCustomerId', $customer->id)
            ->assertSet('showResultDialog', true);
    }

    public function test_the_search_matches_part_of_the_name_phone_number_or_transaction_id(): void
    {
        $depart = $this->createDepart();
        $this->fakeWaveTransactions($depart->id, '233214082507');

        Livewire::actingAs(User::factory()->create())
            ->test(WavePaymentsPage::class)
            ->set('transactionSearch', 'DIO')
            ->assertSee('T_ABC123')
            ->assertDontSee('T_OTHER9')
            ->set('transactionSearch', '71234')
            ->assertSee('T_ABC123')
            ->assertDontSee('T_OTHER9')
            ->set('transactionSearch', '+221 78 1112')
            ->assertSee('T_OTHER9')
            ->assertDontSee('T_ABC123')
            ->set('transactionSearch', 'other')
            ->assertSee('T_OTHER9')
            ->assertDontSee('T_PAYOUT7');
    }

    public function test_transactions_can_be_filtered_by_incoming_or_outgoing_amounts(): void
    {
        $depart = $this->createDepart();
        $this->fakeWaveTransactions($depart->id, '233214082507');

        Livewire::actingAs(User::factory()->create())
            ->test(WavePaymentsPage::class)
            ->assertSee('T_ABC123')
            ->assertSee('T_PAYOUT7')
            ->set('transactionDirection', 'incoming')
            ->assertSee('T_ABC123')
            ->assertSee('T_OTHER9')
            ->assertDontSee('T_PAYOUT7')
            ->set('transactionDirection', 'outgoing')
            ->assertSee('T_PAYOUT7')
            ->assertDontSee('T_ABC123')
            ->assertDontSee('T_OTHER9')
            ->set('transactionDirection', 'all')
            ->assertSee('T_PAYOUT7')
            ->assertSee('T_ABC123');
    }

    public function test_transactions_can_be_filtered_by_exact_amount_ignoring_the_sign(): void
    {
        $depart = $this->createDepart();
        $this->fakeWaveTransactions($depart->id, '233214082507');

        Livewire::actingAs(User::factory()->create())
            ->test(WavePaymentsPage::class)
            ->set('transactionAmount', '3939')
            ->assertSee('T_ABC123')
            ->assertDontSee('T_OTHER9')
            ->assertDontSee('T_PAYOUT7')
            ->set('transactionAmount', '20 000')
            ->assertSee('T_PAYOUT7')
            ->assertDontSee('T_ABC123')
            ->set('transactionDirection', 'incoming')
            ->assertDontSee('T_PAYOUT7')
            ->set('transactionAmount', '')
            ->assertSee('T_ABC123');
    }

    public function test_an_amount_search_finds_a_payment_by_what_the_customer_paid_and_a_refund_of_it(): void
    {
        Http::fake([
            'api.wave.com/v1/balance' => Http::response(['amount' => 1000], 200),
            'api.wave.com/v1/transactions*' => Http::response(['items' => [
                // Wave lists a received payment net of its fee: the customer paid 3939.
                ['transaction_id' => 'T_PAYMENT', 'amount' => '3900', 'fee' => '39', 'name' => 'Awa Diop', 'mobile' => '+221771234567'],
                ['transaction_id' => 'T_REFUND', 'amount' => '-3939', 'fee' => '0', 'name' => 'Awa Diop', 'mobile' => '+221771234567'],
                ['transaction_id' => 'T_UNRELATED', 'amount' => '3861', 'fee' => '10', 'name' => 'Modou Fall', 'mobile' => '+221781112233'],
            ]], 200),
        ]);

        Livewire::actingAs(User::factory()->create())
            ->test(WavePaymentsPage::class)
            ->set('transactionAmount', '3939')
            ->assertSee('T_PAYMENT')
            ->assertSee('T_REFUND')
            ->assertDontSee('T_UNRELATED')
            ->set('transactionAmount', '3900')
            ->assertSee('T_PAYMENT')
            ->assertDontSee('T_REFUND');
    }

    public function test_the_header_search_runs_a_group_id_clicked_on_the_wave_page(): void
    {
        $depart = $this->createDepart();
        $customer = Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => 770000000 + random_int(1, 8999999)]);
        $pointDep = PointDep::create([
            'name' => 'Gare '.uniqid(),
            'trajet_id' => $depart->trajet_id,
            'disabled' => false,
            'visibilite' => Depart::VISIBILITE_ALL_CUSTOMERS,
        ]);
        $destination = Destination::create(['name' => 'Centre', 'trajet_id' => $depart->trajet_id]);
        $groupId = BookingManager::generateBookingGroupId();
        $depart->buses()->first()->bookings()->create([
            'customer_id' => $customer->id,
            'depart_id' => $depart->id,
            'point_dep_id' => $pointDep->id,
            'destination_id' => $destination->id,
            'paye' => false,
            'group_id' => $groupId,
        ]);

        Livewire::actingAs(User::factory()->create())
            ->test(GlobalSearch::class)
            ->dispatch('global-search-requested', searchQuery: $groupId)
            ->assertSet('foundGroupId', $groupId)
            ->assertSet('showResultDialog', true);
    }
}
