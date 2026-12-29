<?php

namespace App\Livewire\BackOffice;

use App\Enums\AmbassadorEarningStatus;
use App\Enums\AmbassadorPayoutStatus;
use App\Enums\AmbassadorStatus;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\Concerns\ListsPayoutSources;
use App\Models\Account;
use App\Models\Ambassador;
use App\Models\AmbassadorPayout;
use App\Models\Amicale;
use App\Models\Caisse;
use App\Services\AmbassadorPayoutRunService;
use App\Services\AmbassadorPerformanceService;
use App\Services\EarningPayoutService;
use App\Services\WaveService;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * Back office "Commissions ambassadeurs": who can be paid now, every payout with its status and failure
 * reason, and the two manual money-out actions (pay an ambassador, send a failed payout again). All business
 * rules live in {@see AmbassadorPayoutRunService} and {@see WaveService}; this component checks the permission
 * and surfaces the outcome.
 */
#[Layout('components.layouts.back-office')]
class AmbassadorPayoutList extends Component
{
    use ListsPayoutSources;
    use WithPagination;

    #[Url(as: 'statut')]
    public string $statusFilter = '';

    public bool $showValidationModal = false;

    public ?int $validatingAmbassadorId = null;

    public ?int $validatingAmicaleId = null;

    public bool $showManualPaymentModal = false;

    public ?int $manualPaymentAmbassadorId = null;

    public ?int $manualPaymentAmicaleId = null;

    public int|string|null $manualPaymentCaisseId = null;

    public int|string|null $manualPaymentAccountId = null;

    public string $manualPaidOn = '';

    public string $manualPaymentReference = '';

    public string $manualPaymentNote = '';

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function payouts(): LengthAwarePaginator
    {
        return app(AmbassadorPerformanceService::class)->paginatePayoutsForBackOffice(
            AmbassadorPayoutStatus::tryFrom($this->statusFilter),
        );
    }

    /**
     * @return array<string, string> status value => French label
     */
    #[Computed]
    public function statusOptions(): array
    {
        return collect(AmbassadorPayoutStatus::cases())
            ->mapWithKeys(fn (AmbassadorPayoutStatus $status): array => [$status->value => $status->label()])
            ->all();
    }

    #[Computed]
    public function minimumPayoutAmount(): int
    {
        return app(AmbassadorPayoutRunService::class)->minimumPayoutAmount();
    }

    /**
     * The active or suspended ambassadors who have something payable, with the amount and whether it reached the minimum.
     * An ambassador whose earnings hold an invalid amount is listed as blocked instead of hiding the error.
     *
     * @return list<array{ambassador: Ambassador, payableAmount: int|null, canBePaid: bool}>
     */
    #[Computed]
    public function ambassadorsWithPayableBalance(): array
    {
        $earningPayoutService = app(EarningPayoutService::class);

        return Ambassador::query()
            ->whereIn('status', AmbassadorStatus::payableStatuses())
            ->whereHas('earnings', fn ($earningsQuery) => $earningsQuery->payable())
            ->orderBy('first_name')
            ->get()
            ->map(function (Ambassador $ambassador) use ($earningPayoutService): array {
                try {
                    $payableAmount = $earningPayoutService->calculatePayableAmount($ambassador);
                } catch (DomainException) {
                    return ['ambassador' => $ambassador, 'payableAmount' => null, 'canBePaid' => false];
                }

                return [
                    'ambassador' => $ambassador,
                    'payableAmount' => $payableAmount,
                    'canBePaid' => $payableAmount >= max(1, $this->minimumPayoutAmount),
                ];
            })
            ->all();
    }

