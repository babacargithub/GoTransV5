<?php

namespace Tests\Feature\Amicale;

use App\Enums\AccountTransactionCategory;
use App\Enums\AccountType;
use App\Enums\AmbassadorEarningStatus;
use App\Enums\AmbassadorEarningType;
use App\Enums\AmbassadorPayoutStatus;
use App\Enums\CaisseCode;
use App\Enums\PermissionName;
use App\Jobs\RecordAmbassadorCommissionReserveJob;
use App\Livewire\Amicale\Home;
use App\Livewire\BackOffice\AmbassadorEarningsDialog;
use App\Livewire\BackOffice\AmbassadorPayoutList;
use App\Livewire\BackOffice\AmicalePaymentList;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\Ambassador;
use App\Models\AmbassadorEarning;
use App\Models\AmbassadorPayout;
use App\Models\Amicale;
use App\Models\Booking;
use App\Models\Caisse;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AccountService;
use App\Services\AmbassadorCommissionAccountingService;
use App\Services\AmbassadorEarningService;
use App\Services\EarningPayoutService;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use LogicException;
use Tests\Concerns\CreatesCustomersWithBookings;
use Tests\Concerns\FundsManualPayouts;
use Tests\TestCase;

/**
 * Amicales earn a commission per paid ticket in the earnings ledger they share with the ambassadors, and are paid
 * from it by manual payouts (Wave / Orange Money) like ambassadors can be.
 */
class AmicaleEarningsAndPayoutsTest extends TestCase
{
    use CreatesCustomersWithBookings;
    use DatabaseTransactions;
    use FundsManualPayouts;

    private function createPaidBookingOfAmicale(Amicale $amicale): Booking
    {
        $booking = $this->createBookingOfCustomer($this->createCustomerBroughtBy(null));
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
        $booking->forceFill(['amicale_id' => $amicale->id])->ticket()->associate($ticket)->save();

        return $booking->refresh();
    }

    /**
     * An amicale with the given number of approved (payable) commission earnings of 200 FCFA each.
     */
    private function createAmicaleWithApprovedEarnings(int $approvedEarningsCount): Amicale
    {
        $amicale = Amicale::factory()->create();
        AmbassadorEarning::factory()->forAmicale($amicale)->approved()->count($approvedEarningsCount)->create(['amount' => 200]);

        return $amicale;
    }

    /**
     * Pays the amicale from the given caisse and account, by default funded ones (Ticket Cash and Ventes de billets).
     */
    private function payAmicaleManually(Amicale $amicale, ?Caisse $caisse = null, ?Account $account = null, $paidOn = null): AmbassadorPayout
    {
        if ($caisse === null || $account === null) {
            [$caisse, $account] = $this->createFundedPayoutSources();
        }

        return app(EarningPayoutService::class)->payAmicaleManually($amicale, $caisse, $account, $paidOn ?? now(), null, null, null);
    }

    // ---------------------------------------------------------------- recording earnings

    public function test_a_paid_booking_of_a_commission_amicale_records_one_pending_earning_at_its_commission(): void
    {
        Queue::fake();
        $amicale = Amicale::factory()->create(['commission_per_ticket' => 300]);
        $booking = $this->createPaidBookingOfAmicale($amicale);

        $firstEarning = app(AmbassadorEarningService::class)->recordAmicaleCommissionEarning($booking);
        $replayedEarning = app(AmbassadorEarningService::class)->recordAmicaleCommissionEarning($booking);

        $this->assertSame($firstEarning->id, $replayedEarning->id);
        $this->assertSame(1, AmbassadorEarning::query()->where('amicale_id', $amicale->id)->count());
        $this->assertNull($firstEarning->ambassador_id);
        $this->assertSame(AmbassadorEarningType::AmicaleCommission, $firstEarning->type);
        $this->assertSame(300, $firstEarning->amount);
        $this->assertSame(AmbassadorEarningStatus::Pending, $firstEarning->status);
        $this->assertSame($booking->id, $firstEarning->booking_id);
        $this->assertTrue($booking->depart->date->copy()->addDay()->equalTo($firstEarning->approvable_at));
        Queue::assertPushed(RecordAmbassadorCommissionReserveJob::class, 1);
    }

