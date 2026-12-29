<?php

namespace App\Services;

use App\Enums\AmbassadorEarningStatus;
use App\Enums\AmbassadorPayoutStatus;
use App\Enums\AmbassadorStatus;
use App\Exceptions\InsufficientAccountBalanceException;
use App\Models\Account;
use App\Models\Ambassador;
use App\Models\AmbassadorEarning;
use App\Models\AmbassadorPayout;
use App\Models\Amicale;
use App\Models\AppParams;
use App\Models\Caisse;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Records what the company owes an ambassador or an amicale (they share the earnings ledger): groups the approved
 * earnings internally under an AmbassadorPayout reference (no Wave call, so they can never be grouped twice).
 * Sending that reference to Wave is the job of WaveService; a payout made outside the app is recorded by
 * createManualPayoutForPayableEarnings().
 */
class EarningPayoutService
{
    public const string PAYMENT_REASON = 'Commissions Ambassadeur Globe One';

    public const int MAX_PAYMENT_REASON_LENGTH = 255;

    /**
     * Groups every payable earning of the ambassador under a new pending payout. Returns null when nothing
     * is payable. A null or blank payment reason falls back to PAYMENT_REASON.
     *
     * @throws DomainException when the ambassador has not signed the current contract
     * @throws InvalidArgumentException when the payment reason is longer than MAX_PAYMENT_REASON_LENGTH
     * @throws RuntimeException|Throwable when the earnings counted in the amount could not all be attached to the payout
     */
    public function createPayoutForPayableEarnings(Ambassador $ambassador, ?int $requestedByUserId = null, ?string $paymentReason = null): ?AmbassadorPayout
    {
        if (! $ambassador->hasSignedContract()) {
            throw new DomainException("L'ambassadeur {$ambassador->full_name} n'a pas signé son contrat : aucun paiement possible.");
        }

        $paymentReason = trim((string) $paymentReason) !== '' ? trim($paymentReason) : self::PAYMENT_REASON;

        if (mb_strlen($paymentReason) > self::MAX_PAYMENT_REASON_LENGTH) {
            throw new InvalidArgumentException('The payment reason cannot exceed '.self::MAX_PAYMENT_REASON_LENGTH.' characters.');
        }

        return DB::transaction(function () use ($ambassador, $requestedByUserId, $paymentReason): ?AmbassadorPayout {
            $payableEarnings = $this->payableEarnings($ambassador, lockForUpdate: true);

            $payableAmount = $this->sumPayableAmount($payableEarnings);

            if ($payableAmount === 0) {
                return null;
            }

            $payout = AmbassadorPayout::query()->create([
                'ambassador_id' => $ambassador->id,
                'amount' => $payableAmount,
                'wave_phone_number' => $ambassador->payout_phone_number,
                'payment_reason' => $paymentReason,
                'status' => AmbassadorPayoutStatus::Pending,
                'is_manual' => false,
                'idempotency_key' => (string) Str::uuid(),
                'requested_by_user_id' => $requestedByUserId,
            ]);

            $attachedEarningsCount = AmbassadorEarning::query()
                ->whereKey($payableEarnings->modelKeys())
                ->update(['ambassador_payout_id' => $payout->id]);

            if ($attachedEarningsCount !== $payableEarnings->count()) {
                throw new RuntimeException('Not every payable earning was attached to the payout.');
            }

            return $payout;
        });
    }

    /**
     * The single source of truth for what is still owed to the ambassador: approved earnings not yet attached
     * to any payout. Paid, pending and cancelled ones are left out, and so is any earning that already has a
     * payout reference, even when that payout failed (a failed payout is retried as a whole, its earnings must
     * never be counted twice). Every loaded earning is re-checked instead of trusting the query alone.
     *
     * @param  bool  $lockForUpdate  lock the rows until the surrounding transaction ends; only meaningful inside one
     */
    public function payableEarnings(Ambassador|Amicale $beneficiary, bool $lockForUpdate = false): Collection
    {
        $beneficiaryColumn = $this->beneficiaryColumnOf($beneficiary);

        $payableEarningsQuery = AmbassadorEarning::query()
            ->where($beneficiaryColumn, $beneficiary->id)
            ->payable();

        if ($lockForUpdate) {
            $payableEarningsQuery->lockForUpdate();
        }

        return $payableEarningsQuery->get()->filter(
            fn (AmbassadorEarning $earning): bool => $earning->{$beneficiaryColumn} === $beneficiary->id
                && $earning->status === AmbassadorEarningStatus::Approved
                && $earning->ambassador_payout_id === null
        )->values();
    }

