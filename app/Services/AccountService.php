<?php

namespace App\Services;

use App\Data\Account\AccountTransactionsResultDTO;
use App\Enums\AccountNature;
use App\Enums\AccountTransactionCategory;
use App\Enums\AccountTransactionType;
use App\Enums\AccountType;
use App\Enums\CaisseCode;
use App\Enums\CaisseTransactionType;
use App\Enums\ExpenseTypeCode;
use App\Exceptions\InsufficientAccountBalanceException;
use App\Exceptions\InvariantException;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\Booking;
use App\Models\Caisse;
use App\Models\CaisseTransaction;
use App\Models\DepartCostReport;
use App\Models\ExpenseType;
use App\Models\Ticket;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Generic chart-of-accounts ledger, paired with the Caisse (physical till) ledger.
 *
 * Financial invariant: SUM(account.balance) == SUM(caisse.balance) must hold before
 * and after every operation exposed here. Every paired caisse+account operation runs
 * inside a DB::transaction and ends with assertGlobalInvariantHolds() so a violation
 * rolls the whole operation back rather than persisting inconsistent balances — this
 * matters in particular for RecordTicketPaymentInCaisse, a queued job that may retry.
 *
 * Every transaction row records the initiating user_id. Callers running inside an
 * authenticated back-office request may omit it (it defaults to auth()->id()); a
 * queued job has no session, so it must resolve and pass the actor explicitly at
 * dispatch time (null for a fully-automatic transaction with no staff actor, e.g.
 * a caisse deposit triggered by an online Wave/OM payment webhook).
 */
class AccountService
{
    // ── Display / management ─────────────────────────────────────────────────

    /**
     * Return all accounts, ready for display.
     */
    public function getAllAccountsForDisplay(): Collection
    {
        return Account::query()
            ->orderBy('account_type')
            ->orderBy('name')
            ->get();
    }

    /**
     * Return transactions for an account, ordered newest-first.
     * Optionally filter by date range (date_from / date_to) and transaction type (CREDIT / DEBIT).
     */
    public function getAccountTransactions(Account $account, array $filters = []): AccountTransactionsResultDTO
    {
        $baseQuery = $account->transactions();

        // A départ profit share moves no cash, so it is listed under the départ date. Every other
        // entry stays listed on the day it was recorded, like its caisse movement.
        $historyDateSql = "COALESCE(CASE WHEN reference_type = '".DepartProfitAllocationService::REFERENCE_TYPE."' THEN accounting_date END, DATE(created_at))";

        if (! empty($filters['date_from'])) {
            $baseQuery->whereRaw($historyDateSql.' >= ?', [$filters['date_from']]);
        }

        if (! empty($filters['date_to'])) {
            $baseQuery->whereRaw($historyDateSql.' <= ?', [$filters['date_to']]);
        }

        if (! empty($filters['type']) && in_array($filters['type'], ['CREDIT', 'DEBIT'], strict: true)) {
            $baseQuery->where('transaction_type', $filters['type']);
        }

        $transactions = (clone $baseQuery)->orderByDesc('created_at')->get();

        $totalDeposits = (int) (clone $baseQuery)
            ->where('transaction_type', AccountTransactionType::Credit->value)
            ->sum('amount');

        $totalWithdrawals = (int) (clone $baseQuery)
            ->where('transaction_type', AccountTransactionType::Debit->value)
            ->sum('amount');

        return new AccountTransactionsResultDTO(
            transactions: $transactions,
            totalDeposits: $totalDeposits,
            totalWithdrawals: $totalWithdrawals,
        );
    }

    /**
     * Create a new account with the given attributes (balance defaults to 0).
     */
    public function createAccount(array $attributes): Account
    {
        return Account::create(array_merge(['balance' => 0], $attributes));
    }

    /**
     * Update the editable fields of an account (name and is_active only).
     * Balance can never be changed directly — use credit/debit instead.
     */
    public function updateAccount(Account $account, array $attributes): Account
    {
        $account->update($attributes);

        return $account;
    }

    /**
     * Delete an account.
     *
     * @throws \RuntimeException if the account balance is non-zero, to prevent orphaned funds
     */
    public function deleteAccount(Account $account): void
    {
        if ($account->balance !== 0) {
            throw new \RuntimeException(
                "Impossible de supprimer le compte «{$account->name}» : solde non nul ({$account->balance} F). "
                .'Videz le solde avant de supprimer ce compte.'
            );
        }

        $account->delete();
    }

