<?php

namespace Tests\Feature;

use App\Enums\OrangeMoneyRefundStatus;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\BusBookings;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\HeureDepart;
use App\Models\OrangeMoneyRefund;
use App\Models\PointDep;
use App\Models\Ticket;
use App\Models\Trajet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class OrangeMoneyRefundTest extends TestCase
{
    use DatabaseTransactions;

    private const TICKET_PRICE = 4000;

    private const PAYER_PHONE_NUMBER = '771234567';

    /** @var array<int, array<string, mixed>> */
    private array $merchantPayments = [];

    /** @var array<int, array<string, mixed>> */
    private array $cashIns = [];

    private string $originalPaymentStatus = 'SUCCESS';

    /** HTTP status of the cash-in call, or null to simulate a timeout. */
    private ?int $cashInHttpStatus = 200;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        $this->booking = $this->createOrangeMoneyPaidBooking();
        $this->merchantPayments = [$this->merchantPayment('MP-1', self::TICKET_PRICE)];

        config(['app.om_refunds_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response(['access_token' => 'test-token']);
            }
            if (str_ends_with($request->url(), '/status')) {
                return Http::response(['status' => $this->originalPaymentStatus]);
            }
            if (str_ends_with($request->url(), '/cashins')) {
                return $this->cashInHttpStatus === null
                    ? Http::failedConnection()
                    : Http::response(['status' => 'SUCCESS', 'transactionId' => 'CI-NEW'], $this->cashInHttpStatus);
            }

            if ((int) $request['page'] > 0) {
                return Http::response([]);
            }

            return Http::response($request['type'] === 'CASHIN' ? $this->cashIns : $this->merchantPayments);
        });
    }

    private function createOrangeMoneyPaidBooking(): Booking
    {
        $trajet = Trajet::create(['name' => 'Caravane '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $depart = Depart::create([
            'name' => 'DEPART OM REFUND '.uniqid(),
            'date' => now()->addDays(5),
            'trajet_id' => $trajet->id,
            'closed' => false,
            'locked' => false,
            'canceled' => false,
        ]);
        $bus = $depart->buses()->create(['name' => 'Bus OM', 'nombre_place' => 50, 'ticket_price' => self::TICKET_PRICE, 'gp_ticket_price' => 6000, 'closed' => false]);
        $ticket = new Ticket;
        $ticket->forceFill([
            'number' => random_int(1_000_000, 9_999_999_999),
            'price' => self::TICKET_PRICE,
            'payment_method' => 'om',
            'used' => false,
            'soldBy' => 'system',
            'soldAt' => now(),
            'expiryDate' => now()->addDays(30),
        ])->save();

        $pointDep = PointDep::create(['name' => 'Gare '.uniqid(), 'trajet_id' => $trajet->id]);
        HeureDepart::create(['depart_id' => $depart->id, 'bus_id' => $bus->id, 'point_dep_id' => $pointDep->id, 'heureDepart' => '07:30']);

        return Booking::create([
            'customer_id' => Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => fake()->unique()->numerify('77#######'), 'last_active' => now()])->id,
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'point_dep_id' => $pointDep->id,
            'destination_id' => Destination::create(['name' => 'Dakar centre', 'trajet_id' => $trajet->id])->id,
            'ticket_id' => $ticket->id,
            'paye' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function merchantPayment(string $transactionId, int $amount): array
    {
        return [
            'transactionId' => $transactionId,
            'status' => 'ACCEPTED',
            'amount' => ['value' => $amount, 'unit' => 'XOF'],
            'customer' => ['id' => self::PAYER_PHONE_NUMBER],
            'metadata' => ['booking_id' => (string) $this->booking->id],
            'createdAt' => now()->subHour()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, string>  $metadata
     * @return array<string, mixed>
     */
    private function cashIn(string $reference, array $metadata = [], string $status = 'SUCCESS'): array
    {
        return [
            'transactionId' => 'CI-OLD',
            'status' => $status,
            'reference' => $reference,
            'amount' => ['value' => self::TICKET_PRICE, 'unit' => 'XOF'],
            'customer' => ['id' => self::PAYER_PHONE_NUMBER],
            'metadata' => $metadata,
            'createdAt' => now()->subMinutes(10)->toIso8601String(),
        ];
    }

    private function requestRefund(): TestResponse
    {
        return $this->actingAs($this->createUserWithFullAccess(), 'sanctum')
            ->postJson("/api/bookings/{$this->booking->id}/refund");
    }

    private function assertCashInsSent(int $expectedCount): void
    {
        $this->assertCount($expectedCount, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/cashins')));
    }

    private function assertRefusedWithoutSendingMoney(string $messageFragment): void
    {
        $response = $this->requestRefund()->assertUnprocessable();

        $this->assertStringContainsString($messageFragment, $response->json('message'));
        $this->assertCashInsSent(0);
        $this->assertNotSoftDeleted($this->booking);
    }

    public function test_confirmed_refund_sends_the_ticket_price_to_the_payer_with_traceable_metadata_and_cancels_the_booking(): void
    {
        $this->requestRefund()->assertOk();

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/cashins')
            && $request['customer']['id'] === self::PAYER_PHONE_NUMBER
            && $request['amount']['value'] === self::TICKET_PRICE
            && $request['metadata']['refund_booking_id'] === (string) $this->booking->id
            && $request['metadata']['refund_original_transaction_id'] === 'MP-1'
            && $request['reference'] === "refund-booking-{$this->booking->id}-ticket-{$this->booking->ticket_id}");
        $this->assertDatabaseHas('orange_money_refunds', ['booking_id' => $this->booking->id, 'status' => 'succeeded', 'cash_in_transaction_id' => 'CI-NEW']);
        $this->assertSoftDeleted($this->booking);
    }

    public function test_refund_already_at_orange_but_not_saved_here_is_recorded_without_sending_again(): void
    {
        $this->cashIns = [$this->cashIn('some-other-reference', ['type' => 'ticket_refund', 'refund_ticket_id' => (string) $this->booking->ticket_id, 'refund_booking_id' => (string) $this->booking->id])];

        $this->requestRefund()->assertOk();

        $this->assertCashInsSent(0);
        $this->assertDatabaseHas('orange_money_refunds', ['booking_id' => $this->booking->id, 'status' => 'succeeded', 'cash_in_transaction_id' => 'CI-OLD']);
        $this->assertSoftDeleted($this->booking);
    }

    public function test_unidentified_cash_in_to_the_payer_since_the_payment_blocks_the_refund(): void
    {
        $this->cashIns = [$this->cashIn('manual-send')];

        $this->assertRefusedWithoutSendingMoney('existe depuis ce paiement');
    }

    public function test_failed_cash_in_does_not_block_the_refund(): void
    {
        $this->cashIns = [$this->cashIn('manual-send', status: 'FAILED')];

        $this->requestRefund()->assertOk();

        $this->assertCashInsSent(1);
    }

    public function test_payment_whose_money_was_not_received_is_refused(): void
    {
        $this->originalPaymentStatus = 'INITIATED';

        $this->assertRefusedWithoutSendingMoney('Aucun paiement Orange Money reçu');
    }

    public function test_two_received_payments_for_the_booking_are_refused(): void
    {
        $this->merchantPayments[] = $this->merchantPayment('MP-2', self::TICKET_PRICE);

        $this->assertRefusedWithoutSendingMoney('Plusieurs paiements');
    }

    public function test_refund_cannot_exceed_what_remains_of_the_original_payment(): void
    {
        OrangeMoneyRefund::factory()->create(['original_transaction_id' => 'MP-1', 'status' => OrangeMoneyRefundStatus::Succeeded]);

        $this->assertRefusedWithoutSendingMoney('dépasse ce qui reste');
    }

    public function test_timeout_leaves_the_refund_to_check_and_a_second_click_sends_nothing(): void
    {
        $this->cashInHttpStatus = null;
        $this->requestRefund()->assertUnprocessable();
        $this->cashInHttpStatus = 200;

        $this->requestRefund()->assertUnprocessable();

        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/cashins')));
        $this->assertDatabaseHas('orange_money_refunds', ['booking_id' => $this->booking->id, 'status' => 'to_check']);
        $this->assertNotSoftDeleted($this->booking);
    }

    public function test_clearly_rejected_refund_can_be_attempted_again(): void
    {
        $this->cashInHttpStatus = 400;
        $this->requestRefund()->assertUnprocessable();
        $this->assertDatabaseHas('orange_money_refunds', ['booking_id' => $this->booking->id, 'status' => 'failed']);
        $this->cashInHttpStatus = 200;

        $this->requestRefund()->assertOk();

        $this->assertSoftDeleted($this->booking);
    }

    public function test_refund_is_refused_while_another_one_is_running(): void
    {
        Cache::lock('orange-money-refund', 60)->get();

        $this->assertRefusedWithoutSendingMoney('en cours');
    }

    public function test_user_without_the_refund_permission_cannot_send_money(): void
    {
        $this->actingAs($this->createUserWithPermissions([PermissionName::CancelPaidBooking]), 'sanctum')
            ->postJson("/api/bookings/{$this->booking->id}/refund")
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_back_office_shows_the_orange_money_refund_result(): void
    {
        Livewire::actingAs($this->createUserWithFullAccess())
            ->test(BusBookings::class, ['bus' => Bus::findOrFail($this->booking->bus_id)])
            ->assertSee('Rembourser')
            ->call('askToConfirmRefund', $this->booking->id)
            ->call('confirmPendingAction')
            ->assertSet('flashStatusMessage', 'Remboursement Orange Money de 4000 F envoyé au 771234567. Réservation annulée.');
    }

    public function test_nothing_is_sent_when_refunds_are_disabled(): void
    {
        config(['app.om_refunds_enabled' => false]);

        $this->assertRefusedWithoutSendingMoney('désactivés');
    }

    public function test_past_depart_is_not_refunded_automatically(): void
    {
        $this->booking->depart->update(['date' => now()->subDay()]);

        $this->assertRefusedWithoutSendingMoney('départ est passé');
    }

    public function test_manual_send_to_the_payer_written_with_the_country_code_is_still_detected(): void
    {
        $this->cashIns = [[...$this->cashIn('manual-send'), 'customer' => ['id' => '+221'.self::PAYER_PHONE_NUMBER]]];

        $this->assertRefusedWithoutSendingMoney('existe depuis ce paiement');
    }

    public function test_pending_refund_left_by_a_crash_is_never_sent_again(): void
    {
        OrangeMoneyRefund::factory()->create(['booking_id' => $this->booking->id, 'ticket_id' => $this->booking->ticket_id]);

        $this->assertRefusedWithoutSendingMoney('à vérifier');
    }

    public function test_cash_in_history_is_not_read_further_once_the_refund_is_found(): void
    {
        $this->cashIns = [$this->cashIn("refund-booking-{$this->booking->id}-ticket-{$this->booking->ticket_id}")];

        $this->requestRefund()->assertOk();

        $this->assertCount(1, $this->recordedCashInHistoryRequests());
        $this->assertCashInsSent(0);
    }

    public function test_cash_in_history_is_not_read_further_than_the_booking(): void
    {
        $this->cashIns = [[...$this->cashIn('old-withdrawal'), 'createdAt' => now()->subMonth()->toIso8601String()]];

        $this->requestRefund()->assertOk();

        $this->assertCount(1, $this->recordedCashInHistoryRequests());
        $this->assertCashInsSent(1);
    }

    private function recordedCashInHistoryRequests(): Collection
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/transactions?') && $request['type'] === 'CASHIN');
    }

    public function test_any_cash_in_of_the_booking_that_may_have_moved_money_blocks_a_new_one(): void
    {
        $this->cashIns = [$this->cashIn("refund-booking-{$this->booking->id}-ticket-1", status: 'PENDING')];

        $this->assertRefusedWithoutSendingMoney('existe déjà chez Orange Money');
        $this->assertCount(1, $this->recordedCashInHistoryRequests());
    }

    public function test_failed_cash_in_of_the_booking_is_not_a_refund(): void
    {
        $this->cashIns = [$this->cashIn("refund-booking-{$this->booking->id}-ticket-{$this->booking->ticket_id}", status: 'FAILED')];

        $this->requestRefund()->assertOk();

        $this->assertCashInsSent(1);
    }
}