    /**
     * The amount (in FCFA) the company currently owes the ambassador, summed from payableEarnings().
     * This figure becomes a debt, so an earning with an invalid amount stops everything.
     *
     * @throws InvalidArgumentException when a payable earning has an invalid amount
     */
    public function calculatePayableAmount(Ambassador|Amicale $beneficiary): int
    {
        return $this->sumPayableAmount($this->payableEarnings($beneficiary));
    }

    /**
     * Pays an ambassador by hand: records a payout made outside the app (from a caisse and an account chosen by the person recording it) for everything payable
     * to them. Nothing is sent anywhere. Same guards as the Wave payout (payable status, signed contract, minimum
     * amount), and the only way to pay is "everything payable", never a typed amount, so overpaying is impossible.
     * Callers are responsible for checking the permission to pay first.
     *
     * @throws DomainException when the ambassador cannot be paid now (status, contract, nothing payable, below the minimum, future date)
     * @throws Throwable when the payout could not be recorded; nothing is recorded in that case
     */
    public function payAmbassadorManually(
        Ambassador $ambassador,
        Caisse $caisse,
        Account $accountToDebit,
        CarbonInterface $paidOn,
        ?string $paymentReference,
        ?string $paymentNote,
        ?int $recordedByUserId,
    ): AmbassadorPayout {
        $this->refuseFutureDate($paidOn);

        if (! in_array($ambassador->status, AmbassadorStatus::payableStatuses(), true)) {
            throw new DomainException("L'ambassadeur {$ambassador->full_name} ne peut pas être payé (statut : {$ambassador->status->label()}).");
        }

        if (! $ambassador->hasSignedContract()) {
            throw new DomainException("L'ambassadeur {$ambassador->full_name} n'a pas signé son contrat : aucun paiement possible.");
        }

        $payableAmount = $this->calculatePayableAmount($ambassador);
        $minimumPayoutAmount = (AppParams::query()->first() ?? new AppParams(['data' => []]))->getAmbassadorMinimumPayoutAmount();

        if ($payableAmount <= 0) {
            throw new DomainException("Rien à payer à {$ambassador->full_name}.");
        }

        if ($payableAmount < $minimumPayoutAmount) {
            throw new DomainException("Le solde de {$ambassador->full_name} ({$payableAmount} FCFA) est inférieur au minimum de {$minimumPayoutAmount} FCFA.");
        }

        return $this->recordManualPayout($ambassador, $caisse, $accountToDebit, $paidOn, $paymentReference, $paymentNote, $recordedByUserId)
            ?? throw new DomainException("Rien à payer à {$ambassador->full_name}.");
    }

    /**
     * Pays an amicale by hand (see payAmbassadorManually). An amicale is paid what it earned even when its account was
     * deactivated since, and there is no minimum amount for it.
     *
     * @throws DomainException when nothing is payable or the date is in the future
     * @throws Throwable when the payout could not be recorded; nothing is recorded in that case
     */
    public function payAmicaleManually(
        Amicale $amicale,
        Caisse $caisse,
        Account $accountToDebit,
        CarbonInterface $paidOn,
        ?string $paymentReference,
        ?string $paymentNote,
        ?int $recordedByUserId,
    ): AmbassadorPayout {
        $this->refuseFutureDate($paidOn);

        if ($this->calculatePayableAmount($amicale) <= 0) {
            throw new DomainException("Rien à payer à {$amicale->name}.");
        }

        return $this->recordManualPayout($amicale, $caisse, $accountToDebit, $paidOn, $paymentReference, $paymentNote, $recordedByUserId)
            ?? throw new DomainException("Rien à payer à {$amicale->name}.");
    }

    private function refuseFutureDate(CarbonInterface $paidOn): void
    {
        if ($paidOn->isFuture() && ! $paidOn->isToday()) {
            throw new DomainException('La date du paiement ne peut pas être dans le futur.');
        }
    }