    // ── Pure account operations (no caisse change) ──────────────────────────

    /**
     * Credit an account — money flows IN, balance increases.
     *
     * @throws InvalidArgumentException if amount is not positive
     */
    public function credit(
        Account $account,
        int $amount,
        string $label,
        string $referenceType = 'MANUAL',
        ?int $referenceId = null,
        ?int $userId = null,
        ?AccountTransactionCategory $categoryOverride = null,
        ?CarbonInterface $accountingDate = null,
    ): AccountTransaction {
        if ($amount <= 0) {
            throw new InvalidArgumentException(
                "Le montant à créditer doit être un entier strictement positif. Reçu : {$amount}."
            );
        }

        $accountTransaction = $account->transactions()->create([
            'amount' => $amount,
            'transaction_type' => AccountTransactionType::Credit,
            'category' => $categoryOverride ?? $this->determineCategory($account, AccountTransactionType::Credit, $referenceType),
            'accounting_date' => $accountingDate,
            'label' => $label,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'user_id' => $userId ?? auth()->id(),
        ]);

        $account->updateBalanceFromLedger();

        return $accountTransaction;
    }

    /**
     * Debit an account — money flows OUT, balance decreases.
     *
     * @throws InvalidArgumentException if amount is not positive
     * @throws InsufficientAccountBalanceException if the debit would make balance negative
     */
    public function debit(
        Account $account,
        int $amount,
        string $label,
        string $referenceType = 'MANUAL',
        ?int $referenceId = null,
        ?int $userId = null,
        ?AccountTransactionCategory $categoryOverride = null,
        ?int $expenseTypeId = null,
        ?CarbonInterface $accountingDate = null,
    ): AccountTransaction {
        if ($amount <= 0) {
            throw new InvalidArgumentException(
                "Le montant à débiter doit être un entier strictement positif. Reçu : {$amount}."
            );
        }

        $account->refresh();

        if ($account->balance < $amount) {
            throw new InsufficientAccountBalanceException(
                "Solde insuffisant pour le compte «{$account->name}». "
                ."Disponible : {$account->balance} F — Requis : {$amount} F."
            );
        }

        $accountTransaction = $account->transactions()->create([
            'amount' => $amount,
            'transaction_type' => AccountTransactionType::Debit,
            'category' => $categoryOverride ?? $this->determineCategory($account, AccountTransactionType::Debit, $referenceType),
            'expense_type_id' => $expenseTypeId,
            'accounting_date' => $accountingDate,
            'label' => $label,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'user_id' => $userId ?? auth()->id(),
        ]);

        $account->updateBalanceFromLedger();

        return $accountTransaction;
    }

    /**
     * Classify a transaction being created right now as Revenue, Expense, or
     * Internal — see AccountTransactionCategory. INTER_ACCOUNT_TRANSFER always
     * wins regardless of account nature: it is a reallocation, never a real
     * cash-in/cash-out event. Otherwise a credit into an Income-nature account
     * is Revenue, a debit out of an Expense-nature account is Expense, and
     * everything else (Management accounts, a debit on Income, a credit on
     * Expense) is Internal.
     */
    private function determineCategory(
        Account $account,
        AccountTransactionType $transactionType,
        string $referenceType,
    ): AccountTransactionCategory {
        if ($referenceType === 'INTER_ACCOUNT_TRANSFER') {
            return AccountTransactionCategory::Internal;
        }

        $nature = $account->account_type->nature();

        return match (true) {
            $nature === AccountNature::Income && $transactionType === AccountTransactionType::Credit => AccountTransactionCategory::Revenue,
            $nature === AccountNature::Expense && $transactionType === AccountTransactionType::Debit => AccountTransactionCategory::Expense,
            default => AccountTransactionCategory::Internal,
        };
    }

