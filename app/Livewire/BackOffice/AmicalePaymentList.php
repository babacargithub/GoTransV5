<?php

namespace App\Livewire\BackOffice;

use App\Data\Ambassador\AmbassadorBalanceDTO;
use App\Enums\AmicalePartnershipType;
use App\Enums\PermissionName;
use App\Livewire\BackOffice\Concerns\ListsPayoutSources;
use App\Models\Account;
use App\Models\AmbassadorPayout;
use App\Models\Amicale;
use App\Models\Caisse;
use App\Services\AmbassadorPerformanceService;
use App\Services\EarningPayoutService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Throwable;

/**
 * Back office "Paiements amicales": the commissions each partner amicale earned (pending, available to pay, already
 * paid), the history of what was paid to it, and the form recording a payment made outside the app (from a caisse and an account
 * you choose). The rules live in {@see EarningPayoutService}; this component checks the permission and surfaces the outcome.
 */
#[Layout('components.layouts.back-office')]
class AmicalePaymentList extends Component
{
    use ListsPayoutSources;

    public bool $showPaymentModal = false;

    public ?int $payingAmicaleId = null;

    public int|string|null $paymentCaisseId = null;

    public int|string|null $paymentAccountId = null;

    public string $paidOn = '';

    public string $paymentReference = '';

    public string $paymentNote = '';

    public bool $showHistoryModal = false;

    public ?int $historyAmicaleId = null;

    public function mount(): void
    {
        PermissionName::ManageAmicalePayments->authorizeForCurrentUser();
    }

    /**
     * Every amicale working on a commission, with its earnings split into pending, available and paid.
     *
     * @return Collection<int, array{amicale: Amicale, balance: AmbassadorBalanceDTO}>
     */
    #[Computed]
    public function amicaleBalances(): Collection
    {
        $ambassadorPerformanceService = app(AmbassadorPerformanceService::class);

        return Amicale::query()
            ->where('partnership_type', AmicalePartnershipType::Commission->value)
            ->orderBy('name')
            ->get()
            ->map(fn (Amicale $amicale): array => [
                'amicale' => $amicale,
                'balance' => $ambassadorPerformanceService->getAccountBalance($amicale),
            ]);
    }

    #[Computed]
    public function totalAvailableToPay(): int
    {
        return $this->amicaleBalances->sum(fn (array $row): int => $row['balance']->availableBalance);
    }

    #[Computed]
    public function totalPending(): int
    {
        return $this->amicaleBalances->sum(fn (array $row): int => $row['balance']->pendingBalance);
    }

    /**
     * @return array{amicale: Amicale, balance: AmbassadorBalanceDTO}|null
     */
    #[Computed]
    public function payingAmicaleRow(): ?array
    {
        return $this->amicaleBalances->first(fn (array $row): bool => $row['amicale']->id === $this->payingAmicaleId);
    }

    /**
     * @return Collection<int, AmbassadorPayout>
     */
    #[Computed]
    public function historyPayouts(): Collection
    {
        if ($this->historyAmicaleId === null) {
            return collect();
        }

        return AmbassadorPayout::query()
            ->where('amicale_id', $this->historyAmicaleId)
            ->with(['caisse', 'debitedAccount'])
            ->latest('paid_at')
            ->latest('id')
            ->get();
    }

    #[Computed]
    public function historyAmicale(): ?Amicale
    {
        return $this->historyAmicaleId === null ? null : Amicale::find($this->historyAmicaleId);
    }

    public function openPaymentModal(int $amicaleId): void
    {
        if (! $this->allowed()) {
            return;
        }

        $row = $this->amicaleBalances->first(fn (array $row): bool => $row['amicale']->id === $amicaleId);

        if ($row === null || $row['balance']->availableBalance <= 0) {
            return;
        }

        $this->resetPaymentForm();
        $this->payingAmicaleId = $amicaleId;
        $this->paidOn = now()->toDateString();
        $this->paymentAccountId = $this->commissionsAccountId();
        $this->showPaymentModal = true;
    }

    public function closePaymentModal(): void
    {
        $this->showPaymentModal = false;
        $this->resetPaymentForm();
    }

    public function recordPayment(): void
    {
        if (! $this->allowed() || $this->payingAmicaleId === null) {
            return;
        }

        $validated = $this->validate([
            'paymentCaisseId' => ['required', 'integer', Rule::exists('caisses', 'id')->where('closed', false)],
            'paymentAccountId' => ['required', 'integer', Rule::exists('accounts', 'id')->where('is_active', true)],
            'paidOn' => ['required', 'date', 'before_or_equal:today'],
            'paymentReference' => ['nullable', 'string', 'max:255'],
            'paymentNote' => ['nullable', 'string', 'max:1000'],
        ], [], [
            'paymentCaisseId' => 'caisse',
            'paymentAccountId' => 'compte',
            'paidOn' => 'date du paiement',
            'paymentReference' => 'référence',
            'paymentNote' => 'note',
        ]);

        $amicale = Amicale::find($this->payingAmicaleId);

        if ($amicale === null) {
            return;
        }

        try {
            $payout = app(EarningPayoutService::class)->payAmicaleManually(
                $amicale,
                Caisse::findOrFail($validated['paymentCaisseId']),
                Account::findOrFail($validated['paymentAccountId']),
                Carbon::parse($validated['paidOn']),
                $validated['paymentReference'],
                $validated['paymentNote'],
                auth()->id(),
            );
        } catch (DomainException $refusal) {
            $this->addError('payment', $refusal->getMessage());

            return;
        } catch (Throwable $failure) {
            report($failure);
            $this->addError('payment', "Le paiement n'a pas pu être enregistré : rien n'a été enregistré. Réessayez ou contactez le support.");

            return;
        }

        $this->closePaymentModal();
        unset($this->amicaleBalances, $this->totalAvailableToPay, $this->totalPending, $this->historyPayouts);
        session()->flash('status', 'Paiement de '.number_format($payout->amount, 0, ',', ' ').' FCFA enregistré pour '.$amicale->name.'.');
    }

    public function openHistory(int $amicaleId): void
    {
        $this->historyAmicaleId = $amicaleId;
        $this->showHistoryModal = true;
    }

    public function render(): View
    {
        return view('livewire.back-office.amicale-payment-list')->title('Paiements amicales — Globe One Transport');
    }

    private function allowed(): bool
    {
        if (PermissionName::ManageAmicalePayments->allowedForCurrentUser()) {
            return true;
        }

        session()->flash('error', PermissionName::ManageAmicalePayments->unauthorizedMessage());

        return false;
    }

    private function resetPaymentForm(): void
    {
        $this->reset(['payingAmicaleId', 'paymentCaisseId', 'paymentAccountId', 'paidOn', 'paymentReference', 'paymentNote']);
        $this->resetValidation();
    }
}