    public function test_the_commission_is_snapshotted_so_a_later_rate_change_does_not_rewrite_it(): void
    {
        Queue::fake();
        $amicale = Amicale::factory()->create(['commission_per_ticket' => 300]);
        $earning = app(AmbassadorEarningService::class)->recordAmicaleCommissionEarning($this->createPaidBookingOfAmicale($amicale));

        $amicale->update(['commission_per_ticket' => 500]);

        $this->assertSame(300, $earning->fresh()->amount);
    }

    public function test_nothing_is_recorded_for_an_unpaid_booking_a_bonus_amicale_or_a_booking_off_any_amicale_site(): void
    {
        Queue::fake();
        $service = app(AmbassadorEarningService::class);

        $unpaidBooking = $this->createPaidBookingOfAmicale(Amicale::factory()->create());
        $unpaidBooking->forceFill(['ticket_id' => null])->save();
        $bonusAmicaleBooking = $this->createPaidBookingOfAmicale(Amicale::factory()->withBonus(5000)->create());
        $zeroCommissionBooking = $this->createPaidBookingOfAmicale(Amicale::factory()->create(['commission_per_ticket' => 0]));
        $bookingOffAmicaleSite = $this->createPaidBookingOfAmicale(Amicale::factory()->create());
        $bookingOffAmicaleSite->forceFill(['amicale_id' => null])->save();

        foreach ([$unpaidBooking, $bonusAmicaleBooking, $zeroCommissionBooking, $bookingOffAmicaleSite] as $booking) {
            $this->assertNull($service->recordAmicaleCommissionEarning($booking->refresh()));
        }

        $this->assertSame(0, AmbassadorEarning::query()->whereNotNull('amicale_id')->count());
    }

    public function test_cancelling_the_booking_cancels_its_unpaid_amicale_earning(): void
    {
        Queue::fake();
        $booking = $this->createPaidBookingOfAmicale(Amicale::factory()->create());
        $earning = app(AmbassadorEarningService::class)->recordAmicaleCommissionEarning($booking);

        app(AmbassadorEarningService::class)->cancelEarningsOfBooking($booking);

        $this->assertSame(AmbassadorEarningStatus::Cancelled, $earning->fresh()->status);
    }

    public function test_the_backfill_command_records_the_earnings_of_paid_bookings_that_have_none_and_can_run_again(): void
    {
        Queue::fake();
        $amicale = Amicale::factory()->create(['commission_per_ticket' => 300]);
        $this->createPaidBookingOfAmicale($amicale);
        $this->createPaidBookingOfAmicale($amicale);

        $this->artisan('amicale:record-missing-commission-earnings')->expectsOutputToContain('2 earning(s) recorded')->assertSuccessful();
        $this->artisan('amicale:record-missing-commission-earnings')->expectsOutputToContain('0 earning(s) recorded')->assertSuccessful();

        $this->assertSame(600, (int) AmbassadorEarning::query()->where('amicale_id', $amicale->id)->sum('amount'));
    }

    public function test_an_earning_must_belong_to_exactly_one_of_an_ambassador_or_an_amicale(): void
    {
        $this->expectException(LogicException::class);

        AmbassadorEarning::factory()->forAmicale()->create(['ambassador_id' => Ambassador::factory()->create()->id]);
    }

    public function test_an_earning_without_any_beneficiary_is_refused(): void
    {
        $this->expectException(LogicException::class);

        AmbassadorEarning::factory()->create(['ambassador_id' => null]);
    }

    // ---------------------------------------------------------------- manual payout