    /**
     * Transfer an amount from one account to another without touching any caisse.
     *
     * Defaults reference_type to INTER_ACCOUNT_TRANSFER — ProfitService relies on
     * this to exclude internal reallocations from revenue/expense totals, so only
     * pass a different reference_type if this transfer genuinely isn't one (rare).
     *
     * @return array{debit: AccountTransaction, credit: AccountTransaction}
     *
     * @throws InsufficientAccountBalanceException if the source account has insufficient balance
     */
    public function transferBetweenAccounts(
        Account $fromAccount,
        Account $toAccount,
        int $amount,
        string $label,
        string $referenceType = 'INTER_ACCOUNT_TRANSFER',
        ?int $referenceId = null,
        ?int $userId = null,
        ?CarbonInterface $accountingDate = null,
    ): array {
        $userId ??= auth()->id();

        return DB::transaction(function () use ($fromAccount, $toAccount, $amount, $label, $referenceType, $referenceId, $userId, $accountingDate): array {
            $debitTransaction = $this->debit($fromAccount, $amount, $label, $referenceType, $referenceId, $userId, accountingDate: $accountingDate);
            $creditTransaction = $this->credit($toAccount, $amount, $label, $referenceType, $referenceId, $userId, accountingDate: $accountingDate);

            return [
                'debit' => $debitTransaction,
                'credit' => $creditTransaction,
            ];
        });
    }

    // ── Paired caisse + account operations ──────────────────────────────────

    /**
     * Deposit into a caisse AND simultaneously credit an account.
     *
     * These two operations MUST always be performed together to preserve the
     * company-wide invariant: SUM(account balances) == SUM(caisse balances).
     * Wrapped in DB::transaction so a retried caller (e.g. a queued job) never
     * leaves the two ledgers out of sync.
     *
     * @return array{caisse_transaction: CaisseTransaction, account_transaction: AccountTransaction}
     */
    public function depositToCaisseAndCreditAccount(
        Caisse $caisse,
        Account $account,
        int $amount,
        string $caisseLabel,
        string $accountLabel,
        string $referenceType = 'MANUAL',
        ?int $referenceId = null,
        ?int $userId = null,
        ?AccountTransactionCategory $categoryOverride = null,
    ): array {
        if ($amount <= 0) {
            throw new InvalidArgumentException(
                "Le montant doit être un entier strictement positif. Reçu : {$amount}."
            );
        }

        $userId ??= auth()->id();

        return DB::transaction(function () use ($caisse, $account, $amount, $caisseLabel, $accountLabel, $referenceType, $referenceId, $userId, $categoryOverride): array {
            $caisseTransaction = $caisse->transactions()->create([
                'amount' => $amount,
                'transaction_type' => CaisseTransactionType::Deposit,
                'label' => $caisseLabel,
                'user_id' => $userId,
            ]);
            $caisse->updateBalanceFromLedger();

            $accountTransaction = $this->credit($account, $amount, $accountLabel, $referenceType, $referenceId, $userId, $categoryOverride);

            $this->assertGlobalInvariantHolds();

            return [
                'caisse_transaction' => $caisseTransaction,
                'account_transaction' => $accountTransaction,
            ];
        });
    }

    /**
     * Withdraw from a caisse AND simultaneously debit an account.
     *
     * @return array{caisse_transaction: CaisseTransaction, account_transaction: AccountTransaction}
     *
     * @throws InsufficientAccountBalanceException if the account has insufficient balance
     */
    public function withdrawFromCaisseAndDebitAccount(
        Caisse $caisse,
        Account $account,
        int $amount,
        string $caisseLabel,
        string $accountLabel,
        string $referenceType = 'MANUAL',
        ?int $referenceId = null,
        ?int $userId = null,
        ?AccountTransactionCategory $categoryOverride = null,
        ?int $expenseTypeId = null,
    ): array {
        if ($amount <= 0) {
            throw new InvalidArgumentException(
                "Le montant doit être un entier strictement positif. Reçu : {$amount}."
            );
        }

        $userId ??= auth()->id();

        return DB::transaction(function () use ($caisse, $account, $amount, $caisseLabel, $accountLabel, $referenceType, $referenceId, $userId, $categoryOverride, $expenseTypeId): array {
            $accountTransaction = $this->debit($account, $amount, $accountLabel, $referenceType, $referenceId, $userId, $categoryOverride, $expenseTypeId);

            $caisseTransaction = $caisse->transactions()->create([
                'amount' => $amount,
                'transaction_type' => CaisseTransactionType::Withdraw,
                'label' => $caisseLabel,
                'user_id' => $userId,
            ]);
            $caisse->updateBalanceFromLedger();

            $this->assertGlobalInvariantHolds();

            return [
                'caisse_transaction' => $caisseTransaction,
                'account_transaction' => $accountTransaction,
            ];
        });
    }

    // ── Entrée de caisse ────────────────────────────────────────────────────

