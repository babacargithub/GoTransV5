<?php

namespace Tests\Concerns;

use App\Enums\AccountTransactionCategory;
use App\Enums\CaisseCode;
use App\Models\Account;
use App\Models\Caisse;
use App\Services\AccountService;

trait FundsManualPayouts
{
    /**
     * A caisse and an account holding at least the given amount, as a manual payout needs to take the money from.
     *
     * @return array{0: Caisse, 1: Account}
     */
    private function createFundedPayoutSources(int $amount = 100_000, CaisseCode $caisseCode = CaisseCode::TicketCash): array
    {
        $accountService = app(AccountService::class);
        $caisse = Caisse::findByCode($caisseCode);
        $account = $accountService->getOrCreateTicketSalesAccount();

        $accountService->depositToCaisseAndCreditAccount(
            caisse: $caisse,
            account: $account,
            amount: $amount,
            caisseLabel: 'Test',
            accountLabel: 'Test',
            categoryOverride: AccountTransactionCategory::Revenue,
        );

        return [$caisse->refresh(), $account->refresh()];
    }
}
