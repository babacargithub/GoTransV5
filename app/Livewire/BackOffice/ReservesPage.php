<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Enums\ReserveMovementType;
use App\Livewire\BackOffice\Concerns\FlashesStatusAndGuardsPermissions;
use App\Models\Caisse;
use App\Models\ReserveMovement;
use App\Services\ProfitReserveService;
use App\Services\ProfitService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Back office "Réserves" page (Finances): the profit kept aside month by month, with the
 * "Mettre en réserve" and "Retour en caisse" operations — see ProfitReserveService.
 *
 * Restricted to full-access users, on the page and again on every operation.
 */
#[Layout('components.layouts.back-office')]
class ReservesPage extends Component
{
    use FlashesStatusAndGuardsPermissions;

    public bool $showSetAsideModal = false;

    /** "Y-m" month whose profit is being set aside. */
    public string $setAsideMonth = '';

    public string $setAsideLocation = '';

    /** @var array<int, int|null> caisse id => amount */
    public array $setAsideAmounts = [];

    public bool $showReturnModal = false;

    public ?int $returningSetAsideId = null;

    public ?int $returnCaisseId = null;

    public ?int $returnAmount = null;

    public string $returnReason = '';

    public function mount(): void
    {
        PermissionName::FullAccess->authorizeForCurrentUser();
    }

