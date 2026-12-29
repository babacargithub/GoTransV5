<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\AmbassadorEarningStatus;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\AmbassadorEarningsDialog;
use App\Livewire\BackOffice\AmbassadorPayoutList;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\Ambassador;
use App\Models\AmbassadorEarning;
use App\Models\Amicale;
use App\Services\AccountService;
use App\Services\AmbassadorCommissionAccountingService;
use App\Services\AmbassadorEarningService;
use App\Services\DepartProfitAllocationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The "À valider" part of the "Commissions ambassadeurs" page: the pending commissions of each ambassador, validated
 * from the earnings dialog in validation mode (every pending line listed and ticked, untick to leave one out).
 */
class AmbassadorEarningsValidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_page_lists_each_ambassador_with_the_sum_of_their_pending_commissions(): void
    {
        $ambassador = Ambassador::factory()->create();
        AmbassadorEarning::factory()->for($ambassador)->count(2)->create(['amount' => 300]);
        AmbassadorEarning::factory()->for($ambassador)->approved()->create(['amount' => 9000]);
        AmbassadorEarning::factory()->for($ambassador)->cancelled()->create(['amount' => 9000]);
        $ambassadorWithoutPending = Ambassador::factory()->create();
        AmbassadorEarning::factory()->for($ambassadorWithoutPending)->approved()->create(['amount' => 500]);
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value, PermissionName::ApproveAmbassadorEarnings->value]);

        $component = Livewire::actingAs($user)->test(AmbassadorPayoutList::class);

        $pendingRow = $component->instance()->ambassadorsWithPendingEarnings->firstWhere('id', $ambassador->id);
        $this->assertSame(600, (int) $pendingRow->pending_earnings_total);
        $this->assertSame(2, (int) $pendingRow->pending_earnings_count);
        $this->assertNull($component->instance()->ambassadorsWithPendingEarnings->firstWhere('id', $ambassadorWithoutPending->id));
        $component->assertSee('Valider');
    }

    public function test_the_valider_button_is_hidden_without_the_approval_permission(): void
    {
        AmbassadorEarning::factory()->for(Ambassador::factory()->create())->create();
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->assertDontSeeHtml('openValidation(')
            ->call('openValidation', 1)
            ->assertSet('showValidationModal', false);
    }

    public function test_valider_opens_the_validation_dialog_for_that_ambassador(): void
    {
        $ambassador = Ambassador::factory()->create();
        AmbassadorEarning::factory()->for($ambassador)->create();
        $user = $this->createUserWithPermissions([PermissionName::ViewAmbassadors->value, PermissionName::ApproveAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorPayoutList::class)
            ->call('openValidation', $ambassador->id)
            ->assertSet('showValidationModal', true)
            ->assertSet('validatingAmbassadorId', $ambassador->id)
            ->dispatch('ambassador-earnings-approved')
            ->assertSet('showValidationModal', false);
    }

    public function test_the_validation_dialog_lists_every_pending_commission_without_pagination_all_ticked(): void
    {
        $ambassador = Ambassador::factory()->create();
        $pendingEarnings = AmbassadorEarning::factory()->for($ambassador)->count(12)->create();
        AmbassadorEarning::factory()->for($ambassador)->approved()->create();
        $user = $this->createUserWithPermissions([PermissionName::ApproveAmbassadorEarnings->value]);

        $component = Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true]);

        $this->assertCount(12, $component->instance()->pendingEarnings);
        $this->assertEqualsCanonicalizing($pendingEarnings->pluck('id')->all(), array_map('intval', $component->get('selectedEarningIds')));
        $component->assertSee('Tout valider');
    }

    public function test_tout_valider_approves_every_ticked_commission_and_tells_the_page(): void
    {
        $ambassador = Ambassador::factory()->create();
        $pendingEarnings = AmbassadorEarning::factory()->for($ambassador)->count(3)->create();
        $user = $this->createUserWithPermissions([PermissionName::ApproveAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->call('approveSelectedEarnings')
            ->assertHasNoErrors()
            ->assertDispatched('ambassador-earnings-approved');

        $this->assertSame([AmbassadorEarningStatus::Approved], $pendingEarnings->map(fn ($earning) => $earning->fresh()->status)->unique()->all());
        $this->assertSame($user->id, $pendingEarnings->first()->fresh()->approved_by_user_id);
    }

    public function test_an_unticked_commission_stays_pending(): void
    {
        $ambassador = Ambassador::factory()->create();
        [$tickedEarning, $untickedEarning] = AmbassadorEarning::factory()->for($ambassador)->count(2)->create();
        $user = $this->createUserWithPermissions([PermissionName::ApproveAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->set('selectedEarningIds', [$tickedEarning->id])
            ->call('approveSelectedEarnings');

        $this->assertSame(AmbassadorEarningStatus::Approved, $tickedEarning->fresh()->status);
        $this->assertSame(AmbassadorEarningStatus::Pending, $untickedEarning->fresh()->status);
    }

    public function test_more_than_a_hundred_pending_commissions_are_all_validated_at_once(): void
    {
        $ambassador = Ambassador::factory()->create();
        AmbassadorEarning::factory()->for($ambassador)->count(105)->create();
        $user = $this->createUserWithPermissions([PermissionName::ApproveAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->call('approveSelectedEarnings')
            ->assertHasNoErrors();

        $this->assertSame(0, $ambassador->earnings()->where('status', AmbassadorEarningStatus::Pending)->count());
    }

    public function test_the_validation_dialog_does_nothing_without_the_permission(): void
    {
        $ambassador = Ambassador::factory()->create();
        $earning = AmbassadorEarning::factory()->for($ambassador)->create();
        $user = $this->createUserWithPermissions([]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->call('approveSelectedEarnings');

        $this->assertSame(AmbassadorEarningStatus::Pending, $earning->fresh()->status);
    }

    // ---------------------------------------------------------------- cancelling commissions

    private function chargesAccount(bool $isActive = true): Account
    {
        return Account::query()->updateOrCreate(
            ['name' => DepartProfitAllocationService::CHARGES_ACCOUNT_NAME],
            ['account_type' => AccountType::Management, 'is_active' => $isActive],
        );
    }

    /**
     * A pending commission whose amount is already set aside in the commissions account.
     */
    private function createReservedPendingEarning(int $amount, Ambassador|Amicale|null $beneficiary = null): AmbassadorEarning
    {
        $accountService = app(AccountService::class);
        $accountService->credit($accountService->getOrCreateTicketSalesAccount(), $amount, 'Test funding');

        $earningFactory = AmbassadorEarning::factory();
        $earning = ($beneficiary instanceof Amicale ? $earningFactory->forAmicale($beneficiary) : $earningFactory->for($beneficiary ?? Ambassador::factory()->create()))
            ->create(['amount' => $amount]);
        app(AmbassadorCommissionAccountingService::class)->reserveEarning($earning);

        return $earning;
    }

    public function test_cancelling_commissions_gives_their_reserved_amount_to_the_charges_account(): void
    {
        $chargesAccount = $this->chargesAccount();
        $ambassador = Ambassador::factory()->create();
        $cancelledEarning = $this->createReservedPendingEarning(400, $ambassador);
        $keptEarning = AmbassadorEarning::factory()->for($ambassador)->create(['amount' => 250]);
        $commissionsAccount = app(AccountService::class)->getOrCreateAmbassadorCommissionsAccount();
        $chargesBalanceBefore = $chargesAccount->fresh()->balance;
        $commissionsBalanceBefore = $commissionsAccount->fresh()->balance;
        $user = $this->createUserWithPermissions([PermissionName::CancelAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->set('selectedEarningIds', [$cancelledEarning->id])
            ->set('cancellationReason', 'Réservation frauduleuse')
            ->call('cancelSelectedEarnings')
            ->assertHasNoErrors()
            ->assertDispatched('ambassador-earnings-approved');

        $this->assertSame(AmbassadorEarningStatus::Cancelled, $cancelledEarning->fresh()->status);
        $this->assertNotNull($cancelledEarning->fresh()->cancelled_at);
        $this->assertSame(AmbassadorEarningStatus::Pending, $keptEarning->fresh()->status);
        $this->assertSame($chargesBalanceBefore + 400, $chargesAccount->fresh()->balance);
        $this->assertSame($commissionsBalanceBefore - 400, $commissionsAccount->fresh()->balance);
        $releaseTransactions = AccountTransaction::query()
            ->where('reference_type', AmbassadorCommissionAccountingService::RELEASE_REFERENCE_TYPE)
            ->where('reference_id', $cancelledEarning->id)
            ->get();
        $this->assertCount(2, $releaseTransactions);
        $this->assertStringContainsString('Réservation frauduleuse', $releaseTransactions->first()->label);
    }

    public function test_the_automatic_release_never_moves_a_manually_cancelled_commission_a_second_time(): void
    {
        $chargesAccount = $this->chargesAccount();
        $earning = $this->createReservedPendingEarning(400);
        $user = $this->createUserWithPermissions([PermissionName::CancelAmbassadorEarnings->value]);
        app(AmbassadorEarningService::class)->cancelEarningsManually($earning->ambassador, [$earning->id], $user, 'Test annulation');
        $chargesBalanceAfterCancellation = $chargesAccount->fresh()->balance;

        $this->assertFalse(app(AmbassadorCommissionAccountingService::class)->releaseEarning($earning->fresh()));
        $this->assertSame($chargesBalanceAfterCancellation, $chargesAccount->fresh()->balance);
    }

    public function test_cancelling_a_commission_that_was_never_set_aside_moves_no_money(): void
    {
        $chargesAccount = $this->chargesAccount();
        $ambassador = Ambassador::factory()->create();
        $earning = AmbassadorEarning::factory()->for($ambassador)->create(['amount' => 300]);
        $chargesBalanceBefore = $chargesAccount->fresh()->balance;
        $user = $this->createUserWithPermissions([PermissionName::CancelAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->set('cancellationReason', 'Doublon constaté')
            ->call('cancelSelectedEarnings')
            ->assertHasNoErrors();

        $this->assertSame(AmbassadorEarningStatus::Cancelled, $earning->fresh()->status);
        $this->assertSame($chargesBalanceBefore, $chargesAccount->fresh()->balance);
        $this->assertSame(0, AccountTransaction::query()->where('reference_type', AmbassadorCommissionAccountingService::RELEASE_REFERENCE_TYPE)->where('reference_id', $earning->id)->count());
    }

    public function test_an_amicale_commission_can_be_cancelled_the_same_way(): void
    {
        $chargesAccount = $this->chargesAccount();
        $amicale = Amicale::factory()->create();
        $earning = $this->createReservedPendingEarning(300, $amicale);
        $chargesBalanceBefore = $chargesAccount->fresh()->balance;
        $user = $this->createUserWithPermissions([PermissionName::CancelAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['amicaleId' => $amicale->id, 'validationMode' => true])
            ->set('cancellationReason', 'Erreur de saisie')
            ->call('cancelSelectedEarnings')
            ->assertHasNoErrors();

        $this->assertSame(AmbassadorEarningStatus::Cancelled, $earning->fresh()->status);
        $this->assertSame($chargesBalanceBefore + 300, $chargesAccount->fresh()->balance);
    }

    public function test_cancelling_needs_the_cancel_permission_and_a_reason(): void
    {
        $this->chargesAccount();
        $ambassador = Ambassador::factory()->create();
        $earning = AmbassadorEarning::factory()->for($ambassador)->create();
        $approverOnly = $this->createUserWithPermissions([PermissionName::ApproveAmbassadorEarnings->value]);
        $canceller = $this->createUserWithPermissions([PermissionName::CancelAmbassadorEarnings->value]);

        Livewire::actingAs($approverOnly)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->set('cancellationReason', 'Motif suffisant')
            ->call('cancelSelectedEarnings');
        $this->assertSame(AmbassadorEarningStatus::Pending, $earning->fresh()->status);

        Livewire::actingAs($canceller)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->set('cancellationReason', 'abc')
            ->call('cancelSelectedEarnings')
            ->assertHasErrors('cancellationReason');
        $this->assertSame(AmbassadorEarningStatus::Pending, $earning->fresh()->status);
    }

    public function test_a_missing_or_deactivated_charges_account_refuses_the_cancellation_and_cancels_nothing(): void
    {
        $this->chargesAccount(isActive: false);
        $ambassador = Ambassador::factory()->create();
        $reservedEarning = $this->createReservedPendingEarning(400, $ambassador);
        $unreservedEarning = AmbassadorEarning::factory()->for($ambassador)->create();
        $user = $this->createUserWithPermissions([PermissionName::CancelAmbassadorEarnings->value]);

        Livewire::actingAs($user)->test(AmbassadorEarningsDialog::class, ['ambassadorId' => $ambassador->id, 'validationMode' => true])
            ->set('cancellationReason', 'Motif suffisant')
            ->call('cancelSelectedEarnings')
            ->assertHasErrors('cancellation');

        $this->assertSame(AmbassadorEarningStatus::Pending, $reservedEarning->fresh()->status);
        $this->assertSame(AmbassadorEarningStatus::Pending, $unreservedEarning->fresh()->status);
    }

    public function test_only_pending_unpaid_commissions_of_the_beneficiary_can_be_cancelled(): void
    {
        $this->chargesAccount();
        $ambassador = Ambassador::factory()->create();
        $approvedEarning = AmbassadorEarning::factory()->for($ambassador)->approved()->create();
        $otherAmbassadorEarning = AmbassadorEarning::factory()->for(Ambassador::factory()->create())->create();
        $user = $this->createUserWithPermissions([PermissionName::CancelAmbassadorEarnings->value]);

        $cancelledCount = app(AmbassadorEarningService::class)->cancelEarningsManually(
            $ambassador,
            [$approvedEarning->id, $otherAmbassadorEarning->id],
            $user,
            'Test annulation',
        );

        $this->assertSame(0, $cancelledCount);
        $this->assertSame(AmbassadorEarningStatus::Approved, $approvedEarning->fresh()->status);
        $this->assertSame(AmbassadorEarningStatus::Pending, $otherAmbassadorEarning->fresh()->status);
    }
}
