<?php

namespace App\Livewire\BackOffice;

use App\Enums\AmbassadorEarningStatus;
use App\Enums\PermissionName;
use App\Models\Ambassador;
use App\Models\AmbassadorEarning;
use App\Models\Amicale;
use App\Services\AmbassadorEarningService;
use App\Services\AmbassadorPerformanceService;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The earnings ledger of one ambassador, shown in a dialog of the ambassador list, with the manual approval
 * of pending lines before their waiting period is over (one, or several selected at once). The rules
 * live in {@see AmbassadorEarningService}; this component checks the permission and surfaces the outcome.
 *
 * In validation mode (opened from the "Commissions ambassadeurs" page) it lists every pending line without
 * pagination, all ticked: the manager unticks the ones not to approve and validates the rest in one go.
 */
class AmbassadorEarningsDialog extends Component
{
    use WithPagination;

    private const MAX_EARNINGS_APPROVED_AT_ONCE = 100;

    #[Locked]
    public ?int $ambassadorId = null;

    #[Locked]
    public ?int $amicaleId = null;

    #[Locked]
    public bool $validationMode = false;

    public string $statusFilter = 'pending';

    /** @var array<int, int|string> ids of the pending lines ticked for approval */
    public array $selectedEarningIds = [];

    public string $approvalReason = '';

    public string $cancellationReason = '';

    public function mount(?int $ambassadorId = null, bool $validationMode = false, ?int $amicaleId = null): void
    {
        if (($ambassadorId === null) === ($amicaleId === null)) {
            throw new InvalidArgumentException('The earnings dialog needs exactly one of an ambassador or an amicale.');
        }

        $this->ambassadorId = $ambassadorId === null ? null : Ambassador::findOrFail($ambassadorId)->id;
        $this->amicaleId = $amicaleId === null ? null : Amicale::findOrFail($amicaleId)->id;
        $this->validationMode = $validationMode;

        if ($validationMode) {
            $this->selectedEarningIds = $this->pendingEarnings->pluck('id')->all();
            $this->approvalReason = 'Validation depuis la page des commissions';
        }
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
        $this->selectedEarningIds = [];
    }

    /**
     * Whose earnings the dialog shows: an ambassador, or an amicale (they share the earnings ledger).
     */
    #[Computed]
    public function beneficiary(): Ambassador|Amicale
    {
        return $this->amicaleId !== null ? Amicale::findOrFail($this->amicaleId) : Ambassador::findOrFail($this->ambassadorId);
    }

    #[Computed]
    public function beneficiaryName(): string
    {
        return $this->beneficiary instanceof Amicale ? $this->beneficiary->name : $this->beneficiary->full_name;
    }

    #[Computed]
    public function earnings(): LengthAwarePaginator
    {
        return app(AmbassadorPerformanceService::class)->paginateEarnings(
            $this->beneficiary,
            AmbassadorEarningStatus::tryFrom($this->statusFilter),
            perPage: 10,
        );
    }

    /**
     * Every pending line of the ambassador, soonest due first (validation mode, no pagination).
     *
     * @return Collection<int, AmbassadorEarning>
     */
    #[Computed]
    public function pendingEarnings(): Collection
    {
        return $this->beneficiary->earnings()
            ->where('status', AmbassadorEarningStatus::Pending)
            ->orderBy('approvable_at')
            ->orderBy('id')
            ->get();
    }

    public function canApproveEarnings(): bool
    {
        return PermissionName::ApproveAmbassadorEarnings->allowedForCurrentUser();
    }

    /**
     * Ticks every pending line of the current page, or clears the selection when they are all ticked.
     */
    public function toggleAllPendingOfPage(): void
    {
        $earningsOfPage = $this->validationMode ? $this->pendingEarnings : $this->earnings->getCollection();

        $pendingIdsOfPage = $earningsOfPage
            ->filter(fn ($earning): bool => $earning->status === AmbassadorEarningStatus::Pending)
            ->pluck('id')
            ->all();

        $this->selectedEarningIds = count(array_diff($pendingIdsOfPage, array_map('intval', $this->selectedEarningIds))) === 0
            ? []
            : $pendingIdsOfPage;
    }