    /**
     * Process an "entrée de caisse" (cash-in): deposit into a caisse and credit
     * a single account.
     *
     * $categoryOverride forces the persisted category instead of letting
     * determineCategory() infer it from the credited account's nature — use it
     * whenever the caller (or the back-office form) already knows the real
     * nature of the operation, e.g. a "Paiement colis" shortcut.
     *
     * @throws InvalidArgumentException if amount is not positive
     */
    public function processEntreeDeCaisse(
        Caisse $caisse,
        Account $account,
        int $amount,
        string $label,
        ?int $userId = null,
        ?AccountTransactionCategory $categoryOverride = null,
    ): void {
        if ($amount <= 0) {
            throw new InvalidArgumentException(
                "Le montant de l'entrée de caisse doit être un entier strictement positif. Reçu : {$amount}."
            );
        }

        $this->depositToCaisseAndCreditAccount(
            caisse: $caisse,
            account: $account,
            amount: $amount,
            caisseLabel: $label,
            accountLabel: $label,
            referenceType: 'ENTREE_DE_CAISSE',
            userId: $userId,
            categoryOverride: $categoryOverride,
        );
    }

    // ── Sortie de caisse ────────────────────────────────────────────────────

    /**
     * Process a "sortie de caisse" (cash-out): withdraw from a caisse and debit
     * a list of accounts sequentially until the full amount is covered.
     *
     * Accounts are debited in the given order, each up to its full balance, until
     * the amount is covered.
     *
     * $categoryOverride forces the persisted category on every one of those
     * debits instead of letting determineCategory() infer it from each
     * account's nature — a single sortie is one operation (e.g. "Location de
     * bus"), so it gets one category applied uniformly even if it's split
     * across several accounts.
     *
     * @param  int[]  $orderedAccountIds  Account IDs to debit, in the order provided by the user
     *
     * @throws InvalidArgumentException if amount is not positive
     * @throws InsufficientAccountBalanceException|\Throwable if any individual account debit fails
     */
    public function processSortieDeCaisse(
        Caisse $caisse,
        int $amount,
        string $label,
        array $orderedAccountIds,
        ?int $userId = null,
        ?AccountTransactionCategory $categoryOverride = null,
        ?int $expenseTypeId = null,
        ?CarbonInterface $accountingDate = null,
    ): void {
        if ($amount <= 0) {
            throw new InvalidArgumentException(
                "Le montant de la sortie de caisse doit être un entier strictement positif. Reçu : {$amount}."
            );
        }

        $userId ??= auth()->id();

        DB::transaction(function () use ($caisse, $amount, $label, $orderedAccountIds, $userId, $categoryOverride, $expenseTypeId, $accountingDate): void {
            $caisse->transactions()->create([
                'amount' => $amount,
                'transaction_type' => CaisseTransactionType::Withdraw,
                'label' => $label,
                'user_id' => $userId,
            ]);
            $caisse->updateBalanceFromLedger();

            $remainingAmount = $amount;
            $accountsById = Account::whereIn('id', $orderedAccountIds)->get()->keyBy('id');

            foreach ($orderedAccountIds as $accountId) {
                if ($remainingAmount <= 0) {
                    break;
                }

                $account = $accountsById->get($accountId);

                if ($account === null) {
                    continue;
                }

                $amountToDebitFromThisAccount = min($account->balance, $remainingAmount);

                if ($amountToDebitFromThisAccount > 0) {
                    $this->debit($account, $amountToDebitFromThisAccount, $label, 'SORTIE_DE_CAISSE', null, $userId, $categoryOverride, $expenseTypeId, $accountingDate);
                    $remainingAmount -= $amountToDebitFromThisAccount;
                }
            }

            $this->assertGlobalInvariantHolds();
        });
    }