    /**
     * Months with reserve movements, newest first.
     *
     * @return Collection<string, array{label: string, setAside: int, returned: int, kept: int, movements: Collection<int, ReserveMovement>}>
     */
    #[Computed]
    public function reserveMonths(): Collection
    {
        return ReserveMovement::query()
            ->with(['returns', 'user'])
            ->orderByDesc('month')
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (ReserveMovement $movement): string => $movement->month->format('Y-m'))
            ->map(function (Collection $movements): array {
                $setAside = (int) $movements->where('movement_type', ReserveMovementType::SetAside)->sum('amount');
                $returned = (int) $movements->where('movement_type', ReserveMovementType::Return)->sum('amount');

                return [
                    'label' => $this->monthLabel($movements->first()->month->format('Y-m')),
                    'setAside' => $setAside,
                    'returned' => $returned,
                    'kept' => $setAside - $returned,
                    'movements' => $movements,
                ];
            });
    }

    #[Computed]
    public function totalInReserve(): int
    {
        return (int) $this->reserveMonths->sum('kept');
    }

    #[Computed]
    public function benefitsBalance(): int
    {
        return app(ProfitReserveService::class)->benefitsAccount()->balance;
    }

    /** @return Collection<int, Caisse> */
    #[Computed]
    public function availableCaisses(): Collection
    {
        return Caisse::query()
            ->where('closed', false)
            ->orderBy('name')
            ->get()
            ->reject(fn (Caisse $caisse): bool => $caisse->isLockedForToday())
            ->values();
    }

    /**
     * The current month and the 12 before it.
     *
     * @return array<string, string> "Y-m" => French month label
     */
    #[Computed]
    public function monthOptions(): array
    {
        return collect(range(0, 12))
            ->mapWithKeys(function (int $monthsBack): array {
                $monthKey = now()->startOfMonth()->subMonths($monthsBack)->format('Y-m');

                return [$monthKey => $this->monthLabel($monthKey)];
            })
            ->all();
    }

    /** Calculated profit of the picked month, only a guide for the amount. */
    #[Computed]
    public function selectedMonthProfit(): ?int
    {
        if (! array_key_exists($this->setAsideMonth, $this->monthOptions)) {
            return null;
        }

        $month = CarbonImmutable::createFromFormat('!Y-m', $this->setAsideMonth);

        return app(ProfitService::class)->computeProfit($month->toDateString(), $month->endOfMonth()->toDateString())->profit;
    }

    /**
     * Locations already typed, suggested so the same place keeps the same name.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function knownLocations(): array
    {
        return ReserveMovement::query()->distinct()->orderBy('location')->pluck('location')->all();
    }

    public function setAsideTotal(): int
    {
        return (int) array_sum(array_map(intval(...), $this->setAsideAmounts));
    }

    public function openSetAside(): void
    {
        $this->resetFlashMessages();
        $this->resetValidation();
        $this->setAsideMonth = now()->startOfMonth()->subMonth()->format('Y-m');
        $this->setAsideLocation = '';
        $this->setAsideAmounts = [];
        $this->showSetAsideModal = true;
    }

    public function saveSetAside(ProfitReserveService $profitReserveService): void
    {
        $this->resetFlashMessages();

        if (! $this->ensurePermittedOrFlash(PermissionName::FullAccess)) {
            return;
        }

        $this->validate([
            'setAsideMonth' => ['required', Rule::in(array_keys($this->monthOptions))],
            'setAsideLocation' => ['required', 'string', 'max:255'],
            'setAsideAmounts.*' => ['nullable', 'integer', 'min:0'],
        ], attributes: [
            'setAsideMonth' => 'mois',
            'setAsideLocation' => 'emplacement',
            'setAsideAmounts.*' => 'montant',
        ]);

        $amountByCaisseId = array_filter(array_map(intval(...), $this->setAsideAmounts));

        if ($amountByCaisseId === []) {
            $this->addError('setAsideAmounts', 'Saisissez un montant pour au moins une caisse.');

            return;
        }

        try {
            $reserveMovement = $profitReserveService->setAside(
                CarbonImmutable::createFromFormat('!Y-m', $this->setAsideMonth),
                $amountByCaisseId,
                $this->setAsideLocation,
            );
        } catch (\Throwable $exception) {
            $this->addError('setAsideAmounts', $exception->getMessage());

            return;
        }

        $this->showSetAsideModal = false;
        $this->setAsideAmounts = [];
        $this->forgetComputedFigures();
        $this->flashStatusMessage = $this->formatFcfa($reserveMovement->amount).' mis en réserve.';
    }

    public function openReturn(int $setAsideId): void
    {
        $this->resetFlashMessages();
        $this->resetValidation();
        $this->returningSetAsideId = $setAsideId;
        $this->returnCaisseId = null;
        $this->returnAmount = null;
        $this->returnReason = '';
        $this->showReturnModal = true;
    }

    public function saveReturn(ProfitReserveService $profitReserveService): void
    {
        $this->resetFlashMessages();

        if (! $this->ensurePermittedOrFlash(PermissionName::FullAccess) || $this->returningSetAsideId === null) {
            return;
        }

        $this->validate([
            'returnCaisseId' => ['required', 'integer', 'exists:caisses,id'],
            'returnAmount' => ['required', 'integer', 'min:1'],
            'returnReason' => ['required', 'string', 'max:255'],
        ], attributes: [
            'returnCaisseId' => 'caisse',
            'returnAmount' => 'montant',
            'returnReason' => 'motif',
        ]);

        try {
            $reserveMovement = $profitReserveService->returnToCaisse(
                ReserveMovement::findOrFail($this->returningSetAsideId),
                Caisse::findOrFail($this->returnCaisseId),
                $this->returnAmount,
                $this->returnReason,
            );
        } catch (\Throwable $exception) {
            $this->addError('returnAmount', $exception->getMessage());

            return;
        }

        $this->showReturnModal = false;
        $this->returningSetAsideId = null;
        $this->forgetComputedFigures();
        $this->flashStatusMessage = $this->formatFcfa($reserveMovement->amount).' retournés en caisse.';
    }

    public function formatFcfa(int $amount): string
    {
        return number_format($amount, 0, ',', ' ').' FCFA';
    }

    public function render(): View
    {
        return view('livewire.back-office.reserves-page')->title('Réserves — Back Office');
    }

    private function monthLabel(string $monthKey): string
    {
        return ucfirst(CarbonImmutable::createFromFormat('!Y-m', $monthKey)->locale('fr')->translatedFormat('F Y'));
    }

    private function forgetComputedFigures(): void
    {
        unset($this->reserveMonths, $this->totalInReserve, $this->benefitsBalance, $this->availableCaisses, $this->knownLocations);
    }
}
