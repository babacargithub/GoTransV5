<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Http\Controllers\BusController;
use App\Http\Controllers\DepartController;
use App\Http\Resources\DepartResource;
use App\Models\Bus;
use App\Models\Depart;
use App\Models\DepartCostReport;
use App\Models\Trajet;
use App\Services\BusService;
use App\Services\ContactExportService;
use App\Services\DepartFeedbackService;
use App\Services\WaitingCustomerService;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Back office départ list.
 *
 * Was a plain Blade page; became a full-page Livewire component once it needed
 * three in-place dialogs on the same page (ventes de billets, répartition des
 * clients, and — via a plain download link — l'export des réservations). Every
 * dialog reuses an untouched DepartController method and only reads its JSON.
 * The legacy JSON API keeps hitting DepartController@index unchanged.
 */
#[Layout('components.layouts.back-office')]
class DepartList extends Component
{
    use WithPagination;

    /**
     * Id of the trajet the list is narrowed to; '' means every trajet.
     */
    #[Url(as: 'trajet')]
    public string $trajetFilter = '';

    /**
     * Switches the list from upcoming départs (soonest first) to past ones (latest first).
     */
    #[Url(as: 'passes')]
    public bool $showPastDeparts = false;

    public bool $showTicketSalesModal = false;

    public ?int $ticketSalesDepartId = null;

    /**
     * When set, the ventes de billets dialog reports a single bus of the départ
     * (BusController@busTicketSales) instead of the whole départ.
     */
    public ?int $ticketSalesBusId = null;

    public bool $showBookingsRepartitionModal = false;

    public ?int $bookingsRepartitionDepartId = null;

    /**
     * When set, the répartition des clients dialog is scoped to a single bus of
     * the départ instead of counting every booking of the départ.
     */
    public ?int $bookingsRepartitionBusId = null;

    public bool $showWaitingCustomersModal = false;

    public ?int $waitingCustomersDepartId = null;

    public bool $showWaitingCustomersContactFormat = false;

    public bool $showContactExportModal = false;

    public ?int $contactExportDepartId = null;

    /**
     * When set, the contact export is scoped to a single bus of the départ
     * instead of every customer of the départ.
     */
    public ?int $contactExportBusId = null;

    /**
     * Point de départ ids currently checked in the contact export filter.
     * Starts with every option checked so the full list is ready to copy
     * immediately; the user narrows it down by unchecking some.
     *
     * @var array<int, int>
     */
    public array $contactExportSelectedPointDepIds = [];

    public bool $showBusSeatsModal = false;

    public ?int $busSeatsBusId = null;

    /**
     * Bus seat ids currently selected in the "Gestion des sièges" grid.
     *
     * @var array<int, int>
     */
    public array $selectedBusSeatIds = [];

    public ?string $busSeatsFlashMessage = null;

    public bool $showBusSeatCountForm = false;

    /**
     * 'add' or 'remove': whether the seat count form adds seats to the bus or takes some away.
     */
    public string $busSeatCountChangeType = 'add';

    public ?int $busSeatCountChangeAmount = null;

    public ?string $busSeatCountErrorMessage = null;

    public bool $showScheduleManagementModal = false;

    public ?int $scheduleManagementDepartId = null;

    /**
     * Which set of rendez-vous is being edited: 'depart' for the départ-wide
     * schedules, or 'bus:{id}' for a single bus of that départ.
     */
    public string $scheduleManagementScope = 'depart';

    /**
     * Editable rendez-vous rows for the selected scope.
     *
     * @var array<int, array{id: int, pointDepName: string, rendezVousPoint: string, rendezVousSchedule: string, isActive: bool}>
     */
    public array $scheduleManagementRows = [];

    public ?string $scheduleManagementFlashMessage = null;

    public bool $showCancelDepartModal = false;

    public ?int $cancelDepartId = null;

    public bool $showMarkDepartArrivedModal = false;

    public ?int $markDepartArrivedId = null;

    public bool $showDeleteBusModal = false;

    public ?int $deleteBusId = null;

    public bool $showBusTransferModal = false;

    public ?int $transferSourceBusId = null;

    public ?int $transferTargetBusId = null;

    /**
     * 1 = réservations non payées, 2 = payées, 3 = toutes (legacy transferType).
     */
    public int $transferType = 2;

    /**
     * Number of bookings to move; -1 means "toutes celles du type choisi".
     */
    public int $transferCount = -1;

    public ?string $busTransferErrorMessage = null;

    /**
     * Départs of the selected period (upcoming or past), before the trajet filter.
     *
     * @return Builder<Depart>
     */
    private function departsOfSelectedPeriod(): Builder
    {
        return Depart::query()->where('date', $this->showPastDeparts ? '<=' : '>', now());
    }

    /**
     * Trajets offered by the filter: only those with at least one départ in the selected period.
     *
     * @return array<int, array{id: int, name: string}>
     */
    #[Computed]
    public function trajetFilterOptions(): array
    {
        return Trajet::query()
            ->whereHas('departs', fn (Builder $departs) => $departs->where('date', $this->showPastDeparts ? '<=' : '>', now()))
            ->orderBy('name')
            ->get(['id', 'name', 'public_name'])
            ->map(fn (Trajet $trajet): array => ['id' => $trajet->id, 'name' => $trajet->public_name ?: $trajet->name])
            ->all();
    }

    public function updatedShowPastDeparts(): void
    {
        $trajetStillOffered = collect($this->trajetFilterOptions)->contains('id', (int) $this->trajetFilter);
        if (! $trajetStillOffered) {
            $this->trajetFilter = '';
        }

        $this->resetPage();
    }

    public function updatedTrajetFilter(): void
    {
        $this->resetPage();
    }

    /**
     * One page of départs of the selected period — soonest first for upcoming, latest first for past.
     * Rendering a départ (its menus, badges, tooltips) is costly, so the page size is bounded to keep the
     * request well under PHP's memory limit however many départs exist. Bus figures arrive as aggregate
     * columns of the same query (no per-bus queries).
     *
     * @return LengthAwarePaginator<int, Depart>
     */
    #[Computed]
    public function departsPage(): LengthAwarePaginator
    {
        return $this->departsOfSelectedPeriod()
            ->when($this->trajetFilter !== '', fn (Builder $departs) => $departs->where('trajet_id', (int) $this->trajetFilter))
            ->orderBy('date', $this->showPastDeparts ? 'desc' : 'asc')
            ->orderBy('id', $this->showPastDeparts ? 'desc' : 'asc')
            ->with(['trajet', 'buses' => fn ($buses) => $buses->withDepartListCounts()])
            ->paginate((int) config('app.back_office_departs_per_page'));
    }

    /**
     * The current page rendered through the same resource the legacy API uses.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function departRows(): array
    {
        return DepartResource::collection($this->departsPage->getCollection())->resolve(request());
    }

    /**
     * Ids of the départs on the current page that already have a saved bilan.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function departIdsWithCostReport(): array
    {
        return DepartCostReport::query()
            ->whereIn('depart_id', $this->departsPage->getCollection()->modelKeys())
            ->pluck('depart_id')
            ->map(fn ($departId): int => (int) $departId)
            ->all();
    }

    /**
     * Ids, among the listed départs, already marked as arrived.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function arrivedDepartIds(): array
    {
        return Depart::query()
            ->whereIn('id', $this->departsPage->getCollection()->modelKeys())
            ->whereNotNull('arrived_at')
            ->pluck('id')
            ->map(fn ($departId): int => (int) $departId)
            ->all();
    }

    /**
     * Open the shared ventes de billets dialog for a whole départ
     * (DepartController@ticketSales).
     */
    public function openTicketSales(int $departId): void
    {
        $this->ticketSalesDepartId = $departId;
        $this->ticketSalesBusId = null;
        $this->showTicketSalesModal = true;
    }

    /**
     * Open the same dialog scoped to a single bus (BusController@busTicketSales) —
     * the "Chiffres" item of the bus menu.
     */
    public function openBusTicketSales(int $busId): void
    {
        $bus = Bus::findOrFail($busId);

        $this->ticketSalesBusId = $busId;
        $this->ticketSalesDepartId = $bus->depart_id;
        $this->showTicketSalesModal = true;
    }

    public function closeTicketSales(): void
    {
        $this->showTicketSalesModal = false;
        $this->ticketSalesDepartId = null;
        $this->ticketSalesBusId = null;
    }

    public function openWaitingCustomers(int $departId): void
    {
        $this->waitingCustomersDepartId = $departId;
        $this->showWaitingCustomersContactFormat = false;
        $this->showWaitingCustomersModal = true;
    }

    public function closeWaitingCustomers(): void
    {
        $this->showWaitingCustomersModal = false;
        $this->showWaitingCustomersContactFormat = false;
        $this->waitingCustomersDepartId = null;
    }

    /**
     * Open the shared "Format de contact" dialog for a whole départ, or — when
     * $busId is given — a single bus of that départ (mirrors openBookingsRepartition).
     */
    public function openContactExport(int $departId, ?int $busId = null): void
    {
        $this->contactExportDepartId = $departId;
        $this->contactExportBusId = $busId;
        unset($this->contactExportPointDepOptions);
        $this->contactExportSelectedPointDepIds = collect($this->contactExportPointDepOptions)->pluck('id')->all();
        $this->showContactExportModal = true;
    }

    public function closeContactExport(): void
    {
        $this->showContactExportModal = false;
        $this->contactExportDepartId = null;
        $this->contactExportBusId = null;
        $this->contactExportSelectedPointDepIds = [];
    }

    public function contactExportLabel(): ?string
    {
        if ($this->contactExportDepartId === null) {
            return null;
        }

        $label = Depart::findOrFail($this->contactExportDepartId)->identifier(with_trajet_prefix: true);

        if ($this->contactExportBusId !== null) {
            $label .= ' — '.Bus::findOrFail($this->contactExportBusId)->name;
        }

        return $label;
    }

    /**
     * Point de départ filter options for the open contact export dialog,
     * straight from ContactExportService.
     *
     * @return array<int, array{id: int, name: string, bookingsCount: int}>
     */
    #[Computed]
    public function contactExportPointDepOptions(): array
    {
        if ($this->contactExportDepartId === null) {
            return [];
        }

        return app(ContactExportService::class)->pointDepFilterOptions($this->contactExportDepartId, $this->contactExportBusId);
    }

    /**
     * Distinct customer phone numbers for the checked point de départs, ready
     * to be joined into the clipboard text.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function contactExportPhoneNumbers(): array
    {
        if ($this->contactExportDepartId === null) {
            return [];
        }

        return app(ContactExportService::class)->phoneNumbers(
            $this->contactExportDepartId,
            $this->contactExportBusId,
            $this->contactExportSelectedPointDepIds,
        );
    }

    public function toggleWaitingCustomersContactFormat(): void
    {
        $this->showWaitingCustomersContactFormat = ! $this->showWaitingCustomersContactFormat;
    }

    /**
     * Phone numbers of the waiting customers, in the same "Format de contact" as the bookings export.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function waitingCustomerContactNumbers(): array
    {
        return app(ContactExportService::class)->normalizePhoneNumbers(
            collect($this->waitingCustomerRows)->pluck('phoneNumber')
        );
    }

    public function contactExportFormattedText(): string
    {
        return app(ContactExportService::class)->formatForCopy($this->contactExportPhoneNumbers);
    }

    public function openBookingsRepartition(int $departId, ?int $busId = null): void
    {
        $this->bookingsRepartitionDepartId = $departId;
        $this->bookingsRepartitionBusId = $busId;
        $this->showBookingsRepartitionModal = true;
    }

    public function closeBookingsRepartition(): void
    {
        $this->showBookingsRepartitionModal = false;
        $this->bookingsRepartitionDepartId = null;
        $this->bookingsRepartitionBusId = null;
    }

    /**
     * Open or close a bus's bookings through BusController@toggleClose (the legacy
     * "Clôturer réservations" switch); the list re-renders with the new state.
     */
    public function toggleBusClosed(int $busId): void
    {
        $bus = Bus::findOrFail($busId);

        request()->merge(['closed' => ! $bus->closed]);

        try {
            app(BusController::class)->toggleClose($bus, request());
        } catch (\Throwable $exception) {
            session()->flash('error', $exception->getMessage());

            return;
        }

        unset($this->departRows);

        session()->flash('status', $bus->fresh()->closed
            ? 'Les réservations du bus '.$bus->name.' ont été clôturées.'
            : 'Les réservations du bus '.$bus->name.' ont été réouvertes.');
    }

    public function askToDeleteBus(int $busId): void
    {
        $this->deleteBusId = $busId;
        $this->showDeleteBusModal = true;
    }

    public function openBusBookingsTransfer(int $busId): void
    {
        $this->transferSourceBusId = $busId;
        $this->transferTargetBusId = null;
        $this->transferType = 2;
        $this->transferCount = -1;
        $this->busTransferErrorMessage = null;
        $this->showBusTransferModal = true;
    }

    public function closeBusBookingsTransfer(): void
    {
        $this->showBusTransferModal = false;
        $this->transferSourceBusId = null;
        $this->transferTargetBusId = null;
        $this->busTransferErrorMessage = null;
    }

    public function transferSourceBusLabel(): ?string
    {
        if ($this->transferSourceBusId === null) {
            return null;
        }

        return Bus::findOrFail($this->transferSourceBusId)->full_name;
    }

    /**
     * Upcoming départs (soonest first) and their buses that the source bus's
     * réservations can be transferred to (the source bus itself excluded).
     *
     * @return array<int, array{label: string, buses: array<int, array{id: int, name: string, seatsLeft: int}>}>
     */
    #[Computed]
    public function busTransferTargetOptions(): array
    {
        if ($this->transferSourceBusId === null) {
            return [];
        }

        return Depart::query()
            ->where('date', '>', now())
            ->with(['trajet', 'buses'])
            ->orderBy('date')
            ->get()
            ->map(fn (Depart $upcomingDepart): array => [
                'label' => $upcomingDepart->identifier(with_trajet_prefix: true),
                'buses' => $upcomingDepart->buses
                    ->reject(fn (Bus $candidateBus): bool => $candidateBus->id === $this->transferSourceBusId)
                    ->map(fn (Bus $candidateBus): array => [
                        'id' => $candidateBus->id,
                        'name' => $candidateBus->name,
                        'seatsLeft' => $candidateBus->seatsLeft(),
                    ])
                    ->values()
                    ->all(),
            ])
            ->filter(fn (array $departOption): bool => $departOption['buses'] !== [])
            ->values()
            ->all();
    }

    /**
     * Move réservations from the source bus to the chosen target through
     * BusController@transferBookings (the legacy BusManager business logic:
     * refuses with a 422 when the target lacks seats for paid bookings).
     */
    public function confirmBusBookingsTransfer(): void
    {
        $this->busTransferErrorMessage = null;

        $this->validate([
            'transferTargetBusId' => ['required', 'integer', 'different:transferSourceBusId'],
            'transferType' => ['required', 'integer', 'in:1,2,3'],
            'transferCount' => ['required', 'integer', 'min:-1'],
        ], [
            'transferTargetBusId.required' => 'Choisissez le bus de destination.',
            'transferTargetBusId.different' => 'Le bus de destination doit être différent du bus source.',
        ]);

        $sourceBus = Bus::findOrFail($this->transferSourceBusId);

        request()->merge([
            'targetBusId' => $this->transferTargetBusId,
            'numberOfBookingsToTransfer' => $this->transferType === 3 ? -1 : $this->transferCount,
            'transferType' => $this->transferType,
        ]);

        try {
            $transferResponse = app(BusController::class)->transferBookings($sourceBus, request());
        } catch (\Throwable $exception) {
            $this->busTransferErrorMessage = $exception->getMessage();

            return;
        }

        if ($transferResponse->getStatusCode() !== 200) {
            $this->busTransferErrorMessage = data_get($transferResponse->getData(true), 'message', "Le transfert n'a pas pu être effectué.");

            return;
        }

        $this->closeBusBookingsTransfer();
        unset($this->departRows);
        session()->flash('status', 'Les réservations ont été transférées.');
    }

    public function closeDeleteBusModal(): void
    {
        $this->showDeleteBusModal = false;
        $this->deleteBusId = null;
    }

    public function deleteBusLabel(): ?string
    {
        if ($this->deleteBusId === null) {
            return null;
        }

        return Bus::findOrFail($this->deleteBusId)->full_name;
    }

    /**
     * Delete the bus through BusController@destroy (the legacy business logic:
     * refuses with a 422 when the bus still has bookings, otherwise deletes its
     * heures de départ + seats + the bus). The list re-renders afterwards.
     */
    public function confirmDeleteBus(): void
    {
        $busId = $this->deleteBusId;

        $this->closeDeleteBusModal();

        if ($busId === null) {
            return;
        }

        if (! PermissionName::DeleteBus->allowedForCurrentUser()) {
            session()->flash('error', PermissionName::DeleteBus->unauthorizedMessage());

            return;
        }

        $bus = Bus::findOrFail($busId);
        $busName = $bus->name;

        $destroyResponse = app(BusController::class)->destroy($bus);

        if ($destroyResponse->getStatusCode() === 422) {
            session()->flash('error', $destroyResponse->getData(true)['message'] ?? 'Le bus n\'a pas pu être supprimé.');

            return;
        }

        unset($this->departRows);
        session()->flash('status', 'Le bus '.$busName.' a été supprimé.');
    }

    public function openBusSeats(int $busId): void
    {
        $this->busSeatsBusId = $busId;
        $this->selectedBusSeatIds = [];
        $this->busSeatsFlashMessage = null;
        $this->resetBusSeatCountForm();
        $this->showBusSeatsModal = true;
    }

    public function closeBusSeats(): void
    {
        $this->showBusSeatsModal = false;
        $this->busSeatsBusId = null;
        $this->selectedBusSeatIds = [];
        $this->busSeatsFlashMessage = null;
        $this->resetBusSeatCountForm();
    }

    public function busSeatsBusLabel(): ?string
    {
        if ($this->busSeatsBusId === null) {
            return null;
        }

        return Bus::findOrFail($this->busSeatsBusId)->full_name;
    }

    public function toggleBusSeatSelection(int $seatId): void
    {
        if (in_array($seatId, $this->selectedBusSeatIds, true)) {
            $this->selectedBusSeatIds = array_values(array_diff($this->selectedBusSeatIds, [$seatId]));

            return;
        }

        $this->selectedBusSeatIds[] = $seatId;
    }

    public function clearBusSeatSelection(): void
    {
        $this->selectedBusSeatIds = [];
    }

    /**
     * Editable seat rows for the "Gestion des sièges" grid, straight from
     * BusController@seatsForAdmin.
     *
     * @return array<int, array{id: int, name: string, booked: bool, locked: bool}>
     */
    #[Computed]
    public function busSeatRows(): array
    {
        if ($this->busSeatsBusId === null) {
            return [];
        }

        $bus = Bus::findOrFail($this->busSeatsBusId);

        return collect(app(BusController::class)->seatsForAdmin($bus))
            ->map(fn (array $row): array => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'booked' => (bool) $row['booked'],
                'locked' => (bool) $row['locked'],
            ])
            ->all();
    }

    /**
     * @return array{free: int, booked: int, locked: int, total: int}
     */
    public function busSeatStatistics(): array
    {
        $rows = collect($this->busSeatRows);

        return [
            'free' => $rows->filter(fn (array $row): bool => ! $row['booked'] && ! $row['locked'])->count(),
            'booked' => $rows->where('booked', true)->count(),
            'locked' => $rows->where('locked', true)->count(),
            'total' => $rows->count(),
        ];
    }

    /**
     * Apply a bulk action (lock / unlock / book / unbook) to the selected seats
     * through BusController@performBulkAction (the legacy bulk-action endpoint).
     */
    public function performBusSeatsBulkAction(string $busSeatsBulkAction): void
    {
        if ($this->busSeatsBusId === null || $this->selectedBusSeatIds === []) {
            return;
        }

        $bus = Bus::findOrFail($this->busSeatsBusId);

        request()->merge(['seat_ids' => $this->selectedBusSeatIds]);
        request()->query->set('action', $busSeatsBulkAction);

        $bulkActionResponse = app(BusController::class)->performBulkAction($bus, request());
        $bulkActionPayload = $bulkActionResponse->getData(true);

        $this->busSeatsFlashMessage = $bulkActionPayload['message'] ?? 'Action effectuée.';
        $this->selectedBusSeatIds = [];
        unset($this->busSeatRows, $this->departRows);
    }

    /**
     * Free seats stuck as booked without an active booking, through
     * BusController@freeSeatsOfBus (the legacy "Libérer les sièges bloqués").
     */
    public function freeStuckBusSeats(): void
    {
        if ($this->busSeatsBusId === null) {
            return;
        }

        $bus = Bus::findOrFail($this->busSeatsBusId);

        $freeSeatsResponse = app(BusController::class)->freeSeatsOfBus($bus, app(BusService::class));

        $this->busSeatsFlashMessage = $freeSeatsResponse->getData(true)['message'] ?? 'Sièges libérés.';
        $this->selectedBusSeatIds = [];
        unset($this->busSeatRows, $this->departRows);
    }

    private function resetBusSeatCountForm(): void
    {
        $this->showBusSeatCountForm = false;
        $this->busSeatCountChangeType = 'add';
        $this->busSeatCountChangeAmount = null;
        $this->busSeatCountErrorMessage = null;
    }

    public function toggleBusSeatCountForm(): void
    {
        $this->showBusSeatCountForm = ! $this->showBusSeatCountForm;
        $this->busSeatCountErrorMessage = null;
    }

    /**
     * Adds or removes seats on the bus of the open "Gestion des sièges" dialog (vehicle swapped for a
     * bigger or smaller one), see BusService::adjustSeatCount().
     */
    public function applyBusSeatCountChange(BusService $busService): void
    {
        $this->busSeatCountErrorMessage = null;

        if ($this->busSeatsBusId === null) {
            return;
        }

        if (! PermissionName::EditBus->allowedForCurrentUser()) {
            $this->busSeatCountErrorMessage = PermissionName::EditBus->unauthorizedMessage();

            return;
        }

        $validated = $this->validate([
            'busSeatCountChangeType' => ['required', 'in:add,remove'],
            'busSeatCountChangeAmount' => ['required', 'integer', 'min:1', 'max:100'],
        ], attributes: ['busSeatCountChangeAmount' => 'nombre de sièges']);

        $seatCountDelta = $validated['busSeatCountChangeAmount'] * ($validated['busSeatCountChangeType'] === 'add' ? 1 : -1);

        try {
            $seatChange = $busService->adjustSeatCount(Bus::findOrFail($this->busSeatsBusId), $seatCountDelta);
        } catch (DomainException $domainException) {
            $this->busSeatCountErrorMessage = $domainException->getMessage();

            return;
        }

        sort($seatChange['addedOrRemovedSeatNumbers']);
        $this->busSeatsFlashMessage = ($seatCountDelta > 0 ? 'Sièges ajoutés : ' : 'Sièges retirés : ')
            .implode(', ', $seatChange['addedOrRemovedSeatNumbers'])
            .'. Le bus compte maintenant '.$seatChange['newSeatCount'].' sièges.'
            .($seatChange['wasReopened'] ? ' Le bus a été rouvert.' : '');

        $this->resetBusSeatCountForm();
        $this->selectedBusSeatIds = [];
        unset($this->busSeatRows, $this->departRows);
    }

    public function askToMarkDepartArrived(int $departId): void
    {
        $this->markDepartArrivedId = $departId;
        $this->showMarkDepartArrivedModal = true;
    }

    public function closeMarkDepartArrivedModal(): void
    {
        $this->showMarkDepartArrivedModal = false;
        $this->markDepartArrivedId = null;
    }

    public function markDepartArrivedLabel(): ?string
    {
        if ($this->markDepartArrivedId === null) {
            return null;
        }

        return Depart::findOrFail($this->markDepartArrivedId)->identifier(with_trajet_prefix: true);
    }

    /**
     * Marks the pending départ as arrived, which creates the customer feedback calls to make.
     */
    public function confirmMarkDepartArrived(): void
    {
        $departId = $this->markDepartArrivedId;

        $this->closeMarkDepartArrivedModal();

        if ($departId === null) {
            return;
        }

        if (! PermissionName::MarkDepartArrived->allowedForCurrentUser()) {
            session()->flash('error', PermissionName::MarkDepartArrived->unauthorizedMessage());
            $this->redirectRoute('back-office.departs.index', navigate: true);

            return;
        }

        $depart = Depart::findOrFail($departId);

        try {
            $callsCount = app(DepartFeedbackService::class)->markDepartArrived($depart, auth()->user());
            session()->flash('status', 'Le départ '.$depart->identifier(with_trajet_prefix: true).' est marqué comme arrivé : '.$callsCount.' appel(s) client à passer.');
        } catch (\Throwable $exception) {
            session()->flash('error', $exception->getMessage());
        }

        $this->redirectRoute('back-office.departs.index', navigate: true);
    }

    public function askToCancelDepart(int $departId): void
    {
        $this->cancelDepartId = $departId;
        $this->showCancelDepartModal = true;
    }

    public function closeCancelDepartModal(): void
    {
        $this->showCancelDepartModal = false;
        $this->cancelDepartId = null;
    }

    public function cancelDepartLabel(): ?string
    {
        if ($this->cancelDepartId === null) {
            return null;
        }

        return Depart::findOrFail($this->cancelDepartId)->identifier(with_trajet_prefix: true);
    }

    /**
     * Cancel the pending départ through DepartController@cancelDepart (soft cancel
     * when it has bookings, hard delete otherwise); the legacy JSON path is unchanged.
     */
    public function confirmCancelDepart(): void
    {
        $departId = $this->cancelDepartId;

        $this->closeCancelDepartModal();

        if ($departId === null) {
            return;
        }

        $depart = Depart::findOrFail($departId);
        $departLabel = $depart->identifier(with_trajet_prefix: true);

        try {
            app(DepartController::class)->cancelDepart($depart);
            session()->flash('status', 'Le départ '.$departLabel.' a été annulé.');
        } catch (\Throwable $exception) {
            session()->flash('error', $exception->getMessage());
        }

        $this->redirectRoute('back-office.departs.index', navigate: true);
    }

    public function openScheduleManagement(int $departId, ?int $busId = null): void
    {
        $this->scheduleManagementDepartId = $departId;
        $this->scheduleManagementScope = $busId !== null
            ? 'bus:'.$busId
            : $this->defaultScheduleManagementScope();
        $this->scheduleManagementFlashMessage = null;
        $this->resetValidation();
        $this->loadScheduleManagementRows();
        $this->showScheduleManagementModal = true;
    }

    public function closeScheduleManagement(): void
    {
        $this->showScheduleManagementModal = false;
        $this->scheduleManagementDepartId = null;
        $this->scheduleManagementScope = 'depart';
        $this->scheduleManagementRows = [];
        $this->scheduleManagementFlashMessage = null;
        $this->resetValidation();
    }

    public function updatedScheduleManagementScope(): void
    {
        $this->scheduleManagementFlashMessage = null;
        $this->resetValidation();
        $this->loadScheduleManagementRows();
    }

    /**
     * Buses of the départ whose rendez-vous can be managed, for the scope picker.
     *
     * @return array<int, array{id: int, name: string}>
     */
    #[Computed]
    public function scheduleManagementBuses(): array
    {
        if ($this->scheduleManagementDepartId === null) {
            return [];
        }

        return Depart::findOrFail($this->scheduleManagementDepartId)
            ->buses()
            ->get()
            ->map(fn (Bus $bus): array => ['id' => $bus->id, 'name' => $bus->name])
            ->all();
    }

    public function scheduleManagementDepartLabel(): ?string
    {
        if ($this->scheduleManagementDepartId === null) {
            return null;
        }

        return Depart::findOrFail($this->scheduleManagementDepartId)->identifier(with_trajet_prefix: true);
    }

    /**
     * Reload the editable rendez-vous rows for the current scope, straight from
     * DepartController@busStopSchedules (the legacy JSON path).
     */
    public function loadScheduleManagementRows(): void
    {
        if ($this->scheduleManagementDepartId === null) {
            $this->scheduleManagementRows = [];

            return;
        }

        $depart = Depart::findOrFail($this->scheduleManagementDepartId);

        request()->merge(['bus_id' => $this->selectedScheduleManagementBusId()]);

        $busStopSchedules = app(DepartController::class)
            ->busStopSchedules($depart, request())
            ->getData(true);

        $this->scheduleManagementRows = collect($busStopSchedules)
            ->map(fn (array $busStopSchedule): array => [
                'id' => (int) $busStopSchedule['id'],
                'pointDepName' => (string) $busStopSchedule['pointDep'],
                'rendezVousPoint' => (string) ($busStopSchedule['rendezVousPoint'] ?? ''),
                'rendezVousSchedule' => (string) $busStopSchedule['rendezVousSchedule'],
                'isActive' => ! (bool) $busStopSchedule['disabled'],
            ])
            ->all();
    }

    /**
     * Persist every rendez-vous row through DepartController@updateBusStopSchedules.
     */
    public function saveScheduleManagementRows(): void
    {
        if ($this->scheduleManagementDepartId === null || $this->scheduleManagementRows === []) {
            return;
        }

        $this->validate([
            'scheduleManagementRows.*.rendezVousPoint' => ['required', 'string', 'max:100'],
            'scheduleManagementRows.*.rendezVousSchedule' => ['required', 'date_format:H:i'],
        ], [
            'scheduleManagementRows.*.rendezVousPoint.required' => 'Le point de rendez-vous est obligatoire.',
            'scheduleManagementRows.*.rendezVousPoint.max' => 'Le point de rendez-vous ne peut pas dépasser 100 caractères.',
            'scheduleManagementRows.*.rendezVousSchedule.required' => "L'heure de rendez-vous est obligatoire.",
            'scheduleManagementRows.*.rendezVousSchedule.date_format' => "L'heure de rendez-vous doit être au format HH:MM.",
        ]);

        if (! PermissionName::UpdateSchedules->allowedForCurrentUser()) {
            $this->scheduleManagementFlashMessage = PermissionName::UpdateSchedules->unauthorizedMessage();

            return;
        }

        $depart = Depart::findOrFail($this->scheduleManagementDepartId);

        $busStopSchedules = collect($this->scheduleManagementRows)
            ->map(fn (array $row): array => [
                'id' => $row['id'],
                'pointDep' => $row['pointDepName'],
                'rendezVousPoint' => $row['rendezVousPoint'],
                'rendezVousSchedule' => $row['rendezVousSchedule'],
                'disabled' => ! $row['isActive'],
            ])
            ->all();

        request()->merge(['busStopSchedules' => $busStopSchedules]);

        app(DepartController::class)->updateBusStopSchedules($depart, request());

        $this->scheduleManagementFlashMessage = 'Les rendez-vous ont été enregistrés.';
        $this->loadScheduleManagementRows();
    }

    /**
     * Create a rendez-vous row for every point de départ of the trajet that the
     * selected bus does not have yet, through DepartController@addPointDepsSchedulesForBus
     * (the legacy "Ajouter tous les arrêts" button). Only available in a bus scope.
     */
    public function addAllBusStopSchedules(): void
    {
        $busId = $this->selectedScheduleManagementBusId();

        if ($busId === null) {
            return;
        }

        try {
            app(DepartController::class)->addPointDepsSchedulesForBus(Bus::findOrFail($busId));
            $this->scheduleManagementFlashMessage = 'Les arrêts ont été ajoutés.';
        } catch (\Throwable $exception) {
            $this->scheduleManagementFlashMessage = $exception->getMessage();
        }

        $this->loadScheduleManagementRows();
    }

    public function scheduleManagementScopeIsBus(): bool
    {
        return $this->selectedScheduleManagementBusId() !== null;
    }

    /**
     * Open on the first bus of the départ when it has any (that is where the
     * rendez-vous actually live nowadays); fall back to the départ-wide scope.
     */
    private function defaultScheduleManagementScope(): string
    {
        $buses = $this->scheduleManagementBuses();

        return $buses === [] ? 'depart' : 'bus:'.$buses[0]['id'];
    }

    private function selectedScheduleManagementBusId(): ?int
    {
        if (! str_starts_with($this->scheduleManagementScope, 'bus:')) {
            return null;
        }

        return (int) substr($this->scheduleManagementScope, strlen('bus:'));
    }

    public function ticketSalesDepartLabel(): ?string
    {
        if ($this->ticketSalesBusId !== null) {
            return Bus::findOrFail($this->ticketSalesBusId)->full_name;
        }

        if ($this->ticketSalesDepartId === null) {
            return null;
        }

        return Depart::findOrFail($this->ticketSalesDepartId)->identifier(with_trajet_prefix: true);
    }

    public function waitingCustomersDepartLabel(): ?string
    {
        if ($this->waitingCustomersDepartId === null) {
            return null;
        }

        return Depart::findOrFail($this->waitingCustomersDepartId)->identifier(with_trajet_prefix: true);
    }

    /**
     * Customers whose booking attempt failed (bus full/closed...) and who sit on the
     * départ's waiting list, oldest first. Each customer appears once, with the time of
     * their latest attempt.
     *
     * @return array<int, array{id: int, fullName: string, phoneNumber: string|null, busName: string|null, reasonLabel: string|null, bookedAt: string}>
     */
    #[Computed]
    public function waitingCustomerRows(): array
    {
        if ($this->waitingCustomersDepartId === null) {
            return [];
        }

        return app(WaitingCustomerService::class)->waitingCustomerRowsForDepart($this->waitingCustomersDepartId);
    }

    public function bookingsRepartitionDepartLabel(): ?string
    {
        if ($this->bookingsRepartitionDepartId === null) {
            return null;
        }

        $label = Depart::findOrFail($this->bookingsRepartitionDepartId)->identifier(with_trajet_prefix: true);

        if ($this->bookingsRepartitionBusId !== null) {
            $label .= ' — '.Bus::findOrFail($this->bookingsRepartitionBusId)->name;
        }

        return $label;
    }

    /**
     * Ticket sales grouped by "vendu par". Scoped to a single bus
     * (BusController@busTicketSales) when the dialog was opened from the bus menu,
     * otherwise to the whole départ (DepartController@ticketSales).
     *
     * @return array<int, array{soldBy: string|null, total: float}>
     */
    #[Computed]
    public function ticketSalesRows(): array
    {
        if ($this->ticketSalesBusId !== null) {
            $bus = Bus::findOrFail($this->ticketSalesBusId);
            $legacyRows = app(BusController::class)->busTicketSales($bus)->getData(true);
        } elseif ($this->ticketSalesDepartId !== null) {
            $depart = Depart::findOrFail($this->ticketSalesDepartId);
            $legacyRows = app(DepartController::class)->ticketSales($depart)->getData(true);
        } else {
            return [];
        }

        return collect($legacyRows)
            ->map(fn (array $row): array => [
                'soldBy' => $row['soldBy'] ?? null,
                'total' => (float) ($row['total'] ?? 0),
            ])
            ->all();
    }

    public function ticketSalesTotal(): float
    {
        return collect($this->ticketSalesRows)->sum('total');
    }

    /**
     * Paid-booking count per point de départ for the selected départ, straight
     * from DepartController@bookingGroupingsCount.
     *
     * @return array<int, array{name: string, bookingsCount: int, cumulativeCount: int}>
     */
    #[Computed]
    public function bookingsRepartitionRows(): array
    {
        if ($this->bookingsRepartitionDepartId === null) {
            return [];
        }

        $depart = Depart::findOrFail($this->bookingsRepartitionDepartId);

        if ($this->bookingsRepartitionBusId !== null) {
            request()->merge(['bus_id' => $this->bookingsRepartitionBusId]);
        }

        $runningTotal = 0;

        return collect(app(DepartController::class)->bookingGroupingsCount($depart, request())->getData(true))
            ->map(function (array $row) use (&$runningTotal): array {
                $runningTotal += (int) $row['bookingsCount'];

                return [
                    'name' => $row['name'],
                    'bookingsCount' => (int) $row['bookingsCount'],
                    'cumulativeCount' => $runningTotal,
                ];
            })
            ->all();
    }

    public function bookingsRepartitionTotal(): int
    {
        return collect($this->bookingsRepartitionRows)->sum('bookingsCount');
    }

    public function render(): View
    {
        return view('livewire.back-office.depart-list')->title('Départs — Back Office');
    }
}
