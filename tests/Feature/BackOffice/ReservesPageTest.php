<?php

namespace Tests\Feature\BackOffice;

use App\Enums\AccountType;
use App\Enums\ReserveMovementType;
use App\Livewire\BackOffice\ReservesPage;
use App\Models\Account;
use App\Models\Caisse;
use App\Models\ReserveMovement;
use App\Services\AccountService;
use App\Services\DepartProfitAllocationService;
use App\Services\ProfitService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class ReservesPageTest extends TestCase
{
    use DatabaseTransactions;

    private Account $benefitsAccount;

    private Caisse $caisse;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => Http::response([], 503)]);

        $this->benefitsAccount = Account::firstOrCreate(
            ['name' => DepartProfitAllocationService::BENEFITS_ACCOUNT_NAME],
            ['account_type' => AccountType::Management, 'balance' => 0, 'is_active' => true],
        );
        $this->caisse = Caisse::create(['name' => 'Caisse (test réserves)']);
        app(AccountService::class)->processEntreeDeCaisse($this->caisse, $this->benefitsAccount, 100_000, 'Bénéfice');
        $this->benefitsAccount->refresh();
    }

    private function setAside(int $amount): Testable
    {
        return Livewire::actingAs($this->createUserWithFullAccess())
            ->test(ReservesPage::class)
            ->call('openSetAside')
            ->set('setAsideLocation', 'Coffre')
            ->set("setAsideAmounts.{$this->caisse->id}", $amount)
            ->call('saveSetAside');
    }

    public function test_setting_profit_aside_takes_it_out_of_the_caisse_and_the_benefits_account_without_counting_an_expense(): void
    {
        $benefitsBalanceBefore = $this->benefitsAccount->balance;
        $expensesBefore = app(ProfitService::class)->computeProfit()->totalExpenses;

        $this->setAside(60_000)->assertHasNoErrors()->assertSet('showSetAsideModal', false);

        $movement = ReserveMovement::query()->latest('id')->first();
        $this->assertSame(ReserveMovementType::SetAside, $movement->movement_type);
        $this->assertSame(60_000, $movement->amount);
        $this->assertSame('Coffre', $movement->location);
        $this->assertSame(now()->startOfMonth()->subMonth()->toDateString(), $movement->month->toDateString());
        $this->assertSame(40_000, $this->caisse->refresh()->balance);
        $this->assertSame($benefitsBalanceBefore - 60_000, $this->benefitsAccount->refresh()->balance);
        $this->assertSame($expensesBefore, app(ProfitService::class)->computeProfit()->totalExpenses);
    }

    public function test_setting_aside_more_than_the_caisse_holds_changes_nothing(): void
    {
        $movementsCountBefore = ReserveMovement::count();

        $this->setAside(100_001)->assertHasErrors('setAsideAmounts');

        $this->assertSame($movementsCountBefore, ReserveMovement::count());
        $this->assertSame(100_000, $this->caisse->refresh()->balance);
    }

    public function test_setting_aside_more_than_the_benefits_account_holds_changes_nothing(): void
    {
        $otherAccount = Account::create(['name' => 'Autre (test réserves)', 'account_type' => AccountType::Management, 'balance' => 0, 'is_active' => true]);
        $amountAboveBenefits = $this->benefitsAccount->balance + 1;
        app(AccountService::class)->processEntreeDeCaisse($this->caisse, $otherAccount, $amountAboveBenefits, 'Autre argent');
        $movementsCountBefore = ReserveMovement::count();

        $this->setAside($amountAboveBenefits)->assertHasErrors('setAsideAmounts');

        $this->assertSame($movementsCountBefore, ReserveMovement::count());
        $this->assertSame(100_000 + $amountAboveBenefits, $this->caisse->refresh()->balance);
    }

    public function test_money_can_be_returned_to_a_caisse_but_never_more_than_what_is_still_in_reserve(): void
    {
        $page = $this->setAside(60_000);
        $setAside = ReserveMovement::query()->latest('id')->first();

        $page->call('openReturn', $setAside->id)
            ->set('returnCaisseId', $this->caisse->id)
            ->set('returnAmount', 25_000)
            ->set('returnReason', 'Réparation bus')
            ->call('saveReturn')
            ->assertHasNoErrors();

        $this->assertSame(65_000, $this->caisse->refresh()->balance);
        $this->assertSame(35_000, $setAside->refresh()->remainingAmount());

        $page->call('openReturn', $setAside->id)
            ->set('returnCaisseId', $this->caisse->id)
            ->set('returnAmount', 35_001)
            ->set('returnReason', 'Trop')
            ->call('saveReturn')
            ->assertHasErrors('returnAmount');

        $this->assertSame(65_000, $this->caisse->refresh()->balance);
    }

    public function test_a_return_requires_a_reason(): void
    {
        $page = $this->setAside(60_000);

        $page->call('openReturn', ReserveMovement::query()->latest('id')->value('id'))
            ->set('returnCaisseId', $this->caisse->id)
            ->set('returnAmount', 1_000)
            ->call('saveReturn')
            ->assertHasErrors('returnReason');

        $this->assertSame(40_000, $this->caisse->refresh()->balance);
    }

    public function test_users_without_full_access_cannot_open_the_page(): void
    {
        Livewire::actingAs($this->createUserWithPermissions([]))
            ->test(ReservesPage::class)
            ->assertForbidden();
    }
}