    /**
     * The active or suspended ambassadors with commissions still waiting for their delay to be over, with the sum
     * of those pending commissions, the ones with the most pending first.
     *
     * @return Collection<int, Ambassador>
     */
    #[Computed]
    public function ambassadorsWithPendingEarnings(): Collection
    {
        return Ambassador::query()
            ->whereIn('status', AmbassadorStatus::payableStatuses())
            ->whereHas('earnings', fn ($earningsQuery) => $earningsQuery->where('status', AmbassadorEarningStatus::Pending))
            ->withSum(['earnings as pending_earnings_total' => fn ($earningsQuery) => $earningsQuery->where('status', AmbassadorEarningStatus::Pending)], 'amount')
            ->withCount(['earnings as pending_earnings_count' => fn ($earningsQuery) => $earningsQuery->where('status', AmbassadorEarningStatus::Pending)])
            ->orderByDesc('pending_earnings_total')
            ->get();
    }

    /**
     * The amicales with commissions still waiting for their delay to be over, with the sum of those pending
     * commissions. Amicales share the ambassadors' earnings ledger, so they are validated the same way.
     *
     * @return Collection<int, Amicale>
     */
    #[Computed]
    public function amicalesWithPendingEarnings(): Collection
    {
        return Amicale::query()
            ->whereHas('earnings', fn ($earningsQuery) => $earningsQuery->where('status', AmbassadorEarningStatus::Pending))
            ->withSum(['earnings as pending_earnings_total' => fn ($earningsQuery) => $earningsQuery->where('status', AmbassadorEarningStatus::Pending)], 'amount')
            ->withCount(['earnings as pending_earnings_count' => fn ($earningsQuery) => $earningsQuery->where('status', AmbassadorEarningStatus::Pending)])
            ->orderByDesc('pending_earnings_total')
            ->get();
    }

    /**
     * The amicales who have something payable (no minimum applies to them), with the amount. An amicale whose
     * earnings hold an invalid amount is listed as blocked instead of hiding the error.
     *
     * @return list<array{amicale: Amicale, payableAmount: int|null}>
     */
    #[Computed]
    public function amicalesWithPayableBalance(): array
    {
        $earningPayoutService = app(EarningPayoutService::class);

        return Amicale::query()
            ->whereHas('earnings', fn ($earningsQuery) => $earningsQuery->payable())
            ->orderBy('name')
            ->get()
            ->map(function (Amicale $amicale) use ($earningPayoutService): array {
                try {
                    return ['amicale' => $amicale, 'payableAmount' => $earningPayoutService->calculatePayableAmount($amicale)];
                } catch (DomainException) {
                    return ['amicale' => $amicale, 'payableAmount' => null];
                }
            })
            ->all();
    }

    /**
     * @return array{pay: bool, approve: bool}
     */
    #[Computed]
    public function abilities(): array
    {
        return [
            'pay' => PermissionName::PayAmbassadors->allowedForCurrentUser(),
            'approve' => PermissionName::ApproveAmbassadorEarnings->allowedForCurrentUser(),
        ];
    }

    public function openValidation(int $ambassadorId): void
    {
        if (! $this->allowed(PermissionName::ApproveAmbassadorEarnings)) {
            return;
        }

        $this->validatingAmbassadorId = $ambassadorId;
        $this->validatingAmicaleId = null;
        $this->showValidationModal = true;
    }

    public function openAmicaleValidation(int $amicaleId): void
    {
        if (! $this->allowed(PermissionName::ApproveAmbassadorEarnings)) {
            return;
        }

        $this->validatingAmicaleId = $amicaleId;
        $this->validatingAmbassadorId = null;
        $this->showValidationModal = true;
    }

    /**
     * The validation dialog approved some commissions: close it and refresh the sums on this page.
     */
    #[On('ambassador-earnings-approved')]
    public function closeValidation(): void
    {
        $this->showValidationModal = false;
        $this->validatingAmbassadorId = null;
        $this->validatingAmicaleId = null;
        unset(
            $this->ambassadorsWithPendingEarnings,
            $this->ambassadorsWithPayableBalance,
            $this->amicalesWithPendingEarnings,
            $this->amicalesWithPayableBalance,
        );
    }

