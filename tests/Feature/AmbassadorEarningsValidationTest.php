<?php

namespace Tests\Feature;

use App\Enums\AmbassadorEarningStatus;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\AmbassadorEarningsDialog;
use App\Livewire\BackOffice\AmbassadorPayoutList;
use App\Models\Ambassador;
use App\Models\AmbassadorEarning;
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
}