    public function test_a_manual_payout_settles_every_approved_earning_of_the_amicale_and_nothing_else(): void
    {
        [$omCaisse, $debitedAccount] = $this->createFundedPayoutSources(caisseCode: CaisseCode::OrangeMoney);
        $amicale = $this->createAmicaleWithApprovedEarnings(3);
        $pendingEarning = AmbassadorEarning::factory()->forAmicale($amicale)->create(['amount' => 200]);
        $otherAmicaleEarning = AmbassadorEarning::factory()->forAmicale()->approved()->create(['amount' => 200]);
        $caisseBalanceBefore = $omCaisse->balance;
        $accountBalanceBefore = $debitedAccount->balance;

        $payout = app(EarningPayoutService::class)->payAmicaleManually($amicale, $omCaisse, $debitedAccount, now()->subDay(), '  TX-9 ', 'Mars', 12);

        $this->assertSame(600, $payout->amount);
        $this->assertSame($amicale->id, $payout->amicale_id);
        $this->assertNull($payout->ambassador_id);
        $this->assertSame(AmbassadorPayoutStatus::Success, $payout->status);
        $this->assertTrue($payout->is_manual);
        $this->assertSame($omCaisse->id, $payout->caisse_id);
        $this->assertSame($debitedAccount->id, $payout->debited_account_id);
        $this->assertSame('TX-9', $payout->payment_reference);
        $this->assertSame(12, $payout->requested_by_user_id);
        $this->assertTrue($payout->paid_at->isSameDay(now()->subDay()));
        $this->assertSame(3, $payout->earnings()->where('status', AmbassadorEarningStatus::Paid)->count());
        $this->assertSame(AmbassadorEarningStatus::Pending, $pendingEarning->fresh()->status);
        $this->assertSame(AmbassadorEarningStatus::Approved, $otherAmicaleEarning->fresh()->status);
        $this->assertSame($caisseBalanceBefore - 600, $omCaisse->fresh()->balance);
        $this->assertSame($accountBalanceBefore - 600, $debitedAccount->fresh()->balance);
    }

    public function test_paying_twice_pays_nothing_the_second_time(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(2);
        $this->payAmicaleManually($amicale);

        $this->expectException(DomainException::class);

        try {
            $this->payAmicaleManually($amicale);
        } finally {
            $this->assertSame(1, AmbassadorPayout::query()->where('amicale_id', $amicale->id)->count());
        }
    }

    public function test_nothing_payable_means_no_payout(): void
    {
        $amicale = Amicale::factory()->create();
        AmbassadorEarning::factory()->forAmicale($amicale)->create();

        $this->expectException(DomainException::class);
        $this->payAmicaleManually($amicale);
    }

    public function test_a_payment_dated_in_the_future_is_refused(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(1);

        $this->expectException(DomainException::class);
        $this->payAmicaleManually($amicale, paidOn: now()->addDays(2));
    }

    public function test_an_amicale_payout_can_never_be_sent_to_wave(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(1);
        $manualPayout = $this->payAmicaleManually($amicale);
        $pendingPayoutOfAmicale = AmbassadorPayout::factory()->forAmicale($amicale)->create(['status' => AmbassadorPayoutStatus::Failed, 'attempts_count' => 0]);

        $this->assertFalse($manualPayout->canBeSent());
        $this->assertFalse($pendingPayoutOfAmicale->canBeSent());
    }

    public function test_a_deactivated_amicale_is_still_paid_what_it_earned(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(1);
        $amicale->update(['is_active' => false]);

        $this->assertSame(200, $this->payAmicaleManually($amicale)->amount);
    }

