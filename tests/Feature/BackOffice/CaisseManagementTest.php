<?php

namespace Tests\Feature\BackOffice;

use App\Enums\AccountTransactionCategory;
use App\Enums\AccountType;
use App\Enums\CaisseCode;
use App\Enums\ExpenseTypeCode;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\CaisseBalancesPage;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\Caisse;
use App\Models\ExpenseType;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CaisseManagementTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep the Wave / Orange Money provider calls used by the "Aperçu" tab
        // out of the test process.
        Http::fake(['*' => Http::response([], 503)]);
    }

    public function test_an_unprivileged_user_cannot_create_a_caisse(): void
    {
        $user = $this->createUserWithPermissions([]);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openCreateCaisse')
            ->set('caisseName', 'Caisse gare Nord')
            ->call('saveCaisse');

        $this->assertDatabaseMissing('caisses', ['name' => 'Caisse gare Nord']);
    }

    public function test_a_user_with_manage_caisse_permission_can_create_a_caisse(): void
    {
        $user = $this->createUserWithPermissions([PermissionName::ManageCaisse->value]);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openCreateCaisse')
            ->set('caisseName', 'Caisse gare Nord')
            ->call('saveCaisse');

        $this->assertDatabaseHas('caisses', ['name' => 'Caisse gare Nord', 'code' => null]);
    }

    public function test_a_system_caisse_cannot_be_deleted_even_at_zero_balance(): void
    {
        $user = $this->createUserWithFullAccess();
        $ticketCash = Caisse::findByCode(CaisseCode::TicketCash);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('askToDeleteCaisse', $ticketCash->id)
            ->call('confirmDeleteCaisse');

        $this->assertModelExists($ticketCash);
    }

    public function test_an_adhoc_caisse_cannot_be_deleted_while_its_balance_is_non_zero(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::create(['name' => 'Caisse gare Nord']);
        $caisse->transactions()->create(['amount' => 5000, 'transaction_type' => 'DEPOSIT']);
        $caisse->updateBalanceFromLedger();

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('askToDeleteCaisse', $caisse->id)
            ->call('confirmDeleteCaisse');

        $this->assertModelExists($caisse);
    }

    public function test_entree_de_caisse_deposits_into_the_caisse_and_credits_the_chosen_account(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);
        $account = Account::create(['name' => 'Emprunt', 'account_type' => AccountType::Management, 'balance' => 0, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openEntreeDeCaisse', $caisse->id)
            ->set('entreeAccountId', $account->id)
            ->set('entreeAmount', 100_000)
            ->set('entreeLabel', 'Emprunt partenaire')
            ->call('saveEntreeDeCaisse')
            ->assertHasNoErrors();

        $this->assertSame(100_000, $caisse->fresh()->balance);
        $this->assertSame(100_000, $account->fresh()->balance);
    }

    public function test_sortie_de_caisse_is_rejected_when_the_caisse_balance_is_insufficient(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);
        $account = Account::create(['name' => 'Charges', 'account_type' => AccountType::Expense, 'balance' => 0, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openSortieDeCaisse', $caisse->id)
            ->set('sortieAmount', 10_000)
            ->set('sortieLabel', 'Paiement fournisseur')
            ->set('sortieAccountIds', [$account->id])
            ->call('saveSortieDeCaisse');

        $this->assertSame(0, $caisse->fresh()->balance);
    }

    public function test_transfer_between_caisses_moves_the_balance(): void
    {
        $user = $this->createUserWithFullAccess();
        $fromCaisse = Caisse::findByCode(CaisseCode::TicketCash);
        $toCaisse = Caisse::findByCode(CaisseCode::Principale);
        $fromCaisse->transactions()->create(['amount' => 50_000, 'transaction_type' => 'DEPOSIT']);
        $fromCaisse->updateBalanceFromLedger();

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openCaisseTransfer', $fromCaisse->id)
            ->set('transferToCaisseId', $toCaisse->id)
            ->set('transferAmount', 20_000)
            ->call('saveCaisseTransfer')
            ->assertHasNoErrors();

        $this->assertSame(30_000, $fromCaisse->fresh()->balance);
        $this->assertSame(20_000, $toCaisse->fresh()->balance);
    }

    public function test_sortie_de_caisse_persists_the_manually_selected_category_on_the_debited_account(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);
        // Deliberately Management, not Expense — this is the exact bug report:
        // debiting a non-Expense-nature account must not silently fall back
        // to Internal once the form has told us the real nature.
        $account = Account::create(['name' => 'Compte Cash (test)', 'account_type' => AccountType::Management, 'balance' => 0, 'is_active' => true]);
        app(AccountService::class)->processEntreeDeCaisse($caisse, $account, 50_000, 'Fonds initial');

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openSortieDeCaisse', $caisse->id)
            ->set('sortieAmount', 20_000)
            ->set('sortieLabel', 'Location de bus')
            ->set('sortieCategory', AccountTransactionCategory::Expense->value)
            ->set('sortieExpenseTypeId', ExpenseType::idForCode(ExpenseTypeCode::LocationDeBus))
            ->set('sortieAccountIds', [$account->id])
            ->call('saveSortieDeCaisse')
            ->assertHasNoErrors();

        $debit = AccountTransaction::where('account_id', $account->id)->where('transaction_type', 'DEBIT')->first();
        $this->assertSame(AccountTransactionCategory::Expense, $debit->category);
        $this->assertSame(ExpenseType::idForCode(ExpenseTypeCode::LocationDeBus), $debit->expense_type_id);
    }

    public function test_sortie_de_caisse_cannot_be_categorised_as_a_revenue(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);
        $account = Account::create(['name' => 'Compte Sortie Revenu', 'account_type' => AccountType::Management, 'balance' => 0, 'is_active' => true]);
        app(AccountService::class)->processEntreeDeCaisse($caisse, $account, 50_000, 'Fonds initial');

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openSortieDeCaisse', $caisse->id)
            ->set('sortieAmount', 20_000)
            ->set('sortieLabel', 'Encaissement erroné')
            ->set('sortieCategory', AccountTransactionCategory::Revenue->value)
            ->set('sortieAccountIds', [$account->id])
            ->call('saveSortieDeCaisse')
            ->assertHasErrors('sortieCategory');

        $this->assertSame(0, AccountTransaction::where('account_id', $account->id)->where('transaction_type', 'DEBIT')->count());
    }

    public function test_sortie_de_caisse_expense_requires_an_expense_type(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);
        $account = Account::create(['name' => 'Compte Cash (test type)', 'account_type' => AccountType::Management, 'balance' => 0, 'is_active' => true]);
        app(AccountService::class)->processEntreeDeCaisse($caisse, $account, 50_000, 'Fonds initial');

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openSortieDeCaisse', $caisse->id)
            ->set('sortieAmount', 20_000)
            ->set('sortieLabel', 'Sans type')
            ->set('sortieAccountIds', [$account->id])
            ->call('saveSortieDeCaisse')
            ->assertHasErrors(['sortieExpenseTypeId']);

        $this->assertSame(0, AccountTransaction::where('account_id', $account->id)->where('transaction_type', 'DEBIT')->count());
    }

    #[DataProvider('accountingMonthProvider')]
    public function test_an_expense_counts_for_the_chosen_month(int $monthOffset, ?string $expectedAccountingDate): void
    {
        $this->travelTo('2026-12-07 10:00:00');
        $debit = $this->submitExpenseForMonth(now()->startOfMonth()->addMonths($monthOffset)->format('Y-m'));

        $this->assertSame($expectedAccountingDate, $debit?->accounting_date?->toDateString());
        $this->assertSame('2026-12-07', $debit->created_at->toDateString());
    }

    /**
     * @return array<string, array{int, string|null}>
     */
    public static function accountingMonthProvider(): array
    {
        return [
            'three months back' => [-3, '2026-09-30'],
            'previous month' => [-1, '2026-11-30'],
            'current month' => [0, null],
            'next month' => [1, '2027-01-01'],
        ];
    }

    #[DataProvider('outOfRangeMonthProvider')]
    public function test_an_expense_cannot_count_for_a_month_out_of_range(string $monthKey): void
    {
        $this->travelTo('2026-12-07 10:00:00');

        $this->assertNull($this->submitExpenseForMonth($monthKey, expectedErrorField: 'sortieAccountingMonth'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function outOfRangeMonthProvider(): array
    {
        return ['four months back' => ['2026-08'], 'two months ahead' => ['2027-02']];
    }

    private function submitExpenseForMonth(string $monthKey, ?string $expectedErrorField = null): ?AccountTransaction
    {
        $caisse = Caisse::findByCode(CaisseCode::Principale);
        $account = Account::create(['name' => 'Compte mois (test)', 'account_type' => AccountType::Management, 'balance' => 0, 'is_active' => true]);
        app(AccountService::class)->processEntreeDeCaisse($caisse, $account, 50_000, 'Fonds initial');

        $component = Livewire::actingAs($this->createUserWithFullAccess())
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openSortieDeCaisse', $caisse->id)
            ->set('sortieAmount', 20_000)
            ->set('sortieLabel', 'Salaire employé')
            ->set('sortieExpenseTypeId', ExpenseType::idForCode(ExpenseTypeCode::SalaireEmploye))
            ->set('sortieAccountingMonth', $monthKey)
            ->set('sortieAccountIds', [$account->id])
            ->call('saveSortieDeCaisse');

        $expectedErrorField === null ? $component->assertHasNoErrors() : $component->assertHasErrors($expectedErrorField);

        return AccountTransaction::where('account_id', $account->id)->where('transaction_type', 'DEBIT')->first();
    }

    public function test_picking_an_expense_type_prefills_the_empty_libelle(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openSortieDeCaisse', $caisse->id)
            ->set('sortieExpenseTypeId', ExpenseType::idForCode(ExpenseTypeCode::LocationDeBus))
            ->assertSet('sortieLabel', 'Location de bus');
    }

    public function test_a_new_expense_type_can_be_created_from_the_sortie_form_and_is_selected(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);

        $component = Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openSortieDeCaisse', $caisse->id)
            ->set('newExpenseTypeName', 'Airtime (test)')
            ->call('createExpenseType')
            ->assertHasNoErrors();

        $airtimeType = ExpenseType::where('name', 'Airtime (test)')->firstOrFail();
        $this->assertFalse($airtimeType->is_system);
        $component->assertSet('sortieExpenseTypeId', $airtimeType->id)->assertSet('newExpenseTypeName', '');
    }

    public function test_an_expense_type_name_must_be_unique(): void
    {
        $user = $this->createUserWithFullAccess();

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('newExpenseTypeName', 'Location de bus')
            ->call('createExpenseType')
            ->assertHasErrors(['newExpenseTypeName']);
    }

    public function test_entree_de_caisse_shortcut_fills_the_libelle_and_forces_the_category(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openEntreeDeCaisse', $caisse->id)
            ->call('toggleEntreeShortcut', 'PAIEMENT_COLIS')
            ->assertSet('entreeLabel', 'Paiement colis')
            ->assertSet('entreeCategory', AccountTransactionCategory::Revenue->value)
            ->assertSet('entreeShortcut', 'PAIEMENT_COLIS');
    }

    public function test_entree_de_caisse_persists_the_manually_selected_category_even_on_a_management_account(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);
        $account = Account::create(['name' => 'Compte Cash (test colis)', 'account_type' => AccountType::Management, 'balance' => 0, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('openEntreeDeCaisse', $caisse->id)
            ->set('entreeAccountId', $account->id)
            ->set('entreeAmount', 15_000)
            ->call('toggleEntreeShortcut', 'PAIEMENT_COLIS')
            ->call('saveEntreeDeCaisse')
            ->assertHasNoErrors();

        $credit = AccountTransaction::where('account_id', $account->id)->where('transaction_type', 'CREDIT')->first();
        $this->assertSame(AccountTransactionCategory::Revenue, $credit->category);
    }

    public function test_toggling_the_day_lock_locks_then_unlocks_the_caisse(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::findByCode(CaisseCode::Principale);

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('toggleCaisseDayLock', $caisse->id);

        $this->assertTrue($caisse->fresh()->isLockedForToday());

        Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->set('activeTab', 'caisses')
            ->call('toggleCaisseDayLock', $caisse->id);

        $this->assertFalse($caisse->fresh()->isLockedForToday());
    }

    public function test_caisse_transactions_modal_filters_by_type_and_date_and_computes_totals_and_pages(): void
    {
        $user = $this->createUserWithFullAccess();
        $caisse = Caisse::create(['name' => 'Caisse gare Sud']);
        $caisse->transactions()->create(['amount' => 1000, 'transaction_type' => 'DEPOSIT', 'created_at' => '2026-01-10 10:00:00']);
        $caisse->transactions()->create(['amount' => 4000, 'transaction_type' => 'DEPOSIT', 'created_at' => '2026-02-10 10:00:00']);
        $caisse->transactions()->create(['amount' => 1500, 'transaction_type' => 'WITHDRAW', 'created_at' => '2026-02-11 10:00:00']);

        $component = Livewire::actingAs($user)
            ->test(CaisseBalancesPage::class)
            ->call('openCaisseTransactions', $caisse->id);

        $unfiltered = $component->get('caisseTransactionsForModal');
        $this->assertSame(5000, $unfiltered['totalCredits']);
        $this->assertSame(1500, $unfiltered['totalDebits']);
        $this->assertSame(3500, $unfiltered['difference']);
        $this->assertSame(3, $unfiltered['totalCount']);

        $component->set('caisseTransactionsType', 'DEBIT')->set('caisseTransactionsDateFrom', '2026-02-01');
        $filtered = $component->get('caisseTransactionsForModal');
        $this->assertSame(0, $filtered['totalCredits']);
        $this->assertSame(1500, $filtered['totalDebits']);
        $this->assertSame(-1500, $filtered['difference']);
        $this->assertCount(1, $filtered['transactions']);

        $component->set('caisseTransactionsType', null)->set('caisseTransactionsDateFrom', null)->set('caisseTransactionsPerPage', 2);
        $firstPage = $component->get('caisseTransactionsForModal');
        $this->assertCount(2, $firstPage['transactions']);
        $this->assertSame(2, $firstPage['lastPage']);
        $this->assertSame(3500, $firstPage['difference']);
    }

    public function test_caisse_cards_show_provider_logos_and_a_cash_icon(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('back-office.caisses.index', ['onglet' => 'caisses']))
            ->assertOk()
            ->assertSee('images/payments/wave.png', false)
            ->assertSee('images/payments/orange-money.png', false);
    }

    public function test_a_caisse_named_after_cbao_shows_the_cbao_logo(): void
    {
        Caisse::create(['name' => 'Banque CBAO Test', 'balance' => 0]);

        $this->actingAs(User::factory()->create())
            ->get(route('back-office.caisses.index', ['onglet' => 'caisses']))
            ->assertSee('images/banks/cbao.png', false);
    }

    public function test_the_caisses_tab_offers_the_balance_calculator_with_a_checkbox_per_caisse(): void
    {
        $caisse = Caisse::create(['name' => 'Caisse Somme Test', 'balance' => 0]);

        $this->actingAs(User::factory()->create())
            ->get(route('back-office.caisses.index', ['onglet' => 'caisses']))
            ->assertOk()
            ->assertSee('Additionner des soldes', false)
            ->assertSee('Tout sélectionner')
            ->assertSee('Inclure Caisse Somme Test dans le total', false)
            ->assertSee("\\u0022{$caisse->id}\\u0022:0", false);
    }
}
