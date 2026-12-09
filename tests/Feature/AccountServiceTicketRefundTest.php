<?php

namespace Tests\Feature;

use App\Enums\AccountTransactionCategory;
use App\Enums\CaisseCode;
use App\Enums\ExpenseTypeCode;
use App\Jobs\RecordTicketPaymentInCaisse;
use App\Manager\TicketManager;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\Booking;
use App\Models\Caisse;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\DepartCostReport;
use App\Models\Destination;
use App\Models\ExpenseType;
use App\Models\PointDep;
use App\Models\Ticket;
use App\Models\Trajet;
use App\Services\AccountService;
use App\Services\ProfitService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * AccountService::reverseTicketSaleForRefund() — the ledger-side reversal of
 * a ticket sale, wired to fire on every booking refund (see BookingController
 *
 * @refundTicket). Verifies it withdraws the ORIGINAL recorded amount (not a
 * recomputed one) from the caisse the sale actually landed in, debits the
 * same account it credited as Expense, and is idempotent.
 */
class AccountServiceTicketRefundTest extends TestCase
{
    use DatabaseTransactions;

    private AccountService $accountService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accountService = app(AccountService::class);
    }

    private function makeTicket(int $price, string $paymentMethod): Ticket
    {
        $ticket = new Ticket;
        $ticket->number = random_int(100_000_000, 999_999_999);
        $ticket->price = $price;
        $ticket->soldBy = 'system';
        $ticket->soldAt = now();
        $ticket->used = true;
        $ticket->payment_method = $paymentMethod;
        $ticket->save();

        return $ticket;
    }

    public function test_reversing_a_cash_ticket_sale_withdraws_the_full_price_and_debits_the_credited_account(): void
    {
        $ticket = $this->makeTicket(3550, 'cash');
        RecordTicketPaymentInCaisse::dispatchSync($ticket->id);

        $ticketCashCaisse = Caisse::findByCode(CaisseCode::TicketCash);
        $ticketSalesAccount = $this->accountService->getOrCreateTicketSalesAccount();
        $caisseBalanceAfterSale = $ticketCashCaisse->fresh()->balance;
        $accountBalanceAfterSale = $ticketSalesAccount->fresh()->balance;

        $reversal = $this->accountService->reverseTicketSaleForRefund($ticket);

        $this->assertNotNull($reversal);
        $this->assertSame(AccountTransactionCategory::Internal, $reversal->category);
        $this->assertSame('TICKET_REFUND', $reversal->reference_type);
        $this->assertSame($ticket->id, $reversal->reference_id);
        $this->assertSame(3550, $reversal->amount);
        $this->assertSame($caisseBalanceAfterSale - 3550, $ticketCashCaisse->fresh()->balance);
        $this->assertSame($accountBalanceAfterSale - 3550, $ticketSalesAccount->fresh()->balance);
        $this->assertTrue($this->accountService->isGlobalInvariantSatisfied());
    }

    public function test_reversing_a_wave_ticket_sale_withdraws_the_net_amount_actually_recorded_not_the_full_price(): void
    {
        // 4000 base price inflated by TicketManager's 1% Wave surcharge = 4040;
        // the original sale only credited the NET amount (round(4040 / 1.01) = 4000).
        $ticket = $this->makeTicket(4040, 'wave');
        RecordTicketPaymentInCaisse::dispatchSync($ticket->id);

        $waveCaisse = Caisse::findByCode(CaisseCode::Wave);
        $netAmount = (int) round(4040 / (1 + TicketManager::WAVE_FEES));
        $this->assertSame($netAmount, $waveCaisse->fresh()->balance);

        $reversal = $this->accountService->reverseTicketSaleForRefund($ticket);

        $this->assertSame($netAmount, $reversal->amount);
        $this->assertSame(0, $waveCaisse->fresh()->balance);
    }

    public function test_reversing_the_same_ticket_twice_is_a_no_op_the_second_time(): void
    {
        $ticket = $this->makeTicket(3550, 'cash');
        RecordTicketPaymentInCaisse::dispatchSync($ticket->id);

        $firstReversal = $this->accountService->reverseTicketSaleForRefund($ticket);
        $secondReversal = $this->accountService->reverseTicketSaleForRefund($ticket);

        $this->assertNotNull($firstReversal);
        $this->assertNull($secondReversal);
        $this->assertSame(1, AccountTransaction::where('reference_type', 'TICKET_REFUND')->where('reference_id', $ticket->id)->count());
    }

    public function test_reversing_a_ticket_that_was_never_recorded_as_a_sale_is_a_no_op(): void
    {
        // "card" is not a recognized payment method, so RecordTicketPaymentInCaisse
        // never deposited/credited anything for it in the first place.
        $ticket = $this->makeTicket(3550, 'card');

        $reversal = $this->accountService->reverseTicketSaleForRefund($ticket);

        $this->assertNull($reversal);
        $this->assertSame(0, AccountTransaction::where('reference_id', $ticket->id)->count());
    }

    public function test_reversal_debits_the_exact_account_the_original_sale_credited_even_if_its_type_changed_since(): void
    {
        $ticket = $this->makeTicket(3550, 'cash');
        RecordTicketPaymentInCaisse::dispatchSync($ticket->id);

        // Simulate the account being reconfigured after the sale.
        Account::where('account_type', 'TICKET_SALES')->update(['account_type' => 'MANAGEMENT']);

        $reversal = $this->accountService->reverseTicketSaleForRefund($ticket);

        $this->assertNotNull($reversal);
        $this->assertSame(AccountTransactionCategory::Internal, $reversal->category);
    }

    private function bookTicketOnDepart(Ticket $ticket, Carbon $departDate, bool $hasCostReport): Booking
    {
        $trajet = Trajet::create(['name' => 'Trajet '.uniqid(), 'departure_city' => 'DAKAR', 'arrival_city' => 'SAINT-LOUIS']);
        $depart = Depart::create(['name' => 'Depart '.uniqid(), 'date' => $departDate, 'trajet_id' => $trajet->id, 'closed' => false, 'locked' => false, 'canceled' => false]);
        $bus = $depart->buses()->create(['name' => 'Bus', 'nombre_place' => 50, 'ticket_price' => 3550, 'gp_ticket_price' => 6000, 'closed' => false]);
        if ($hasCostReport) {
            DepartCostReport::create(['depart_id' => $depart->id]);
        }

        return Booking::create([
            'customer_id' => Customer::create(['prenom' => 'Awa', 'nom' => 'Diop', 'phone_number' => fake()->unique()->numerify('77#######')])->id,
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'point_dep_id' => PointDep::create(['name' => 'Gare '.uniqid(), 'trajet_id' => $trajet->id])->id,
            'destination_id' => Destination::create(['name' => 'Centre', 'trajet_id' => $trajet->id])->id,
            'ticket_id' => $ticket->id,
            'paye' => true,
        ]);
    }

    private function refundCancelledBooking(Carbon $departDate, bool $hasCostReport): array
    {
        $ticket = $this->makeTicket(3550, 'cash');
        RecordTicketPaymentInCaisse::dispatchSync($ticket->id);
        $booking = $this->bookTicketOnDepart($ticket, $departDate, $hasCostReport);
        $booking->delete();

        return [$booking->depart, $this->accountService->reverseTicketSaleForRefund($ticket)];
    }

    public function test_refund_after_the_depart_bilan_is_an_expense_and_the_sale_stays_in_the_depart_sales(): void
    {
        [$depart, $reversal] = $this->refundCancelledBooking(now()->subDays(2), hasCostReport: true);

        $this->assertSame(AccountTransactionCategory::Expense, $reversal->category);
        $this->assertSame(ExpenseType::idForCode(ExpenseTypeCode::RemboursementTicket), $reversal->expense_type_id);
        $this->assertSame(3550, array_sum($depart->ticketSalesAmountByBusId()));
        $this->assertSame(3550, (int) app(ProfitService::class)->ticketSalesQueryForDeparts([$depart->id])->sum('tickets.price'));
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function refundBeforeProfitIsRecordedProvider(): array
    {
        return [
            'départ passed without a bilan' => [-2, false],
            'bilan of a départ that has not left' => [5, true],
        ];
    }

    #[DataProvider('refundBeforeProfitIsRecordedProvider')]
    public function test_refund_before_the_profit_is_recorded_is_not_an_expense_and_the_sale_drops_out(int $departInDays, bool $hasCostReport): void
    {
        [$depart, $reversal] = $this->refundCancelledBooking(now()->addDays($departInDays), $hasCostReport);

        $this->assertSame(AccountTransactionCategory::Internal, $reversal->category);
        $this->assertNull($reversal->expense_type_id);
        $this->assertSame(0, array_sum($depart->ticketSalesAmountByBusId()));
    }
}