    public function test_a_closed_or_day_locked_caisse_and_an_inactive_account_are_refused(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(1);

        [$closedCaisse, $account] = $this->createFundedPayoutSources();
        $closedCaisse->update(['closed' => true]);
        $this->assertManualPaymentRefused($amicale, $closedCaisse, $account);

        [$lockedCaisse, $account] = $this->createFundedPayoutSources();
        $lockedCaisse->update(['closed' => false, 'locked_until' => now()->toDateString()]);
        $this->assertManualPaymentRefused($amicale, $lockedCaisse, $account);

        [$caisse, $inactiveAccount] = $this->createFundedPayoutSources();
        $caisse->update(['locked_until' => null]);
        $inactiveAccount->update(['is_active' => false]);
        $this->assertManualPaymentRefused($amicale, $caisse, $inactiveAccount);
    }

    public function test_a_caisse_or_an_account_that_cannot_cover_the_payment_is_refused_and_nothing_is_recorded(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(3);
        [$fundedCaisse, $fundedAccount] = $this->createFundedPayoutSources();
        $poorCaisse = Caisse::query()->create(['name' => 'Caisse vide '.uniqid(), 'balance' => 100, 'closed' => false]);
        $poorAccount = Account::query()->create(['name' => 'Compte vide '.uniqid(), 'account_type' => AccountType::Management, 'balance' => 100, 'is_active' => true]);

        $this->assertManualPaymentRefused($amicale, $poorCaisse, $fundedAccount);
        $this->assertManualPaymentRefused($amicale, $fundedCaisse, $poorAccount);
    }

    private function assertManualPaymentRefused(Amicale $amicale, Caisse $caisse, Account $account): void
    {
        try {
            $this->payAmicaleManually($amicale, $caisse, $account);
            $this->fail('The payment should have been refused.');
        } catch (DomainException) {
            $this->assertSame(0, AmbassadorPayout::query()->where('amicale_id', $amicale->id)->count());
            $this->assertSame($amicale->earnings()->count() >= 3 ? $amicale->earnings()->count() : 1, $amicale->earnings()->where('status', AmbassadorEarningStatus::Approved)->count());
        }
    }

    // ---------------------------------------------------------------- accounting

    public function test_the_cash_out_of_a_manual_payout_is_booked_as_an_expense_on_the_chosen_caisse_and_account(): void
    {
        [$omCaisse, $debitedAccount] = $this->createFundedPayoutSources(caisseCode: CaisseCode::OrangeMoney);
        $waveCaisseBefore = Caisse::findByCode(CaisseCode::Wave)->fresh()->balance;
        $commissionsAccountBefore = app(AccountService::class)->getOrCreateAmbassadorCommissionsAccount()->balance;
        $amicale = $this->createAmicaleWithApprovedEarnings(2);

        $payout = $this->payAmicaleManually($amicale, $omCaisse, $debitedAccount);

        $accounting = app(AmbassadorCommissionAccountingService::class);
        $this->assertFalse($accounting->recordPayout($payout), 'recording is idempotent');
        $accountTransaction = AccountTransaction::query()
            ->where('reference_type', AmbassadorCommissionAccountingService::PAYOUT_REFERENCE_TYPE)
            ->where('reference_id', $payout->id)
            ->sole();
        $this->assertSame($debitedAccount->id, $accountTransaction->account_id);
        $this->assertSame(AccountTransactionCategory::Expense, $accountTransaction->category);
        $this->assertSame(400, $accountTransaction->amount);
        $this->assertSame($waveCaisseBefore, Caisse::findByCode(CaisseCode::Wave)->fresh()->balance);
        $this->assertSame($commissionsAccountBefore, app(AccountService::class)->getOrCreateAmbassadorCommissionsAccount()->fresh()->balance);
    }

    // ---------------------------------------------------------------- amicale space and back-office page

    public function test_the_amicale_sees_what_it_is_still_owed_and_what_was_already_paid(): void
    {
        $amicaleUser = User::factory()->create();
        $amicaleUser->assignRole(Amicale::ACCOUNT_ROLE_NAME);
        $amicale = $this->createAmicaleWithApprovedEarnings(5);
        $amicale->update(['user_account_id' => $amicaleUser->id]);
        $this->payAmicaleManually($amicale);
        AmbassadorEarning::factory()->forAmicale($amicale)->create(['amount' => 200]);

        Livewire::actingAs($amicaleUser)->test(Home::class)
            ->assertSeeInOrder(['Solde de votre amicale', '200', 'FCFA', 'Déjà versé', '1 000']);
    }

