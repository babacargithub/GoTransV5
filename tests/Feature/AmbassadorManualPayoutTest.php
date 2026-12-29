<?php

namespace Tests\Feature;

use App\Enums\AmbassadorEarningStatus;
use App\Enums\AmbassadorPayoutStatus;
use App\Enums\AmbassadorStatus;
use App\Enums\CaisseCode;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\AmbassadorPayoutList;
use App\Models\Account;
use App\Models\Ambassador;
use App\Models\AmbassadorEarning;
use App\Models\AmbassadorPayout;
use App\Models\Caisse;
use App\Services\AmbassadorPerformanceService;
use App\Services\EarningPayoutService;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\FundsManualPayouts;
use Tests\TestCase;

/**
 * An ambassador can be paid by hand, outside the app, by Wave or Orange Money: the payout is only recorded.
 */
class AmbassadorManualPayoutTest extends TestCase
{
    use DatabaseTransactions;
    use FundsManualPayouts;

    private function createAmbassadorWithApprovedEarnings(int $totalAmount, array $ambassadorAttributes = []): Ambassador
    {
        $ambassador = Ambassador::factory()->create($ambassadorAttributes);
        AmbassadorEarning::factory()->for($ambassador)->approved()->create(['amount' => $totalAmount]);

        return $ambassador;
    }

    private function payManually(Ambassador $ambassador, ?Caisse $caisse = null, ?Account $account = null): AmbassadorPayout
    {
        if ($caisse === null || $account === null) {
            [$caisse, $account] = $this->createFundedPayoutSources();
        }

        return app(EarningPayoutService::class)->payAmbassadorManually($ambassador, $caisse, $account, now(), 'REF-1', null, null);
    }

    public function test_a_manual_payout_settles_the_payable_earnings_without_calling_wave(): void
    {
        Http::fake();
        [$omCaisse, $account] = $this->createFundedPayoutSources(caisseCode: CaisseCode::OrangeMoney);
        $ambassador = $this->createAmbassadorWithApprovedEarnings(2500);
        $pendingEarning = AmbassadorEarning::factory()->for($ambassador)->create(['amount' => 700]);
        $caisseBalanceBefore = $omCaisse->balance;

        $payout = $this->payManually($ambassador, $omCaisse, $account);

        Http::assertNothingSent();
        $this->assertSame(2500, $payout->amount);
        $this->assertTrue($payout->is_manual);
        $this->assertSame(AmbassadorPayoutStatus::Success, $payout->status);
        $this->assertSame($omCaisse->id, $payout->caisse_id);
        $this->assertSame($account->id, $payout->debited_account_id);
        $this->assertSame($caisseBalanceBefore - 2500, $omCaisse->fresh()->balance);
        $this->assertNull($payout->wave_phone_number);
        $this->assertSame(1, $payout->earnings()->where('status', AmbassadorEarningStatus::Paid)->count());
        $this->assertSame(AmbassadorEarningStatus::Pending, $pendingEarning->fresh()->status);
    }

    public function test_an_ambassador_without_a_signed_contract_cannot_be_paid(): void
    {
        $ambassador = $this->createAmbassadorWithApprovedEarnings(2500);
        $ambassador->contractSignatures()->delete();

        $this->expectException(DomainException::class);
        $this->payManually($ambassador->refresh());
    }

    public function test_an_ambassador_who_is_not_active_or_suspended_cannot_be_paid(): void
    {
        $ambassador = $this->createAmbassadorWithApprovedEarnings(2500, ['status' => AmbassadorStatus::Rejected]);

        $this->expectException(DomainException::class);
        $this->payManually($ambassador);
    }

    public function test_an_ambassador_below_the_minimum_payout_amount_cannot_be_paid(): void
    {
        $ambassador = $this->createAmbassadorWithApprovedEarnings(500);

        $this->expectException(DomainException::class);
        $this->payManually($ambassador);
    }

    public function test_paying_manually_twice_pays_nothing_the_second_time(): void
    {
        $ambassador = $this->createAmbassadorWithApprovedEarnings(2500);
        $this->payManually($ambassador);

        $this->expectException(DomainException::class);
        $this->payManually($ambassador);
    }