    /**
     * Process one "sortie de caisse" funded by several caisses and booked against several
     * accounts, with an explicit amount for each (unlike processSortieDeCaisse(), which
     * debits accounts sequentially). Money-out, so every precondition is re-checked on rows
     * locked inside the transaction and any violation throws, rolling everything back.
     *
     * One WITHDRAW per caisse and one DEBIT per account are written, so
     * SUM(caisse amounts) must equal SUM(account amounts).
     *
     * @param  array<int, int>  $amountByCaisseId  caisse id => amount to withdraw
     * @param  array<int, int>  $amountByAccountId  account id => amount to debit
     *
     * @throws InvalidArgumentException on empty/non-positive amounts or mismatching totals
     * @throws InsufficientAccountBalanceException if a caisse or an account cannot cover its amount
     * @throws InvariantException if the global caisse/account invariant would break
     */
    public function processMultiSourceSortieDeCaisse(
        array $amountByCaisseId,
        array $amountByAccountId,
        string $label,
        string $referenceType,
        ?int $referenceId,
        ?int $userId = null,
        ?AccountTransactionCategory $categoryOverride = null,
        ?int $expenseTypeId = null,
        ?CarbonInterface $accountingDate = null,
    ): void {
        if ($amountByCaisseId === [] || $amountByAccountId === []) {
            throw new InvalidArgumentException('Au moins une caisse et un compte à débiter sont requis.');
        }

        foreach ([...$amountByCaisseId, ...$amountByAccountId] as $amount) {
            if (! is_int($amount) || $amount <= 0) {
                throw new InvalidArgumentException('Chaque montant à débiter doit être un entier strictement positif.');
            }
        }

        $totalFromCaisses = array_sum($amountByCaisseId);
        $totalFromAccounts = array_sum($amountByAccountId);

        if ($totalFromCaisses !== $totalFromAccounts) {
            throw new InvalidArgumentException(
                "Le total des caisses ({$totalFromCaisses} F) doit être égal au total des comptes ({$totalFromAccounts} F)."
            );
        }

        $userId ??= auth()->id();

        DB::transaction(function () use ($amountByCaisseId, $amountByAccountId, $label, $referenceType, $referenceId, $userId, $categoryOverride, $expenseTypeId, $accountingDate): void {
            $caissesById = Caisse::whereIn('id', array_keys($amountByCaisseId))->lockForUpdate()->get()->keyBy('id');
            $accountsById = Account::whereIn('id', array_keys($amountByAccountId))->lockForUpdate()->get()->keyBy('id');

            if ($caissesById->count() !== count($amountByCaisseId) || $accountsById->count() !== count($amountByAccountId)) {
                throw new InvalidArgumentException('Une caisse ou un compte sélectionné est introuvable.');
            }

            foreach ($amountByCaisseId as $caisseId => $amount) {
                $caisse = $caissesById->get($caisseId);

                if ($caisse->closed || $caisse->isLockedForToday()) {
                    throw new InvalidArgumentException("La caisse «{$caisse->name}» est fermée ou clôturée pour aujourd'hui.");
                }

                if ($caisse->balance < $amount) {
                    throw new InsufficientAccountBalanceException(
                        "Solde insuffisant pour la caisse «{$caisse->name}». Disponible : {$caisse->balance} F — Requis : {$amount} F."
                    );
                }
            }

            foreach ($amountByAccountId as $accountId => $amount) {
                $account = $accountsById->get($accountId);

                if (! $account->is_active) {
                    throw new InvalidArgumentException("Le compte «{$account->name}» est désactivé.");
                }

                $this->debit($account, $amount, $label, $referenceType, $referenceId, $userId, $categoryOverride, $expenseTypeId, $accountingDate);
            }

            foreach ($amountByCaisseId as $caisseId => $amount) {
                $caisse = $caissesById->get($caisseId);

                $caisse->transactions()->create([
                    'amount' => $amount,
                    'transaction_type' => CaisseTransactionType::Withdraw,
                    'label' => $label,
                    'user_id' => $userId,
                ]);
                $caisse->updateBalanceFromLedger();
            }

            $this->assertGlobalInvariantHolds();
        });
    }

    // ── Invariant verification ───────────────────────────────────────────────

    public function computeTotalAccountBalance(): int
    {
        return (int) Account::sum('balance');
    }

    public function computeTotalCaisseBalance(): int
    {
        return (int) Caisse::sum('balance');
    }

    public function isGlobalInvariantSatisfied(): bool
    {
        return $this->computeTotalAccountBalance() === $this->computeTotalCaisseBalance();
    }

    /**
     * @throws InvariantException if SUM(account.balance) ≠ SUM(caisse.balance)
     */
    public function assertGlobalInvariantHolds(): void
    {
        $totalAccountBalance = $this->computeTotalAccountBalance();
        $totalCaisseBalance = $this->computeTotalCaisseBalance();

        if ($totalAccountBalance !== $totalCaisseBalance) {
            throw new InvariantException(
                "Violation de l'invariant comptable : la somme des comptes ({$totalAccountBalance} F) "
                ."ne correspond pas à la somme des caisses ({$totalCaisseBalance} F). "
                .'Opération annulée.'
            );
        }
    }

    // ── Account lookup / provisioning ───────────────────────────────────────