    public function payAmbassador(int $ambassadorId, AmbassadorPayoutRunService $ambassadorPayoutRunService): void
    {
        if (! $this->allowed(PermissionName::PayAmbassadors)) {
            return;
        }

        try {
            $payout = $ambassadorPayoutRunService->payAmbassador(Ambassador::findOrFail($ambassadorId), auth()->id());
        } catch (DomainException $businessRuleViolation) {
            session()->flash('error', $businessRuleViolation->getMessage());

            return;
        } catch (Throwable $throwable) {
            Log::error("Manual payout failed for ambassador {$ambassadorId}: {$throwable->getMessage()}", ['exception' => $throwable]);
            session()->flash('error', 'Le paiement a échoué avant tout envoi : aucune somme n\'a été envoyée.');

            return;
        }

        $this->flashPayoutOutcome($payout);
    }

    public function openManualPayment(int $ambassadorId): void
    {
        if (! $this->allowed(PermissionName::PayAmbassadors)) {
            return;
        }

        $this->resetManualPaymentForm();
        $this->manualPaymentAmbassadorId = $ambassadorId;
        $this->manualPaidOn = now()->toDateString();
        $this->manualPaymentAccountId = $this->commissionsAccountId();
        $this->showManualPaymentModal = true;
    }

    public function openAmicaleManualPayment(int $amicaleId): void
    {
        if (! $this->allowed(PermissionName::PayAmbassadors)) {
            return;
        }

        $this->resetManualPaymentForm();
        $this->manualPaymentAmicaleId = $amicaleId;
        $this->manualPaidOn = now()->toDateString();
        $this->manualPaymentAccountId = $this->commissionsAccountId();
        $this->showManualPaymentModal = true;
    }

    public function closeManualPayment(): void
    {
        $this->showManualPaymentModal = false;
        $this->resetManualPaymentForm();
    }

    /**
     * Records that the ambassador was paid outside the app (Wave or Orange Money): everything payable to them is
     * settled in one payout. Nothing is sent to Wave.
     */
    public function recordManualPayment(EarningPayoutService $earningPayoutService): void
    {
        if (! $this->allowed(PermissionName::PayAmbassadors) || ($this->manualPaymentAmbassadorId === null && $this->manualPaymentAmicaleId === null)) {
            return;
        }

        $validated = $this->validate([
            'manualPaymentCaisseId' => ['required', 'integer', Rule::exists('caisses', 'id')->where('closed', false)],
            'manualPaymentAccountId' => ['required', 'integer', Rule::exists('accounts', 'id')->where('is_active', true)],
            'manualPaidOn' => ['required', 'date', 'before_or_equal:today'],
            'manualPaymentReference' => ['nullable', 'string', 'max:255'],
            'manualPaymentNote' => ['nullable', 'string', 'max:1000'],
        ], [], [
            'manualPaymentCaisseId' => 'caisse',
            'manualPaymentAccountId' => 'compte',
            'manualPaidOn' => 'date du paiement',
            'manualPaymentReference' => 'référence',
            'manualPaymentNote' => 'note',
        ]);

        $beneficiary = $this->manualPaymentAmicaleId !== null
            ? Amicale::find($this->manualPaymentAmicaleId)
            : Ambassador::find($this->manualPaymentAmbassadorId);

        if ($beneficiary === null) {
            return;
        }

        $beneficiaryName = $beneficiary instanceof Amicale ? $beneficiary->name : $beneficiary->full_name;

        try {
            $paymentArguments = [
                Caisse::findOrFail($validated['manualPaymentCaisseId']),
                Account::findOrFail($validated['manualPaymentAccountId']),
                Carbon::parse($validated['manualPaidOn']),
                $validated['manualPaymentReference'],
                $validated['manualPaymentNote'],
                auth()->id(),
            ];

            $payout = $beneficiary instanceof Amicale
                ? $earningPayoutService->payAmicaleManually($beneficiary, ...$paymentArguments)
                : $earningPayoutService->payAmbassadorManually($beneficiary, ...$paymentArguments);
        } catch (DomainException $businessRuleViolation) {
            $this->addError('manualPayment', $businessRuleViolation->getMessage());

            return;
        } catch (Throwable $throwable) {
            Log::error("Manual payment recording failed for {$beneficiaryName}: {$throwable->getMessage()}", ['exception' => $throwable]);
            $this->addError('manualPayment', "Le paiement n'a pas pu être enregistré : rien n'a été enregistré.");

            return;
        }

        $this->closeManualPayment();
        unset($this->ambassadorsWithPayableBalance, $this->amicalesWithPayableBalance);
        session()->flash('status', number_format($payout->amount, 0, ',', ' ')." FCFA enregistrés comme payés à {$beneficiaryName} ({$payout->caisse->name}).");
    }