    public function test_automatic_payouts_now_record_that_they_were_paid_by_wave(): void
    {
        $ambassador = $this->createAmbassadorWithApprovedEarnings(2500);

        $payout = app(EarningPayoutService::class)->createPayoutForPayableEarnings($ambassador);

        $this->assertNull($payout->caisse_id);
        $this->assertFalse($payout->is_manual);
    }

    public function test_amicale_earnings_are_left_out_of_the_ambassadors_totals(): void
    {
        $ambassador = Ambassador::factory()->create();
        AmbassadorEarning::factory()->for($ambassador)->approved()->create(['amount' => 1000]);
        AmbassadorEarning::factory()->forAmicale()->approved()->create(['amount' => 400]);

        $balance = app(AmbassadorPerformanceService::class)->getAllAmbassadorsBalance(now()->subDay(), now()->addDay());

        $approvedAmbassadorEarningsTotal = (int) AmbassadorEarning::query()
            ->ofAmbassadors()
            ->where('status', AmbassadorEarningStatus::Approved)
            ->whereBetween('created_at', [now()->subDay(), now()->addDay()])
            ->sum('amount');

        $this->assertGreaterThanOrEqual(1000, $balance->availableBalance);
        $this->assertSame($approvedAmbassadorEarningsTotal, $balance->availableBalance);
    }

    public function test_the_manual_payment_form_records_the_payout_from_the_back_office(): void
    {
        [$omCaisse, $account] = $this->createFundedPayoutSources(caisseCode: CaisseCode::OrangeMoney);
        $ambassador = $this->createAmbassadorWithApprovedEarnings(2500);
        $user = $this->createUserWithPermissions([PermissionName::PayAmbassadors->value, PermissionName::ViewAmbassadors->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->call('openManualPayment', $ambassador->id)
            ->set('manualPaymentCaisseId', $omCaisse->id)
            ->set('manualPaymentAccountId', $account->id)
            ->call('recordManualPayment')
            ->assertHasNoErrors()
            ->assertSet('showManualPaymentModal', false);

        $payout = AmbassadorPayout::query()->where('ambassador_id', $ambassador->id)->sole();
        $this->assertTrue($payout->is_manual);
        $this->assertSame($omCaisse->id, $payout->caisse_id);
        $this->assertSame($user->id, $payout->requested_by_user_id);
    }

    public function test_the_manual_payment_form_shows_the_refusal_of_the_service(): void
    {
        [$caisse, $account] = $this->createFundedPayoutSources();
        $ambassador = $this->createAmbassadorWithApprovedEarnings(500);
        $user = $this->createUserWithPermissions([PermissionName::PayAmbassadors->value, PermissionName::ViewAmbassadors->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->call('openManualPayment', $ambassador->id)
            ->set('manualPaymentCaisseId', $caisse->id)
            ->set('manualPaymentAccountId', $account->id)
            ->call('recordManualPayment')
            ->assertHasErrors('manualPayment');

        $this->assertSame(0, AmbassadorPayout::query()->where('ambassador_id', $ambassador->id)->count());
    }

    public function test_a_user_without_the_pay_permission_cannot_record_a_manual_payment(): void
    {
        $ambassador = $this->createAmbassadorWithApprovedEarnings(2500);
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->call('openManualPayment', $ambassador->id)
            ->set('manualPaymentAmbassadorId', $ambassador->id)
            ->set('manualPaymentCaisseId', 1)
            ->set('manualPaymentAccountId', 1)
            ->call('recordManualPayment');

        $this->assertSame(0, AmbassadorPayout::query()->where('ambassador_id', $ambassador->id)->count());
    }

    public function test_the_payout_history_shows_amicale_payouts_next_to_ambassador_ones(): void
    {
        AmbassadorPayout::factory()->forAmicale()->succeeded()->create(['is_manual' => true, 'paid_at' => now()]);
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)->assertSee('Amicale');
    }
}