    public function test_the_payments_page_is_forbidden_without_its_permission(): void
    {
        $user = $this->createUserWithPermissions([PermissionName::ManageAmicales->value]);

        $this->actingAs($user)->get(route('back-office.amicale-payments.index'))->assertForbidden();
    }

    public function test_the_payments_page_splits_what_each_amicale_earned_into_pending_available_and_paid(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(5);
        $this->payAmicaleManually($amicale);
        AmbassadorEarning::factory()->forAmicale($amicale)->approved()->count(2)->create(['amount' => 200]);
        AmbassadorEarning::factory()->forAmicale($amicale)->create(['amount' => 200]);
        $user = $this->createUserWithPermissions([PermissionName::ManageAmicalePayments->value]);

        Livewire::actingAs($user)->test(AmicalePaymentList::class)
            ->assertSee($amicale->name)
            ->assertSeeInOrder(['200 FCFA', '400 FCFA', '1 000 FCFA']);
    }

    public function test_a_payment_is_recorded_from_the_page(): void
    {
        [$caisse, $account] = $this->createFundedPayoutSources();
        $amicale = $this->createAmicaleWithApprovedEarnings(3);
        $user = $this->createUserWithPermissions([PermissionName::ManageAmicalePayments->value]);

        Livewire::actingAs($user)->test(AmicalePaymentList::class)
            ->call('openPaymentModal', $amicale->id)
            ->set('paymentCaisseId', $caisse->id)
            ->set('paymentAccountId', $account->id)
            ->set('paymentReference', 'WAVE-123')
            ->call('recordPayment')
            ->assertHasNoErrors()
            ->assertSet('showPaymentModal', false);

        $payout = AmbassadorPayout::query()->where('amicale_id', $amicale->id)->sole();
        $this->assertSame(600, $payout->amount);
        $this->assertSame($user->id, $payout->requested_by_user_id);
        $this->assertSame($caisse->id, $payout->caisse_id);
    }

    public function test_the_page_refuses_a_payment_without_a_caisse_and_an_account(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(1);
        $user = $this->createUserWithPermissions([PermissionName::ManageAmicalePayments->value]);

        Livewire::actingAs($user)->test(AmicalePaymentList::class)
            ->call('openPaymentModal', $amicale->id)
            ->set('paymentAccountId', null)
            ->call('recordPayment')
            ->assertHasErrors(['paymentCaisseId', 'paymentAccountId']);

        $this->assertSame(0, AmbassadorPayout::query()->count());
    }

    public function test_a_user_who_lost_the_permission_cannot_record_a_payment(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(1);
        $user = $this->createUserWithPermissions([PermissionName::ManageAmicalePayments->value]);

        $component = Livewire::actingAs($user)->test(AmicalePaymentList::class);
        $user->revokePermissionTo(PermissionName::ManageAmicalePayments->value);
        $user->forgetCachedPermissions();

        $component->set('payingAmicaleId', $amicale->id)->set('paymentCaisseId', 1)->set('paymentAccountId', 1)->call('recordPayment');

        $this->assertSame(0, AmbassadorPayout::query()->count());
    }

    public function test_the_history_lists_the_payouts_of_the_amicale(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(2);
        [$omCaisse, $account] = $this->createFundedPayoutSources(caisseCode: CaisseCode::OrangeMoney);
        $this->payAmicaleManually($amicale, $omCaisse, $account);
        $user = $this->createUserWithPermissions([PermissionName::ManageAmicalePayments->value]);

        Livewire::actingAs($user)->test(AmicalePaymentList::class)
            ->call('openHistory', $amicale->id)
            ->assertSet('showHistoryModal', true)
            ->assertSee('400 FCFA')
            ->assertSee($omCaisse->name);
    }

