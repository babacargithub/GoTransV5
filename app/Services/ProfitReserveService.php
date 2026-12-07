<?php

namespace App\Services;

use App\Enums\AccountTransactionCategory;
use App\Enums\ReserveMovementType;
use App\Exceptions\InsufficientAccountBalanceException;
use App\Models\Account;
use App\Models\Caisse;
use App\Models\ReserveMovement;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Takes saved profit out of the caisses into a reserve, and brings it back.
 *
 * The money leaves (or re-enters) both a caisse and the "Bénéfices" account, so the
 * caisses/accounts invariant keeps holding; the reserve ledger sits outside of it. Both
 * directions are Internal, so they are neither an expense nor a revenue in profit reports.
 */
class ProfitReserveService
{
    public function __construct(private readonly AccountService $accountService) {}

    /**
     * @param  array<int, int>  $amountByCaisseId  caisse id => amount to take from it
     *
     * @throws InvalidArgumentException on invalid amounts or a closed/locked caisse
     * @throws InsufficientAccountBalanceException if a caisse or "Bénéfices" cannot cover the amount
     */
    public function setAside(CarbonInterface $month, array $amountByCaisseId, string $location, ?int $userId = null): ReserveMovement
    {
        $totalAmount = (int) array_sum($amountByCaisseId);
        $location = trim($location);
        $userId ??= auth()->id();

        if ($location === '') {
            throw new InvalidArgumentException('Indiquez où l\'argent est conservé.');
        }

        return DB::transaction(function () use ($month, $amountByCaisseId, $totalAmount, $location, $userId): ReserveMovement {
            $benefitsAccount = $this->benefitsAccount();
            $caisseNamesById = Caisse::query()->whereIn('id', array_keys($amountByCaisseId))->pluck('name', 'id');

            $reserveMovement = ReserveMovement::create([
                'movement_type' => ReserveMovementType::SetAside,
                'month' => $month->copy()->startOfMonth()->toDateString(),
                'amount' => $totalAmount,
                'location' => $location,
                'caisse_breakdown' => collect($amountByCaisseId)
                    ->map(fn (int $amount, int $caisseId): array => ['caisseId' => $caisseId, 'caisseName' => $caisseNamesById[$caisseId] ?? '', 'amount' => $amount])
                    ->values()
                    ->all(),
                'user_id' => $userId,
            ]);

            $this->accountService->processMultiSourceSortieDeCaisse(
                $amountByCaisseId,
                [$benefitsAccount->id => $totalAmount],
                'Mise en réserve — '.$this->monthLabel($month)." ({$location})",
                ReserveMovementType::SetAside->ledgerReferenceType(),
                $reserveMovement->id,
                $userId,
                AccountTransactionCategory::Internal,
            );

            return $reserveMovement;
        });
    }

    /**
     * Bring money of one set-aside back into a caisse.
     *
     * @throws InvalidArgumentException on an invalid amount, a missing reason or a closed/locked caisse
     */
    public function returnToCaisse(ReserveMovement $setAside, Caisse $caisse, int $amount, string $reason, ?int $userId = null): ReserveMovement
    {
        $reason = trim($reason);
        $userId ??= auth()->id();

        if ($reason === '') {
            throw new InvalidArgumentException('Le motif du retour est obligatoire.');
        }

        return DB::transaction(function () use ($setAside, $caisse, $amount, $reason, $userId): ReserveMovement {
            $lockedSetAside = ReserveMovement::query()->whereKey($setAside->id)->lockForUpdate()->firstOrFail();
            $lockedCaisse = Caisse::query()->whereKey($caisse->id)->lockForUpdate()->firstOrFail();

            if ($lockedSetAside->movement_type !== ReserveMovementType::SetAside) {
                throw new InvalidArgumentException('Seule une mise en réserve peut être retournée en caisse.');
            }

            if ($amount <= 0 || $amount > $lockedSetAside->remainingAmount()) {
                throw new InvalidArgumentException("Le montant doit être compris entre 1 et {$lockedSetAside->remainingAmount()} F.");
            }

            if ($lockedCaisse->closed || $lockedCaisse->isLockedForToday()) {
                throw new InvalidArgumentException("La caisse «{$lockedCaisse->name}» est fermée ou clôturée pour aujourd'hui.");
            }

            $reserveMovement = $lockedSetAside->returns()->create([
                'movement_type' => ReserveMovementType::Return,
                'month' => $lockedSetAside->month,
                'amount' => $amount,
                'location' => $lockedSetAside->location,
                'caisse_breakdown' => [['caisseId' => $lockedCaisse->id, 'caisseName' => $lockedCaisse->name, 'amount' => $amount]],
                'reason' => $reason,
                'user_id' => $userId,
            ]);

            $label = 'Retour de réserve — '.$this->monthLabel($lockedSetAside->month)." : {$reason}";

            $this->accountService->depositToCaisseAndCreditAccount(
                $lockedCaisse,
                $this->benefitsAccount(),
                $amount,
                $label,
                $label,
                ReserveMovementType::Return->ledgerReferenceType(),
                $reserveMovement->id,
                $userId,
                AccountTransactionCategory::Internal,
            );

            return $reserveMovement;
        });
    }

    public function benefitsAccount(): Account
    {
        return Account::query()->where('name', DepartProfitAllocationService::BENEFITS_ACCOUNT_NAME)->first()
            ?? throw new RuntimeException('Le compte «'.DepartProfitAllocationService::BENEFITS_ACCOUNT_NAME.'» est introuvable : lancez les migrations.');
    }

    private function monthLabel(CarbonInterface $month): string
    {
        return $month->copy()->locale('fr')->translatedFormat('F Y');
    }
}
