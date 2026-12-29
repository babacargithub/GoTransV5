<?php

namespace App\Livewire\BackOffice\Concerns;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Caisse;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;

/**
 * The caisses and accounts a manual payout can be taken from, for the payout forms: the person recording a payout
 * picks the caisse the money left and the account to debit.
 */
trait ListsPayoutSources
{
    /**
     * @return Collection<int, Caisse>
     */
    #[Computed]
    public function caisseOptions(): Collection
    {
        return Caisse::query()->where('closed', false)->orderBy('name')->get();
    }

    /**
     * @return Collection<int, Account>
     */
    #[Computed]
    public function accountOptions(): Collection
    {
        return Account::query()->where('is_active', true)->orderBy('name')->get();
    }

    /**
     * The account commissions are reserved in, offered as the default account to debit.
     */
    protected function commissionsAccountId(): ?int
    {
        return Account::query()->where('account_type', AccountType::AmbassadorCommissions->value)->value('id');
    }
}