    /**
     * Records a payout made outside the app (from a caisse and an account chosen by the person recording it): groups every payable earning of the beneficiary
     * under a payout that is already settled, and marks those earnings paid. Nothing is sent anywhere. Returns null
     * when nothing is payable. The earnings are locked and counted again inside the transaction, so two people
     * recording at once cannot pay the same earning twice.
     *
     * @throws RuntimeException|Throwable when the earnings counted in the amount could not all be attached to the payout
     */
    private function recordManualPayout(
        Ambassador|Amicale $beneficiary,
        Caisse $caisse,
        Account $accountToDebit,
        CarbonInterface $paidOn,
        ?string $paymentReference,
        ?string $paymentNote,
        ?int $recordedByUserId,
    ): ?AmbassadorPayout {
        return DB::transaction(function () use ($beneficiary, $caisse, $accountToDebit, $paidOn, $paymentReference, $paymentNote, $recordedByUserId): ?AmbassadorPayout {
            $lockedCaisse = Caisse::query()->lockForUpdate()->findOrFail($caisse->id);
            $lockedAccount = Account::query()->lockForUpdate()->findOrFail($accountToDebit->id);

            if ($lockedCaisse->closed) {
                throw new DomainException("La caisse « {$lockedCaisse->name} » est fermée.");
            }

            if ($lockedCaisse->isLockedForToday()) {
                throw new DomainException("La journée est clôturée pour la caisse « {$lockedCaisse->name} » : aucune sortie possible aujourd'hui.");
            }

            if (! $lockedAccount->is_active) {
                throw new DomainException("Le compte « {$lockedAccount->name} » est désactivé.");
            }

            $payableEarnings = $this->payableEarnings($beneficiary, lockForUpdate: true);

            $payableAmount = $this->sumPayableAmount($payableEarnings);

            if ($payableAmount === 0) {
                return null;
            }

            if ($lockedCaisse->balance < $payableAmount) {
                throw new DomainException("Le solde de la caisse « {$lockedCaisse->name} » ({$lockedCaisse->balance} F) est insuffisant pour ce paiement de {$payableAmount} F.");
            }

            if ($lockedAccount->balance < $payableAmount) {
                throw new DomainException("Le solde du compte « {$lockedAccount->name} » ({$lockedAccount->balance} F) est insuffisant pour ce paiement de {$payableAmount} F.");
            }

            $paidAt = $paidOn->copy()->setTimeFrom(now());

            $payout = AmbassadorPayout::query()->create([
                $this->beneficiaryColumnOf($beneficiary) => $beneficiary->id,
                'amount' => $payableAmount,
                'status' => AmbassadorPayoutStatus::Success,
                'is_manual' => true,
                'caisse_id' => $lockedCaisse->id,
                'debited_account_id' => $lockedAccount->id,
                'payment_reference' => filled($paymentReference) ? trim($paymentReference) : null,
                'payment_note' => filled($paymentNote) ? trim($paymentNote) : null,
                'idempotency_key' => (string) Str::uuid(),
                'requested_by_user_id' => $recordedByUserId,
                'paid_at' => $paidAt,
            ]);

            $attachedEarningsCount = AmbassadorEarning::query()
                ->whereKey($payableEarnings->modelKeys())
                ->where('status', AmbassadorEarningStatus::Approved)
                ->whereNull('ambassador_payout_id')
                ->update([
                    'ambassador_payout_id' => $payout->id,
                    'status' => AmbassadorEarningStatus::Paid,
                    'paid_at' => $paidAt,
                ]);

            if ($attachedEarningsCount !== $payableEarnings->count()) {
                throw new RuntimeException('Not every payable earning was attached to the payout.');
            }

            // The cash-out is booked in the same transaction: if the caisse or the account refuses it, the whole
            // payout is rolled back and nothing is recorded.
            try {
                $isCashOutRecorded = app(AmbassadorCommissionAccountingService::class)->recordPayout($payout->refresh());
            } catch (InsufficientAccountBalanceException $insufficientBalance) {
                throw new DomainException($insufficientBalance->getMessage());
            }

            if (! $isCashOutRecorded) {
                throw new RuntimeException("The cash-out of payout {$payout->id} was not recorded.");
            }

            return $payout;
        });
    }

    private function beneficiaryColumnOf(Ambassador|Amicale $beneficiary): string
    {
        return $beneficiary instanceof Amicale ? 'amicale_id' : 'ambassador_id';
    }

    /**
     * Sums the given earnings, so a payout is always worth exactly the earnings attached to it.
     *
     * @param  Collection<int, AmbassadorEarning>  $payableEarnings
     *
     * @throws InvalidArgumentException when an earning has an invalid amount
     */
    private function sumPayableAmount(Collection $payableEarnings): int
    {
        $payableAmount = 0;

        foreach ($payableEarnings as $earning) {
            if (! is_int($earning->amount) || $earning->amount <= 0) {
                throw new InvalidArgumentException("Earning {$earning->id} has an invalid amount and cannot be paid.");
            }

            $payableAmount += $earning->amount;
        }

        return $payableAmount;
    }
}