    public function retryPayout(int $payoutId, WaveService $waveService): void
    {
        if (! $this->allowed(PermissionName::PayAmbassadors)) {
            return;
        }

        $payout = AmbassadorPayout::findOrFail($payoutId);

        if (! $payout->canBeSent()) {
            session()->flash('error', 'Ce paiement ne peut pas être renvoyé (déjà payé, accepté par Wave ou tentatives épuisées).');

            return;
        }

        try {
            $payout = $waveService->pay($payout);
        } catch (Throwable $throwable) {
            Log::error("Manual retry of payout {$payoutId} failed: {$throwable->getMessage()}", ['exception' => $throwable]);
            session()->flash('error', 'Le renvoi a échoué. Vérifiez le statut du paiement avant de réessayer.');

            return;
        }

        $this->flashPayoutOutcome($payout);
    }

    private function resetManualPaymentForm(): void
    {
        $this->reset(['manualPaymentAmbassadorId', 'manualPaymentAmicaleId', 'manualPaymentCaisseId', 'manualPaymentAccountId', 'manualPaidOn', 'manualPaymentReference', 'manualPaymentNote']);
        $this->resetValidation();
    }

    /**
     * The ambassador or amicale being paid in the manual payment form, with what is payable to them.
     *
     * @return array{name: string, payableAmount: int|null}|null
     */
    #[Computed]
    public function manualPaymentTarget(): ?array
    {
        $beneficiary = match (true) {
            $this->manualPaymentAmicaleId !== null => Amicale::find($this->manualPaymentAmicaleId),
            $this->manualPaymentAmbassadorId !== null => Ambassador::find($this->manualPaymentAmbassadorId),
            default => null,
        };

        if ($beneficiary === null) {
            return null;
        }

        try {
            $payableAmount = app(EarningPayoutService::class)->calculatePayableAmount($beneficiary);
        } catch (\InvalidArgumentException|DomainException) {
            $payableAmount = null;
        }

        return [
            'name' => $beneficiary instanceof Amicale ? $beneficiary->name : $beneficiary->full_name,
            'payableAmount' => $payableAmount,
        ];
    }

    private function flashPayoutOutcome(AmbassadorPayout $payout): void
    {
        $amountLabel = number_format($payout->amount, 0, ',', ' ');

        match ($payout->status) {
            AmbassadorPayoutStatus::Success => session()->flash('status', "{$amountLabel} FCFA payés."),
            AmbassadorPayoutStatus::Pending => session()->flash('status', "{$amountLabel} FCFA envoyés : en attente de confirmation par Wave."),
            AmbassadorPayoutStatus::Failed => session()->flash('error', "Le paiement de {$amountLabel} FCFA a échoué : {$payout->failure_reason}"),
        };
    }

    /**
     * Flash the missing-permission message and return false when the current user lacks the permission.
     */
    private function allowed(PermissionName $permission): bool
    {
        if ($permission->allowedForCurrentUser()) {
            return true;
        }

        session()->flash('error', $permission->unauthorizedMessage());

        return false;
    }

    public function render(): View
    {
        PermissionName::ViewAmbassadors->authorizeForCurrentUser();

        return view('livewire.back-office.ambassador-payout-list')->title('Commissions ambassadeurs — Back Office');
    }
}