    // ---------------------------------------------------------------- shared page "Commissions ambassadeurs"

    public function test_the_ambassador_commissions_page_lists_the_amicale_commissions_to_validate_and_to_pay(): void
    {
        $amicaleWithPending = Amicale::factory()->create(['name' => 'Amicale En Attente']);
        AmbassadorEarning::factory()->forAmicale($amicaleWithPending)->count(3)->create(['amount' => 300]);
        $amicaleToPay = $this->createAmicaleWithApprovedEarnings(3);
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value, PermissionName::PayAmbassadors->value, PermissionName::ApproveAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->assertSee('Amicale En Attente')
            ->assertSee('900 FCFA')
            ->assertSee($amicaleToPay->name)
            ->assertSee('600 FCFA')
            ->assertSeeHtml('openAmicaleValidation('.$amicaleWithPending->id.')')
            ->assertSeeHtml('openAmicaleManualPayment('.$amicaleToPay->id.')');
    }

    public function test_validating_an_amicale_from_the_page_approves_its_unticked_free_commissions(): void
    {
        $amicale = Amicale::factory()->create();
        [$tickedEarning, $untickedEarning] = AmbassadorEarning::factory()->forAmicale($amicale)->count(2)->create();
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value, PermissionName::ApproveAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->call('openAmicaleValidation', $amicale->id)
            ->assertSet('showValidationModal', true);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['amicaleId' => $amicale->id, 'validationMode' => true])
            ->assertSet('selectedEarningIds', [$tickedEarning->id, $untickedEarning->id])
            ->set('selectedEarningIds', [$tickedEarning->id])
            ->call('approveSelectedEarnings')
            ->assertDispatched('ambassador-earnings-approved');

        $this->assertSame(AmbassadorEarningStatus::Approved, $tickedEarning->fresh()->status);
        $this->assertSame(AmbassadorEarningStatus::Pending, $untickedEarning->fresh()->status);
    }

    public function test_the_validation_cannot_touch_the_earnings_of_another_beneficiary(): void
    {
        $amicale = Amicale::factory()->create();
        $ambassadorEarning = AmbassadorEarning::factory()->for(Ambassador::factory()->create())->create();
        $user = $this->createUserWithPermissions([PermissionName::ApproveAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['amicaleId' => $amicale->id, 'validationMode' => true])
            ->set('selectedEarningIds', [$ambassadorEarning->id])
            ->call('approveSelectedEarnings');

        $this->assertSame(AmbassadorEarningStatus::Pending, $ambassadorEarning->fresh()->status);
    }

    public function test_an_amicale_is_paid_from_the_ambassador_commissions_page(): void
    {
        [$caisse, $account] = $this->createFundedPayoutSources();
        $amicale = $this->createAmicaleWithApprovedEarnings(3);
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value, PermissionName::PayAmbassadors->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->call('openAmicaleManualPayment', $amicale->id)
            ->set('manualPaymentCaisseId', $caisse->id)
            ->set('manualPaymentAccountId', $account->id)
            ->call('recordManualPayment')
            ->assertHasNoErrors()
            ->assertSet('showManualPaymentModal', false);

        $payout = AmbassadorPayout::query()->where('amicale_id', $amicale->id)->sole();
        $this->assertSame(600, $payout->amount);
        $this->assertNull($payout->ambassador_id);
        $this->assertSame($caisse->id, $payout->caisse_id);
    }

    public function test_the_ambassador_commissions_page_refuses_to_pay_an_amicale_without_the_pay_permission(): void
    {
        $amicale = $this->createAmicaleWithApprovedEarnings(1);
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->call('openAmicaleManualPayment', $amicale->id)
            ->assertSet('showManualPaymentModal', false);

        $this->assertSame(0, AmbassadorPayout::query()->count());
    }
}