    public function canCancelEarnings(): bool
    {
        return PermissionName::CancelAmbassadorEarnings->allowedForCurrentUser();
    }

    /**
     * Cancels the ticked pending lines: they will never be paid and the amount set aside for them goes to the
     * "Charges" account. Same selection as the approval, but needs its own permission and a reason.
     */
    public function cancelSelectedEarnings(AmbassadorEarningService $earningService): void
    {
        if (! $this->canCancelEarnings()) {
            session()->flash('error', PermissionName::CancelAmbassadorEarnings->unauthorizedMessage());

            return;
        }

        $validated = $this->validate([
            'selectedEarningIds' => ['required', 'array', 'min:1'],
            'selectedEarningIds.*' => ['integer'],
            'cancellationReason' => ['required', 'string', 'min:5', 'max:255'],
        ], attributes: [
            'selectedEarningIds' => 'gains sélectionnés',
            'cancellationReason' => "motif de l'annulation",
        ]);

        $cancelledEarningsCount = 0;

        try {
            foreach (array_chunk(array_map('intval', $validated['selectedEarningIds']), self::MAX_EARNINGS_APPROVED_AT_ONCE) as $earningIdsChunk) {
                $cancelledEarningsCount += $earningService->cancelEarningsManually(
                    $this->beneficiary,
                    $earningIdsChunk,
                    auth()->user(),
                    $validated['cancellationReason'],
                );
            }
        } catch (DomainException $businessRuleViolation) {
            $this->addError('cancellation', "{$businessRuleViolation->getMessage()} ({$cancelledEarningsCount} gain(s) déjà annulé(s) avant l'erreur.)");
            unset($this->earnings, $this->pendingEarnings);

            return;
        }

        $this->reset(['selectedEarningIds', 'cancellationReason']);
        unset($this->earnings, $this->pendingEarnings);
        $this->dispatch('ambassador-earnings-approved', ambassadorId: $this->ambassadorId, amicaleId: $this->amicaleId);

        session()->flash('status', $cancelledEarningsCount === 0
            ? 'Aucun gain en attente à annuler dans la sélection.'
            : "{$cancelledEarningsCount} gain(s) annulé(s) : le montant réservé est retourné au compte Charges.");
    }

    public function approveSelectedEarnings(AmbassadorEarningService $earningService): void
    {
        if (! $this->canApproveEarnings()) {
            session()->flash('error', PermissionName::ApproveAmbassadorEarnings->unauthorizedMessage());

            return;
        }

        $maxSelection = $this->validationMode ? 'max:'.PHP_INT_MAX : 'max:'.self::MAX_EARNINGS_APPROVED_AT_ONCE;

        $validated = $this->validate([
            'selectedEarningIds' => ['required', 'array', 'min:1', $maxSelection],
            'selectedEarningIds.*' => ['integer'],
            'approvalReason' => ['required', 'string', 'min:5', 'max:255'],
        ], attributes: [
            'selectedEarningIds' => 'gains sélectionnés',
            'approvalReason' => "motif de l'approbation",
        ]);

        $approvedEarningsCount = 0;

        foreach (array_chunk(array_map('intval', $validated['selectedEarningIds']), self::MAX_EARNINGS_APPROVED_AT_ONCE) as $earningIdsChunk) {
            $approvedEarningsCount += $earningService->approveEarningsEarly(
                $this->beneficiary,
                $earningIdsChunk,
                auth()->user(),
                $validated['approvalReason'],
            );
        }

        $this->reset(['selectedEarningIds', 'approvalReason']);
        unset($this->earnings, $this->pendingEarnings);
        $this->dispatch('ambassador-earnings-approved', ambassadorId: $this->ambassadorId, amicaleId: $this->amicaleId);

        session()->flash('status', $approvedEarningsCount === 0
            ? 'Aucun gain en attente à approuver dans la sélection.'
            : "{$approvedEarningsCount} gain(s) approuvé(s).");
    }

    public function render(): View
    {
        return view('livewire.back-office.ambassador-earnings-dialog');
    }
}