    /**
     * Returns the single company-wide TicketSales account, creating it if needed.
     */
    public function getOrCreateTicketSalesAccount(): Account
    {
        return Account::firstOrCreate(
            ['account_type' => AccountType::TicketSales->value],
            [
                'name' => AccountType::TicketSales->label(),
                'balance' => 0,
                'is_active' => true,
            ]
        );
    }

    /**
     * Returns the single company-wide ParcelService account, creating it if needed.
     */
    public function getOrCreateParcelServiceAccount(): Account
    {
        return Account::firstOrCreate(
            ['account_type' => AccountType::ParcelService->value],
            [
                'name' => AccountType::ParcelService->label(),
                'balance' => 0,
                'is_active' => true,
            ]
        );
    }

    /**
     * Returns the single company-wide "Commissions ambassadeurs" account, creating it if needed.
     */
    public function getOrCreateAmbassadorCommissionsAccount(): Account
    {
        return Account::firstOrCreate(
            ['account_type' => AccountType::AmbassadorCommissions->value],
            [
                'name' => AccountType::AmbassadorCommissions->label(),
                'balance' => 0,
                'is_active' => true,
            ]
        );
    }

    // ── Ticket refund ────────────────────────────────────────────────────────

    /**
     * Reverse the ledger entry created by RecordTicketPaymentInCaisse when a
     * ticket is refunded — withdraws the original amount from the same caisse
     * it was deposited into and debits it back off the account it credited.
     *
     * It is an Expense only when the départ has left and its bilan is recorded:
     * that profit already includes the sale (see Booking::scopeCountedInTicketSales).
     * Before that the sale simply drops out of the ticket sales, so the entry is
     * Internal; counting it as an expense too would subtract it twice.
     *
     * Looks up the ORIGINAL credit's amount and account rather than
     * recomputing from the ticket's current price/payment method, so it stays
     * correct even if those changed since the sale. Idempotent: a ticket
     * already reversed (or never recorded in the first place, e.g. an
     * unrecognized payment method) is a no-op.
     *
     * @throws InsufficientAccountBalanceException if the credited account no
     *                                             longer holds enough balance to reverse (e.g. it was already spent) —
     *                                             the caller must decide whether that should block the refund.
     */
    public function reverseTicketSaleForRefund(Ticket $ticket, ?int $userId = null): ?AccountTransaction
    {
        $alreadyReversed = AccountTransaction::query()
            ->where('reference_type', 'TICKET_REFUND')
            ->where('reference_id', $ticket->id)
            ->exists();

        if ($alreadyReversed) {
            return null;
        }

        $originalCredit = AccountTransaction::query()
            ->whereIn('reference_type', ['TICKET_SALE', 'MANUAL_TICKET_PAYMENT'])
            ->where('reference_id', $ticket->id)
            ->where('transaction_type', AccountTransactionType::Credit->value)
            ->first();

        if ($originalCredit === null) {
            return null;
        }

        $caisseCode = CaisseCode::forTicketPaymentMethod($ticket->payment_method);
        $caisse = $caisseCode !== null ? Caisse::findByCode($caisseCode) : null;

        if ($caisse === null) {
            return null;
        }

        $account = Account::findOrFail($originalCredit->account_id);
        $label = "Remboursement billet #{$ticket->number}";
        $isSaleAlreadyInRecordedProfit = $this->isSaleAlreadyInRecordedProfit($ticket);

        $result = $this->withdrawFromCaisseAndDebitAccount(
            caisse: $caisse,
            account: $account,
            amount: $originalCredit->amount,
            caisseLabel: $label,
            accountLabel: $label,
            referenceType: 'TICKET_REFUND',
            referenceId: $ticket->id,
            userId: $userId,
            categoryOverride: $isSaleAlreadyInRecordedProfit ? AccountTransactionCategory::Expense : AccountTransactionCategory::Internal,
            expenseTypeId: $isSaleAlreadyInRecordedProfit ? ExpenseType::idForCode(ExpenseTypeCode::RemboursementTicket) : null,
        );

        return $result['account_transaction'];
    }

    private function isSaleAlreadyInRecordedProfit(Ticket $ticket): bool
    {
        // The booking is usually cancelled (soft deleted) by the time its refund is recorded.
        $depart = Booking::withTrashed()->where('ticket_id', $ticket->id)->first()?->depart;

        return $depart !== null
            && $depart->isPassed()
            && DepartCostReport::query()->where('depart_id', $depart->id)->exists();
    }
}
