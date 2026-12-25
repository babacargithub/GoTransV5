<?php

namespace App\Livewire\BackOffice;

use App\Enums\IncidentFollowUpStatus;
use App\Enums\IncidentScope;
use App\Enums\IncidentStatus;
use App\Enums\PermissionName;
use App\Jobs\SendIncidentCustomerSmsJob;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Customer;
use App\Models\CustomerDiscount;
use App\Models\Depart;
use App\Models\Incident;
use App\Models\IncidentCustomer;
use App\Models\IncidentType;
use App\Services\ContactExportService;
use App\Services\NotificationService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Back office "Incidents" page (Clients menu).
 *
 * Lists what went wrong on départs and buses (trip cancelled, long delay...) with the customers each incident
 * affected, so the manager can follow up with every one of them: call or text them and note the compensation
 * decided. Phase 1 only tracks: a compensation decision is recorded as text, never executed.
 *
 * An incident is reported here ("Rapporter un incident") or from a bus's passengers page, which sends its
 * selected bookings through the `depart`, `bus` and `bookings` query values to prefill the form.
 */
#[Layout('components.layouts.back-office')]
class IncidentList extends Component
{
    public const DEPART_HISTORY_DAYS = 60;

    public const DESCRIPTION_EXCERPT_LENGTH = 50;

    private const CUSTOMER_SEARCH_MINIMUM_LENGTH = 3;

    private const CUSTOMER_SEARCH_RESULTS_LIMIT = 8;

    public const SMS_MAX_LENGTH = 480;

    /**
     * Words the manager can put in an SMS, replaced for the customer receiving it.
     */
    public const SMS_PLACEHOLDERS = ['{client}', '{depart}', '{incident}', '{date}'];

    public const SMS_DEFAULT_MESSAGE = 'Bonjour {client}, concernant « {incident} » sur le départ {depart} du {date} : ';

    public string $statusFilter = '';

    public string $typeFilter = '';

    public string $scopeFilter = '';

    public bool $showReportModal = false;

    /**
     * Set while an existing incident is edited in the report form (its départ and bus stay fixed).
     */
    public ?int $editingIncidentId = null;

    public bool $showDeleteIncidentModal = false;

    public ?int $deletingIncidentId = null;

    public string $reportTitle = '';

    /**
     * Whether the incident touches one customer or several (an IncidentScope value).
     */
    public string $reportScope = 'multiple_customers';

    /**
     * The picked booking while the scope is a single customer (mirrored into reportBookingIds).
     */
    public ?int $reportSingleBookingId = null;

    public ?int $reportTypeId = null;

    public ?int $reportDepartId = null;

    public ?int $reportBusId = null;

    public string $reportOccurredAt = '';

    public string $reportDescription = '';

    /**
     * Bookings ticked in the "clients touchés" multi-select; each stands for its customer.
     *
     * @var array<int, int|string>
     */
    public array $reportBookingIds = [];

    public bool $showDescriptionModal = false;

    public ?int $describedIncidentId = null;

    public bool $showCustomersModal = false;

    /**
     * Incident-customer ids ticked in the customers dialog (what the export buttons act on).
     *
     * @var array<int, int|string>
     */
    public array $selectedIncidentCustomerIds = [];

    public bool $showContactFormat = false;

    public bool $showSmsModal = false;

    /**
     * Incident-customer ids the SMS dialog writes to (one when opened from a row, several from the ticked ones).
     *
     * @var array<int, int>
     */
    public array $smsIncidentCustomerIds = [];

    public string $smsMessage = '';

    public bool $showAddCustomerForm = false;

    public string $addCustomerSearchQuery = '';

    public bool $showDiscountModal = false;

    /** @var array<int, int> */
    public array $discountIncidentCustomerIds = [];

    public ?int $discountAmount = null;

    public string $discountReason = '';

    public bool $notifyCustomersOfDiscount = false;

    /** The amount typed a second time before customers are notified, to catch a typing mistake. */
    public ?int $discountAmountRepeated = null;

    /** True on the last step, where the manager reads the recap and confirms the notification. */
    public bool $isConfirmingDiscount = false;

    public ?int $viewedIncidentId = null;

    public bool $showTypesModal = false;

    public ?int $editingTypeId = null;

    public string $typeName = '';

    public function mount(): void
    {
        PermissionName::ManageIncidents->authorizeForCurrentUser();

        $departId = request()->integer('depart');

        if ($departId > 0 && Depart::query()->withoutGlobalScope('notCanceled')->whereKey($departId)->exists()) {
            $this->openReportModal();
            $this->reportDepartId = $departId;
            $busId = request()->integer('bus');
            $this->reportBusId = $busId > 0 && Bus::query()->whereKey($busId)->where('depart_id', $departId)->exists() ? $busId : null;

            $requestedBookingIds = collect(explode(',', (string) request()->query('bookings')))
                ->map(fn (string $bookingId): int => (int) $bookingId)
                ->filter();
            $this->reportBookingIds = collect($this->reportBookingOptions)
                ->pluck('id')
                ->filter(fn (int $bookingId): bool => $requestedBookingIds->contains($bookingId))
                ->values()
                ->all();

            if (count($this->reportBookingIds) === 1) {
                $this->reportScope = IncidentScope::SingleCustomer->value;
                $this->reportSingleBookingId = $this->reportBookingIds[0];
            }
        }
    }

    /* ---- list ---- */

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function incidentRows(): array
    {
        return Incident::query()
            ->with(['incidentType', 'depart.trajet', 'bus'])
            ->withCount([
                'incidentCustomers',
                'incidentCustomers as ongoing_handling_count' => fn (Builder $query) => $query->where('follow_up_status', IncidentFollowUpStatus::OngoingHandling),
                'incidentCustomers as resolved_count' => fn (Builder $query) => $query->where('follow_up_status', IncidentFollowUpStatus::Resolved),
                'incidentCustomers as no_solution_count' => fn (Builder $query) => $query->where('follow_up_status', IncidentFollowUpStatus::NoSolution),
                'incidentCustomers as solution_rejected_count' => fn (Builder $query) => $query->where('follow_up_status', IncidentFollowUpStatus::SolutionRejectedByCustomer),
            ])
            ->when($this->statusFilter !== '', fn (Builder $query) => $query->where('status', $this->statusFilter))
            ->when($this->typeFilter !== '', fn (Builder $query) => $query->where('incident_type_id', (int) $this->typeFilter))
            ->when(IncidentScope::tryFrom($this->scopeFilter) !== null, fn (Builder $query) => $query->where('scope', $this->scopeFilter))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (Incident $incident): array => [
                'id' => $incident->id,
                'title' => $incident->title,
                'typeName' => $incident->incidentType->name,
                'descriptionExcerpt' => $this->excerptOf($incident->description),
                'hasLongDescription' => $this->isLongDescription($incident->description),
                'departLabel' => $incident->depart?->identifier(with_trajet_prefix: true) ?? '—',
                'busName' => $incident->bus?->name,
                'occurredAtLabel' => $incident->occurred_at->format('d/m/Y H:i'),
                'status' => $incident->status,
                'customersCount' => $incident->incident_customers_count,
                'scope' => $incident->scope,
                'stateCounts' => collect([
                    [IncidentFollowUpStatus::OngoingHandling, $incident->ongoing_handling_count],
                    [IncidentFollowUpStatus::Resolved, $incident->resolved_count],
                    [IncidentFollowUpStatus::NoSolution, $incident->no_solution_count],
                    [IncidentFollowUpStatus::SolutionRejectedByCustomer, $incident->solution_rejected_count],
                ])->filter(fn (array $stateCount): bool => $stateCount[1] > 0)
                    ->map(fn (array $stateCount): array => [
                        'label' => $stateCount[0]->label(),
                        'color' => $stateCount[0]->badgeColor(),
                        'count' => $stateCount[1],
                    ])->values()->all(),
            ])
            ->all();
    }

    /**
     * The description on one line, cut at {@see self::DESCRIPTION_EXCERPT_LENGTH} characters ("…" added when cut).
     */
    private function excerptOf(?string $description): ?string
    {
        if ($description === null || trim($description) === '') {
            return null;
        }

        return Str::limit(preg_replace('/\s+/', ' ', trim($description)), self::DESCRIPTION_EXCERPT_LENGTH);
    }

    private function isLongDescription(?string $description): bool
    {
        return $description !== null
            && mb_strlen(preg_replace('/\s+/', ' ', trim($description))) > self::DESCRIPTION_EXCERPT_LENGTH;
    }

    public function openDescriptionModal(int $incidentId): void
    {
        $this->describedIncidentId = $incidentId;
        $this->showDescriptionModal = true;
    }

    public function closeDescriptionModal(): void
    {
        $this->showDescriptionModal = false;
        $this->describedIncidentId = null;
    }

    /**
     * @return array{title: string, description: string}|null
     */
    #[Computed]
    public function describedIncident(): ?array
    {
        $incident = $this->describedIncidentId === null ? null : Incident::query()->find($this->describedIncidentId);

        return $incident === null ? null : [
            'title' => $incident->title,
            'description' => (string) $incident->description,
        ];
    }

    public function toggleIncidentStatus(int $incidentId): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $incident = Incident::query()->findOrFail($incidentId);
        $incident->update([
            'status' => $incident->status === IncidentStatus::Open ? IncidentStatus::Resolved : IncidentStatus::Open,
        ]);

        unset($this->incidentRows);
    }

    /* ---- report an incident ---- */

    public function openReportModal(): void
    {
        $this->resetReportForm();
        $this->showReportModal = true;
    }

    public function closeReportModal(): void
    {
        $this->showReportModal = false;
        $this->resetReportForm();
    }

    private function resetReportForm(): void
    {
        $this->editingIncidentId = null;
        $this->reportTitle = '';
        $this->reportScope = IncidentScope::MultipleCustomers->value;
        $this->reportSingleBookingId = null;
        $this->reportTypeId = null;
        $this->reportDepartId = null;
        $this->reportBusId = null;
        $this->reportOccurredAt = now()->format('Y-m-d\TH:i');
        $this->reportDescription = '';
        $this->reportBookingIds = [];
        $this->resetValidation();
        unset($this->reportDepartOptions, $this->reportBusOptions, $this->reportBookingOptions);
    }

    public function openEditModal(int $incidentId): void
    {
        $incident = Incident::query()->with('incidentCustomers')->findOrFail($incidentId);

        $this->resetReportForm();
        $this->editingIncidentId = $incident->id;
        $this->reportTitle = $incident->title;
        $this->reportScope = $incident->scope->value;
        $this->reportTypeId = $incident->incident_type_id;
        $this->reportDepartId = $incident->depart_id;
        $this->reportBusId = $incident->bus_id;
        $this->reportOccurredAt = $incident->occurred_at->format('Y-m-d\TH:i');
        $this->reportDescription = (string) $incident->description;
        $this->reportBookingIds = $incident->incidentCustomers->pluck('booking_id')->filter()->values()->all();
        $this->reportSingleBookingId = $this->reportBookingIds[0] ?? null;
        $this->showReportModal = true;
    }

    public function updatedReportDepartId(): void
    {
        $this->reportBusId = null;
        $this->reportBookingIds = [];
        unset($this->reportDepartOptions, $this->reportBusOptions, $this->reportBookingOptions);
    }

    public function updatedReportBusId(): void
    {
        $this->reportBusId = $this->reportBusId ?: null;
        unset($this->reportBookingOptions);

        $offeredBookingIds = collect($this->reportBookingOptions)->pluck('id');
        $this->reportBookingIds = collect($this->reportBookingIds)
            ->filter(fn ($bookingId): bool => $offeredBookingIds->contains((int) $bookingId))
            ->values()
            ->all();
    }

    public function updatedReportScope(): void
    {
        if ($this->reportScope === IncidentScope::SingleCustomer->value) {
            $this->reportBookingIds = array_slice($this->reportBookingIds, 0, 1);
            $this->reportSingleBookingId = $this->reportBookingIds[0] ?? null;
        }
    }

    public function updatedReportSingleBookingId(): void
    {
        $this->reportBookingIds = $this->reportSingleBookingId === null ? [] : [$this->reportSingleBookingId];
    }

    public function selectAllReportBookings(): void
    {
        if ($this->reportScope === IncidentScope::SingleCustomer->value) {
            return;
        }

        $this->reportBookingIds = collect($this->reportBookingOptions)->pluck('id')->all();
    }

    public function clearReportBookings(): void
    {
        $this->reportBookingIds = [];
    }

    /**
     * Recent and upcoming départs the incident can be attached to (plus the one already picked, however old).
     *
     * @return array<int, array{id: int, label: string}>
     */
    #[Computed]
    public function reportDepartOptions(): array
    {
        return Depart::query()
            ->withoutGlobalScope('notCanceled')
            ->with('trajet')
            ->where(function (Builder $query): void {
                $query->where('date', '>=', now()->subDays(self::DEPART_HISTORY_DAYS))
                    ->when($this->reportDepartId !== null, fn (Builder $query) => $query->orWhere('id', $this->reportDepartId));
            })
            ->orderByDesc('date')
            ->limit(200)
            ->get()
            ->map(fn (Depart $depart): array => [
                'id' => $depart->id,
                'label' => $depart->date->format('d/m/Y').' — '.$depart->identifier(with_trajet_prefix: true),
            ])
            ->all();
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    #[Computed]
    public function reportBusOptions(): array
    {
        if ($this->reportDepartId === null) {
            return [];
        }

        return Bus::query()
            ->where('depart_id', $this->reportDepartId)
            ->orderBy('id')
            ->get()
            ->map(fn (Bus $bus): array => ['id' => $bus->id, 'name' => (string) $bus->name])
            ->all();
    }

    /**
     * The passengers the manager can tick: bookings of the départ, narrowed to the bus when one is chosen.
     *
     * @return array<int, array{id: int, label: string}>
     */
    #[Computed]
    public function reportBookingOptions(): array
    {
        if ($this->reportDepartId === null) {
            return [];
        }

        return Booking::query()
            ->where('depart_id', $this->reportDepartId)
            ->when($this->reportBusId !== null, fn (Builder $query) => $query->where('bus_id', $this->reportBusId))
            ->whereHas('customer')
            ->with(['customer', 'bus', 'seat.seat'])
            ->get()
            ->sortBy(fn (Booking $booking): string => mb_strtolower((string) $booking->customer->full_name))
            ->map(fn (Booking $booking): array => [
                'id' => $booking->id,
                'label' => collect([
                    normalize_passenger_display_name($booking->customer->full_name),
                    $booking->customer->phone_number,
                    $booking->seat_number ? 'siège '.$booking->seat_number : null,
                    $this->reportBusId === null ? $booking->bus?->name : null,
                ])->filter()->implode(' · '),
            ])
            ->values()
            ->all();
    }

    #[Computed]
    public function incidentTypeOptions(): array
    {
        return IncidentType::query()->orderBy('name')->get(['id', 'name'])->map(fn (IncidentType $type): array => [
            'id' => $type->id,
            'name' => $type->name,
        ])->all();
    }

    public function saveIncident(): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $isEditing = $this->editingIncidentId !== null;

        $this->validate([
            'reportTitle' => ['required', 'string', 'max:255'],
            'reportTypeId' => ['required', 'integer', 'exists:incident_types,id'],
            'reportDepartId' => ['required', 'integer', 'exists:departs,id'],
            'reportBusId' => ['nullable', 'integer', Rule::exists('buses', 'id')->where('depart_id', $this->reportDepartId)],
            'reportOccurredAt' => ['required', 'date'],
            'reportDescription' => ['nullable', 'string', 'max:5000'],
            'reportScope' => ['required', Rule::enum(IncidentScope::class)],
            'reportBookingIds' => $isEditing ? ['array'] : ['required', 'array', 'min:1'],
            'reportBookingIds.*' => ['integer'],
        ], attributes: [
            'reportTitle' => 'titre',
            'reportTypeId' => 'type d\'incident',
            'reportDepartId' => 'départ',
            'reportBusId' => 'bus',
            'reportOccurredAt' => 'date de l\'incident',
            'reportDescription' => 'description',
            'reportScope' => 'portée',
            'reportBookingIds' => 'clients touchés',
        ], messages: [
            'reportBookingIds.required' => 'Sélectionnez au moins un client touché.',
            'reportBookingIds.min' => 'Sélectionnez au moins un client touché.',
        ]);

        if ($this->reportScope === IncidentScope::SingleCustomer->value && count($this->reportBookingIds) > 1) {
            $this->addError('reportBookingIds', 'Un incident « Un seul client » ne touche qu\'un client.');

            return;
        }

        if ($isEditing) {
            $this->updateIncident();

            return;
        }

        $affectedBookings = Booking::query()
            ->whereIn('id', array_map('intval', $this->reportBookingIds))
            ->where('depart_id', $this->reportDepartId)
            ->when($this->reportBusId !== null, fn (Builder $query) => $query->where('bus_id', $this->reportBusId))
            ->get()
            ->unique('customer_id');

        if ($affectedBookings->isEmpty()) {
            $this->addError('reportBookingIds', 'Les réservations choisies ne correspondent pas à ce départ.');

            return;
        }

        DB::transaction(function () use ($affectedBookings): void {
            $incident = Incident::create([
                'title' => trim($this->reportTitle),
                'incident_type_id' => $this->reportTypeId,
                'depart_id' => $this->reportDepartId,
                'bus_id' => $this->reportBusId,
                'occurred_at' => $this->reportOccurredAt,
                'description' => $this->reportDescription !== '' ? $this->reportDescription : null,
                'scope' => $this->reportScope,
                'status' => IncidentStatus::Open,
                'reported_by_user_id' => auth()->id(),
            ]);

            foreach ($affectedBookings as $booking) {
                $incident->incidentCustomers()->create([
                    'customer_id' => $booking->customer_id,
                    'booking_id' => $booking->id,
                    'follow_up_status' => IncidentFollowUpStatus::OngoingHandling,
                ]);
            }
        });

        $affectedCustomersCount = $affectedBookings->count();
        unset($this->incidentRows);
        $this->closeReportModal();
        session()->flash('status', 'Incident enregistré : '.$affectedCustomersCount.' client'.($affectedCustomersCount > 1 ? 's' : '').' à suivre.');
    }

    /**
     * Saves the edited fields and re-syncs the affected customers with the ticks: a customer is removed (with
     * their follow-up) only when their booking is offered in the list and was unticked, so customers whose
     * booking was cancelled since are never dropped by accident. The départ and bus do not change.
     */
    private function updateIncident(): void
    {
        $incident = Incident::query()->with('incidentCustomers')->findOrFail($this->editingIncidentId);

        $offeredBookingIds = collect($this->reportBookingOptions)->pluck('id');
        $tickedBookingIds = collect($this->reportBookingIds)->map(fn ($bookingId): int => (int) $bookingId);

        $customersToRemove = $incident->incidentCustomers->filter(
            fn (IncidentCustomer $incidentCustomer): bool => $incidentCustomer->booking_id !== null
                && $offeredBookingIds->contains($incidentCustomer->booking_id)
                && ! $tickedBookingIds->contains($incidentCustomer->booking_id)
        );

        $alreadyAffectedCustomerIds = $incident->incidentCustomers->pluck('customer_id');
        $bookingsToAdd = Booking::query()
            ->whereIn('id', $tickedBookingIds->intersect($offeredBookingIds)->all())
            ->get()
            ->unique('customer_id')
            ->reject(fn (Booking $booking): bool => $alreadyAffectedCustomerIds->contains($booking->customer_id));

        $customersAfterSave = $incident->incidentCustomers->count() - $customersToRemove->count() + $bookingsToAdd->count();

        if ($customersAfterSave < 1) {
            $this->addError('reportBookingIds', 'Un incident doit toucher au moins un client.');

            return;
        }

        if ($this->reportScope === IncidentScope::SingleCustomer->value && $customersAfterSave > 1) {
            $this->addError('reportBookingIds', 'Un incident « Un seul client » ne touche qu\'un client : décochez les autres.');

            return;
        }

        DB::transaction(function () use ($incident, $customersToRemove, $bookingsToAdd): void {
            $incident->update([
                'title' => trim($this->reportTitle),
                'incident_type_id' => $this->reportTypeId,
                'occurred_at' => $this->reportOccurredAt,
                'description' => $this->reportDescription !== '' ? $this->reportDescription : null,
                'scope' => $this->reportScope,
            ]);

            IncidentCustomer::query()->whereIn('id', $customersToRemove->pluck('id'))->delete();

            foreach ($bookingsToAdd as $booking) {
                $incident->incidentCustomers()->create([
                    'customer_id' => $booking->customer_id,
                    'booking_id' => $booking->id,
                    'follow_up_status' => IncidentFollowUpStatus::OngoingHandling,
                ]);
            }
        });

        unset($this->incidentRows, $this->viewedIncident, $this->viewedIncidentCustomerRows);
        $this->closeReportModal();
        session()->flash('status', 'Incident modifié.');
    }

    public function askToDeleteIncident(int $incidentId): void
    {
        $this->deletingIncidentId = $incidentId;
        $this->showDeleteIncidentModal = true;
    }

    public function closeDeleteIncidentModal(): void
    {
        $this->showDeleteIncidentModal = false;
        $this->deletingIncidentId = null;
    }

    /**
     * What the delete confirmation says is about to be lost.
     *
     * @return array{title: string, customersCount: int}|null
     */
    #[Computed]
    public function incidentToDelete(): ?array
    {
        $incident = $this->deletingIncidentId === null
            ? null
            : Incident::query()->withCount('incidentCustomers')->find($this->deletingIncidentId);

        return $incident === null ? null : ['title' => $incident->title, 'customersCount' => $incident->incident_customers_count];
    }

    public function confirmDeleteIncident(): void
    {
        $incidentId = $this->deletingIncidentId;
        $this->closeDeleteIncidentModal();

        if ($incidentId === null || ! $this->userMayManageIncidents()) {
            return;
        }

        $incident = Incident::query()->find($incidentId);

        if ($incident === null) {
            return;
        }

        $title = $incident->title;
        $incident->delete();

        unset($this->incidentRows);
        session()->flash('status', 'L\'incident « '.$title.' » a été supprimé.');
    }

    /* ---- follow-up of the affected customers ---- */

    public function openCustomersModal(int $incidentId): void
    {
        $this->viewedIncidentId = $incidentId;
        $this->selectedIncidentCustomerIds = [];
        $this->showContactFormat = false;
        $this->showAddCustomerForm = false;
        $this->addCustomerSearchQuery = '';
        unset($this->viewedIncident, $this->viewedIncidentCustomerRows);
        $this->showCustomersModal = true;
    }

    public function closeCustomersModal(): void
    {
        $this->showCustomersModal = false;
        $this->viewedIncidentId = null;
        $this->selectedIncidentCustomerIds = [];
        $this->showContactFormat = false;
        $this->showSmsModal = false;
        unset($this->viewedIncident, $this->viewedIncidentCustomerRows);
    }

    public function toggleAddCustomerForm(): void
    {
        $this->showAddCustomerForm = ! $this->showAddCustomerForm;
        $this->addCustomerSearchQuery = '';
        $this->resetValidation('addCustomerSearchQuery');
    }

    /**
     * Customers matching what is typed in "Ajouter un client" (name or phone number), looked up as the manager
     * types, without those already in the incident.
     *
     * @return list<array{id: int, fullName: string, phoneNumber: string, customerSinceLabel: string|null, bookingLabel: string}>
     */
    #[Computed]
    public function addCustomerSearchResults(): array
    {
        $searchTerm = trim($this->addCustomerSearchQuery);

        if ($this->viewedIncidentId === null || mb_strlen($searchTerm) < self::CUSTOMER_SEARCH_MINIMUM_LENGTH) {
            return [];
        }

        $escapedTerm = addcslashes($searchTerm, '%_\\');

        $matchingCustomers = Customer::query()
            ->whereNotIn('id', IncidentCustomer::query()->where('incident_id', $this->viewedIncidentId)->select('customer_id'))
            ->where(function (Builder $query) use ($escapedTerm): void {
                $query->where('prenom', 'like', "%{$escapedTerm}%")
                    ->orWhere('nom', 'like', "%{$escapedTerm}%")
                    ->orWhere('phone_number', 'like', "%{$escapedTerm}%");
            })
            ->orderBy('prenom')
            ->limit(self::CUSTOMER_SEARCH_RESULTS_LIMIT)
            ->get();

        $bookingsOnIncidentDepartByCustomerId = Booking::query()
            ->where('depart_id', Incident::query()->whereKey($this->viewedIncidentId)->value('depart_id'))
            ->whereIn('customer_id', $matchingCustomers->pluck('id'))
            ->with(['bus', 'seat.seat'])
            ->get()
            ->keyBy('customer_id');

        return $matchingCustomers
            ->map(function (Customer $customer) use ($bookingsOnIncidentDepartByCustomerId): array {
                $booking = $bookingsOnIncidentDepartByCustomerId->get($customer->id);

                return [
                    'id' => $customer->id,
                    'fullName' => normalize_passenger_display_name($customer->full_name),
                    'phoneNumber' => (string) $customer->phone_number,
                    'customerSinceLabel' => $customer->created_at?->format('m/Y'),
                    'bookingLabel' => $booking === null
                        ? 'Pas de réservation sur ce départ'
                        : 'Réservation sur ce départ : '.($booking->bus?->name ?? 'bus ?').($booking->seat_number ? ', siège '.$booking->seat_number : ''),
                ];
            })
            ->all();
    }

    /**
     * Adds the customer picked in the search results to the opened incident. When the customer holds a booking
     * on the incident's départ it is linked, so the seat and bus show in the list.
     */
    public function addCustomerToViewedIncident(int $customerId): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $incident = Incident::query()->find($this->viewedIncidentId);
        $customer = Customer::query()->find($customerId);

        if ($incident === null || $customer === null) {
            return;
        }

        if ($incident->incidentCustomers()->where('customer_id', $customer->id)->exists()) {
            $this->addError('addCustomerSearchQuery', $customer->full_name.' fait déjà partie de cet incident.');

            return;
        }

        if ($incident->scope === IncidentScope::SingleCustomer && $incident->incidentCustomers()->exists()) {
            $this->addError('addCustomerSearchQuery', 'Cet incident ne touche qu\'un seul client : changez sa portée en « Plusieurs clients » avant d\'en ajouter un autre.');

            return;
        }

        $bookingOnIncidentDepart = Booking::query()
            ->where('customer_id', $customer->id)
            ->where('depart_id', $incident->depart_id)
            ->orderByDesc('id')
            ->first();

        IncidentCustomer::query()->create([
            'incident_id' => $incident->id,
            'customer_id' => $customer->id,
            'booking_id' => $bookingOnIncidentDepart?->id,
        ]);

        $this->addCustomerSearchQuery = '';
        $this->showAddCustomerForm = false;
        unset($this->viewedIncidentCustomerRows, $this->incidentRows, $this->addCustomerSearchResults);
        session()->flash('status', $customer->full_name.' a été ajouté à l\'incident.');
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function viewedIncident(): ?array
    {
        if ($this->viewedIncidentId === null) {
            return null;
        }

        $incident = Incident::query()->with(['incidentType', 'depart.trajet', 'bus'])->find($this->viewedIncidentId);

        if ($incident === null) {
            return null;
        }

        return [
            'id' => $incident->id,
            'title' => $incident->title,
            'typeName' => $incident->incidentType->name,
            'departLabel' => $incident->depart?->identifier(with_trajet_prefix: true) ?? '—',
            'busName' => $incident->bus?->name,
            'occurredAtLabel' => $incident->occurred_at->format('d/m/Y H:i'),
            'occurredAtDateLabel' => $incident->occurred_at->format('d/m/Y'),
            'description' => $incident->description,
            'status' => $incident->status,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function viewedIncidentCustomerRows(): array
    {
        if ($this->viewedIncidentId === null) {
            return [];
        }

        return IncidentCustomer::query()
            ->where('incident_id', $this->viewedIncidentId)
            ->with(['customer', 'booking.bus', 'booking.seat.seat', 'booking.depart.trajet', 'incident', 'customerDiscounts'])
            ->orderBy('id')
            ->get()
            ->map(fn (IncidentCustomer $incidentCustomer): array => [
                'id' => $incidentCustomer->id,
                'fullName' => normalize_passenger_display_name((string) $incidentCustomer->customer?->full_name),
                'phoneNumber' => (string) $incidentCustomer->customer?->phone_number,
                'seatNumber' => $incidentCustomer->booking?->seat_number,
                'busName' => $incidentCustomer->booking?->bus?->name,
                'otherDepartLabel' => $incidentCustomer->booking !== null && $incidentCustomer->booking->depart_id !== $incidentCustomer->incident->depart_id
                    ? $incidentCustomer->booking->depart?->identifier(with_trajet_prefix: true)
                    : null,
                'discounts' => $incidentCustomer->customerDiscounts
                    ->whereNull('cancelled_at')
                    ->map(fn (CustomerDiscount $discount): array => [
                        'amount' => $discount->amount,
                        'isUsed' => $discount->used_at !== null,
                        'wasNotified' => $discount->notification_sent_at !== null,
                    ])
                    ->values()
                    ->all(),
                'followUpStatus' => $incidentCustomer->follow_up_status,
                'notes' => $incidentCustomer->notes,
                'compensationDecision' => $incidentCustomer->compensation_decision,
                'statusUpdatedAtLabel' => $incidentCustomer->status_updated_at?->format('d/m/Y H:i'),
            ])
            ->all();
    }

    public function openSmsModal(int $incidentCustomerId): void
    {
        $this->incidentCustomerOfViewedIncident($incidentCustomerId);

        $this->openSmsModalFor([$incidentCustomerId]);
    }

    /**
     * Compose one message for every customer ticked in the customers dialog.
     */
    public function openSmsModalForSelectedCustomers(): void
    {
        $selectedIncidentCustomerIds = $this->selectedCustomerIdsOfViewedIncident;

        if ($selectedIncidentCustomerIds === []) {
            return;
        }

        $this->openSmsModalFor($selectedIncidentCustomerIds);
    }

    /**
     * @param  array<int, int>  $incidentCustomerIds
     */
    private function openSmsModalFor(array $incidentCustomerIds): void
    {
        $this->smsIncidentCustomerIds = $incidentCustomerIds;
        $this->smsMessage = self::SMS_DEFAULT_MESSAGE;
        $this->resetValidation('smsMessage');
        unset($this->smsRecipients, $this->smsPreview);
        $this->showSmsModal = true;
    }

    public function closeSmsModal(): void
    {
        $this->showSmsModal = false;
        $this->smsIncidentCustomerIds = [];
        $this->smsMessage = '';
        unset($this->smsRecipients, $this->smsPreview);
    }

    /**
     * The customers of the opened incident the message goes to, in list order.
     *
     * @return array<int, array{id: int, fullName: string, phoneNumber: string}>
     */
    #[Computed]
    public function smsRecipients(): array
    {
        return collect($this->viewedIncidentCustomerRows)
            ->filter(fn (array $customerRow): bool => in_array($customerRow['id'], $this->smsIncidentCustomerIds, true))
            ->map(fn (array $customerRow): array => [
                'id' => $customerRow['id'],
                'fullName' => $customerRow['fullName'],
                'phoneNumber' => $customerRow['phoneNumber'],
            ])
            ->values()
            ->all();
    }

    /**
     * The message as the first recipient will receive it: every placeholder replaced.
     */
    #[Computed]
    public function smsPreview(): string
    {
        $firstRecipient = $this->smsRecipients[0] ?? null;

        return $firstRecipient === null ? '' : $this->smsMessageFor($firstRecipient['fullName']);
    }

    private function smsMessageFor(string $customerFullName): string
    {
        $incident = $this->viewedIncident;

        if ($incident === null) {
            return '';
        }

        return trim(strtr($this->smsMessage, [
            '{client}' => $customerFullName,
            '{depart}' => $incident['departLabel'],
            '{incident}' => $incident['title'],
            '{date}' => $incident['occurredAtDateLabel'],
        ]));
    }

    /**
     * One recipient: sent right away, so a failure is shown in the dialog. Several recipients: one queued job
     * per customer (the page must not wait for dozens of SMS), each one logged with its outcome in the outbound
     * SMS log. A customer without phone number is skipped and a number is never texted twice with the same text.
     */
    public function sendSmsToRecipients(NotificationService $notificationService): void
    {
        if (! $this->userMayManageIncidents()) {
            $this->closeSmsModal();

            return;
        }

        $this->validate(['smsMessage' => ['required', 'string', 'max:'.self::SMS_MAX_LENGTH]], attributes: ['smsMessage' => 'message']);

        $recipients = $this->smsRecipients;

        if ($recipients === []) {
            $this->closeSmsModal();

            return;
        }

        $messagesByPhoneNumber = collect($recipients)
            ->filter(fn (array $recipient): bool => trim($recipient['phoneNumber']) !== '')
            ->mapWithKeys(fn (array $recipient): array => [
                substr(trim($recipient['phoneNumber']), -9).'|'.$this->smsMessageFor($recipient['fullName']) => [
                    'phoneNumber' => $recipient['phoneNumber'],
                    'message' => $this->smsMessageFor($recipient['fullName']),
                ],
            ])
            ->filter(fn (array $messageToSend): bool => $messageToSend['message'] !== '')
            ->values();

        $skippedCustomersCount = count($recipients) - $messagesByPhoneNumber->count();

        if ($messagesByPhoneNumber->isEmpty()) {
            $this->addError('smsMessage', count($recipients) === 1
                ? 'Ce client n\'a pas de numéro de téléphone : impossible d\'envoyer le SMS.'
                : 'Aucun des clients choisis n\'a de numéro de téléphone.');

            return;
        }

        if (count($recipients) === 1) {
            $messageToSend = $messagesByPhoneNumber->first();

            if (! $notificationService->sendMessageToPhoneNumber($messageToSend['phoneNumber'], $messageToSend['message'])) {
                $this->addError('smsMessage', 'Le SMS n\'a pas pu être envoyé. Réessayez dans un instant.');

                return;
            }

            $recipientName = $recipients[0]['fullName'];
            $this->closeSmsModal();
            session()->flash('status', 'SMS envoyé à '.$recipientName.'.');

            return;
        }

        foreach ($messagesByPhoneNumber as $messageToSend) {
            SendIncidentCustomerSmsJob::dispatch($messageToSend['phoneNumber'], $messageToSend['message']);
        }

        $this->closeSmsModal();
        session()->flash('status', $messagesByPhoneNumber->count().' SMS en cours d\'envoi'
            .($skippedCustomersCount > 0 ? ' ('.$skippedCustomersCount.' client(s) ignoré(s) : sans numéro ou doublon).' : '.')
            .' Le résultat de chaque envoi est dans le journal d\'activité.');
    }

    /* ---- ticket discount ("réduction") granted to the ticked customers ---- */

    public function openDiscountModalForSelectedCustomers(): void
    {
        if (! $this->userMayManageIncidents() || ! $this->userMayManageCustomerDiscounts()) {
            return;
        }

        $selectedIncidentCustomerIds = $this->selectedCustomerIdsOfViewedIncident;

        if ($selectedIncidentCustomerIds === []) {
            return;
        }

        $this->resetDiscountForm();
        $this->discountIncidentCustomerIds = $selectedIncidentCustomerIds;
        $this->showDiscountModal = true;
    }

    public function closeDiscountModal(): void
    {
        $this->showDiscountModal = false;
        $this->resetDiscountForm();
    }

    private function resetDiscountForm(): void
    {
        $this->discountIncidentCustomerIds = [];
        $this->discountAmount = null;
        $this->discountReason = '';
        $this->notifyCustomersOfDiscount = false;
        $this->discountAmountRepeated = null;
        $this->isConfirmingDiscount = false;
        $this->resetValidation();
        unset($this->discountRecipients);
    }

    /**
     * Unticking the notification also forgets the repeated amount and the recap step.
     */
    public function updatedNotifyCustomersOfDiscount(): void
    {
        $this->discountAmountRepeated = null;
        $this->isConfirmingDiscount = false;
        $this->resetValidation('discountAmountRepeated');
    }

    /**
     * Any change to the amount or the reason sends the manager back to the form: what was repeated or confirmed
     * no longer matches what will be sent.
     */
    public function updatedDiscountAmount(): void
    {
        $this->isConfirmingDiscount = false;
    }

    public function updatedDiscountReason(): void
    {
        $this->isConfirmingDiscount = false;
    }

    public function updatedDiscountAmountRepeated(): void
    {
        $this->isConfirmingDiscount = false;
    }

    /**
     * The customers of the opened incident the discount goes to, in list order.
     *
     * @return array<int, array{id: int, fullName: string, phoneNumber: string, hasDiscountAlready: bool}>
     */
    #[Computed]
    public function discountRecipients(): array
    {
        return collect($this->viewedIncidentCustomerRows)
            ->filter(fn (array $customerRow): bool => in_array($customerRow['id'], $this->discountIncidentCustomerIds, true))
            ->map(fn (array $customerRow): array => [
                'id' => $customerRow['id'],
                'fullName' => $customerRow['fullName'],
                'phoneNumber' => $customerRow['phoneNumber'],
                'hasDiscountAlready' => $customerRow['discounts'] !== [],
            ])
            ->values()
            ->all();
    }

    /**
     * "Accorder" on the form. Without notification the discount is granted at once. With notification (which cannot
     * be taken back once the SMS is out) the amount must be typed twice and the manager still has to confirm a recap.
     */
    public function submitDiscountForm(): void
    {
        if (! $this->userMayManageIncidents() || ! $this->userMayManageCustomerDiscounts()) {
            return;
        }

        $this->validateDiscountForm();

        if ($this->notifyCustomersOfDiscount && ! $this->isConfirmingDiscount) {
            $this->isConfirmingDiscount = true;

            return;
        }

        $this->grantDiscountToRecipients();
    }

    public function backToDiscountForm(): void
    {
        $this->isConfirmingDiscount = false;
    }

    private function validateDiscountForm(): void
    {
        $this->validate([
            'discountAmount' => ['required', 'integer', 'min:1', 'max:'.CustomerDiscountList::MAXIMUM_DISCOUNT_AMOUNT],
            'discountReason' => ['required', 'string', 'max:255'],
            'discountAmountRepeated' => [$this->notifyCustomersOfDiscount ? 'required' : 'nullable', 'integer', 'same:discountAmount'],
        ], [
            'discountAmountRepeated.same' => 'Les deux montants ne sont pas identiques : vérifiez le montant avant d\'informer les clients.',
            'discountAmountRepeated.required' => 'Retapez le montant pour confirmer.',
        ], [
            'discountAmount' => 'montant',
            'discountReason' => 'motif',
            'discountAmountRepeated' => 'montant répété',
        ]);
    }

    private function grantDiscountToRecipients(): void
    {
        $incident = $this->viewedIncident;
        $recipientIncidentCustomers = IncidentCustomer::query()
            ->where('incident_id', $this->viewedIncidentId)
            ->whereIn('id', $this->discountIncidentCustomerIds)
            ->with(['customer', 'customerDiscounts'])
            ->get();

        if ($incident === null || $recipientIncidentCustomers->isEmpty()) {
            $this->closeDiscountModal();

            return;
        }

        $amount = (int) $this->discountAmount;
        $reason = trim($this->discountReason);
        $shouldNotify = $this->notifyCustomersOfDiscount;
        $notificationService = app(NotificationService::class);
        $grantedCount = 0;
        $alreadyHadDiscountCount = 0;
        $messagesToSend = [];

        DB::transaction(function () use ($recipientIncidentCustomers, $amount, $reason, $shouldNotify, $notificationService, &$grantedCount, &$alreadyHadDiscountCount, &$messagesToSend): void {
            foreach ($recipientIncidentCustomers as $incidentCustomer) {
                // One discount per customer and incident: granting twice would pay the compensation twice.
                if ($incidentCustomer->customerDiscounts->whereNull('cancelled_at')->isNotEmpty()) {
                    $alreadyHadDiscountCount++;

                    continue;
                }

                $hasPhoneNumber = trim((string) $incidentCustomer->customer?->phone_number) !== '';
                $discount = CustomerDiscount::query()->create([
                    'customer_id' => $incidentCustomer->customer_id,
                    'incident_customer_id' => $incidentCustomer->id,
                    'amount' => $amount,
                    'reason' => $reason,
                    'created_by_user_id' => auth()->id(),
                    'notification_sent_at' => $shouldNotify && $hasPhoneNumber ? now() : null,
                ]);

                $compensationNote = 'Réduction de '.number_format($amount, 0, ',', ' ').' F sur le prochain ticket';
                $incidentCustomer->update(['compensation_decision' => trim($incidentCustomer->compensation_decision.' '.$compensationNote)]);

                if ($shouldNotify && $hasPhoneNumber) {
                    $messagesToSend[] = [
                        'phoneNumber' => (string) $incidentCustomer->customer->phone_number,
                        'message' => $notificationService->discountGrantedMessage((string) $incidentCustomer->customer->prenom, $discount->amount, $reason),
                    ];
                }

                $grantedCount++;
            }
        });

        // Queued only once the discounts are saved, so nobody is told about a discount that does not exist.
        foreach ($messagesToSend as $messageToSend) {
            SendIncidentCustomerSmsJob::dispatch($messageToSend['phoneNumber'], $messageToSend['message']);
        }

        $this->closeDiscountModal();
        unset($this->viewedIncidentCustomerRows);

        $flashMessage = $grantedCount === 0
            ? 'Aucune réduction créée : les clients choisis en ont déjà une pour cet incident.'
            : 'Réduction de '.number_format($amount, 0, ',', ' ').' F accordée à '.$grantedCount.' client'.($grantedCount > 1 ? 's' : '').' pour leur prochain ticket'
                .($shouldNotify ? ' ('.count($messagesToSend).' SMS en cours d\'envoi).' : ' (clients non prévenus).');

        if ($alreadyHadDiscountCount > 0 && $grantedCount > 0) {
            $flashMessage .= ' '.$alreadyHadDiscountCount.' client'.($alreadyHadDiscountCount > 1 ? 's' : '').' en avai'.($alreadyHadDiscountCount > 1 ? 'ent' : 't').' déjà une et '.($alreadyHadDiscountCount > 1 ? 'ont' : 'a').' été ignoré'.($alreadyHadDiscountCount > 1 ? 's' : '').'.';
        }

        session()->flash($grantedCount === 0 ? 'error' : 'status', $flashMessage);
    }

    private function userMayManageCustomerDiscounts(): bool
    {
        if (PermissionName::ManageCustomerDiscounts->allowedForCurrentUser()) {
            return true;
        }

        session()->flash('error', PermissionName::ManageCustomerDiscounts->unauthorizedMessage());

        return false;
    }

    /**
     * Moves every ticked customer of the opened incident to the same follow-up state. Only the customers whose
     * state really changes are touched, so their "mis à jour le" date stays truthful.
     */
    public function setFollowUpStatusForSelectedCustomers(string $followUpStatus): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $newStatus = IncidentFollowUpStatus::tryFrom($followUpStatus);
        $selectedIncidentCustomerIds = $this->selectedCustomerIdsOfViewedIncident;

        if ($newStatus === null || $selectedIncidentCustomerIds === []) {
            return;
        }

        $updatedCustomersCount = IncidentCustomer::query()
            ->where('incident_id', $this->viewedIncidentId)
            ->whereIn('id', $selectedIncidentCustomerIds)
            ->where('follow_up_status', '!=', $newStatus)
            ->update(['follow_up_status' => $newStatus, 'status_updated_at' => now()]);

        unset($this->viewedIncidentCustomerRows, $this->incidentRows);
        session()->flash('status', $updatedCustomersCount.' client(s) passé(s) à « '.$newStatus->label().' ».');
    }

    /**
     * Takes the ticked customers out of the opened incident, with their follow-up (state, notes, compensation).
     * An incident always keeps at least one customer: delete the incident itself to remove everyone.
     */
    public function removeSelectedCustomers(): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $selectedIncidentCustomerIds = $this->selectedCustomerIdsOfViewedIncident;

        if ($selectedIncidentCustomerIds === []) {
            return;
        }

        $customersOfIncidentCount = count($this->viewedIncidentCustomerRows);

        if (count($selectedIncidentCustomerIds) >= $customersOfIncidentCount) {
            session()->flash('error', 'Un incident doit garder au moins un client : supprimez l\'incident pour tout retirer.');

            return;
        }

        IncidentCustomer::query()
            ->where('incident_id', $this->viewedIncidentId)
            ->whereIn('id', $selectedIncidentCustomerIds)
            ->delete();

        $this->selectedIncidentCustomerIds = [];
        $this->showContactFormat = false;
        unset($this->viewedIncidentCustomerRows, $this->selectedCustomerIdsOfViewedIncident, $this->selectedCustomerContactNumbers, $this->incidentRows);
        session()->flash('status', count($selectedIncidentCustomerIds).' client(s) retiré(s) de l\'incident.');
    }

    public function selectAllIncidentCustomers(): void
    {
        $this->selectedIncidentCustomerIds = collect($this->viewedIncidentCustomerRows)->pluck('id')->all();
    }

    public function clearSelectedIncidentCustomers(): void
    {
        $this->selectedIncidentCustomerIds = [];
    }

    public function toggleContactFormat(): void
    {
        $this->showContactFormat = ! $this->showContactFormat;
    }

    /**
     * Ticked customers that really belong to the opened incident, in list order.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function selectedCustomerIdsOfViewedIncident(): array
    {
        $ticked = collect($this->selectedIncidentCustomerIds)->map(fn ($incidentCustomerId): int => (int) $incidentCustomerId);

        return collect($this->viewedIncidentCustomerRows)
            ->pluck('id')
            ->filter(fn (int $incidentCustomerId): bool => $ticked->contains($incidentCustomerId))
            ->values()
            ->all();
    }

    /**
     * Phone numbers of the ticked customers in the same "Format de contact" as the bookings export.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function selectedCustomerContactNumbers(): array
    {
        $selectedIds = $this->selectedCustomerIdsOfViewedIncident;

        return app(ContactExportService::class)->normalizePhoneNumbers(
            collect($this->viewedIncidentCustomerRows)
                ->filter(fn (array $customerRow): bool => in_array($customerRow['id'], $selectedIds, true))
                ->pluck('phoneNumber')
        );
    }

    public function setFollowUpStatus(int $incidentCustomerId, string $followUpStatus): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $newStatus = IncidentFollowUpStatus::tryFrom($followUpStatus);
        if ($newStatus === null) {
            return;
        }

        $incidentCustomer = $this->incidentCustomerOfViewedIncident($incidentCustomerId);
        $incidentCustomer->follow_up_status = $newStatus;
        $incidentCustomer->status_updated_at = now();

        $incidentCustomer->save();

        unset($this->viewedIncidentCustomerRows, $this->incidentRows);
    }

    public function saveCustomerNotes(int $incidentCustomerId, string $notes): void
    {
        $this->saveCustomerText($incidentCustomerId, 'notes', $notes);
    }

    public function saveCompensationDecision(int $incidentCustomerId, string $compensationDecision): void
    {
        $this->saveCustomerText($incidentCustomerId, 'compensation_decision', $compensationDecision);
    }

    private function saveCustomerText(int $incidentCustomerId, string $column, string $text): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $incidentCustomer = $this->incidentCustomerOfViewedIncident($incidentCustomerId);
        $incidentCustomer->{$column} = trim($text) !== '' ? mb_substr(trim($text), 0, 2000) : null;
        $incidentCustomer->save();

        unset($this->viewedIncidentCustomerRows);
    }

    /**
     * Only customers of the incident currently opened can be edited, whatever id the browser sends.
     */
    private function incidentCustomerOfViewedIncident(int $incidentCustomerId): IncidentCustomer
    {
        return IncidentCustomer::query()
            ->where('incident_id', $this->viewedIncidentId)
            ->findOrFail($incidentCustomerId);
    }

    /* ---- incident types ---- */

    /**
     * @return array<int, array{id: int, name: string, incidentsCount: int}>
     */
    #[Computed]
    public function incidentTypeRows(): array
    {
        return IncidentType::query()
            ->withCount('incidents')
            ->orderBy('name')
            ->get()
            ->map(fn (IncidentType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'incidentsCount' => $type->incidents_count,
            ])
            ->all();
    }

    public function openTypesModal(): void
    {
        $this->editingTypeId = null;
        $this->typeName = '';
        $this->resetValidation();
        $this->showTypesModal = true;
    }

    public function closeTypesModal(): void
    {
        $this->showTypesModal = false;
        $this->editingTypeId = null;
        $this->typeName = '';
        $this->resetValidation();
    }

    public function editType(int $typeId): void
    {
        $this->editingTypeId = $typeId;
        $this->typeName = IncidentType::query()->findOrFail($typeId)->name;
        $this->resetValidation();
    }

    public function cancelTypeEdit(): void
    {
        $this->editingTypeId = null;
        $this->typeName = '';
        $this->resetValidation();
    }

    public function saveType(): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $validated = $this->validate([
            'typeName' => ['required', 'string', 'max:255', Rule::unique('incident_types', 'name')->ignore($this->editingTypeId)],
        ], attributes: ['typeName' => 'nom du type']);

        if ($this->editingTypeId === null) {
            IncidentType::create(['name' => trim($validated['typeName'])]);
        } else {
            IncidentType::query()->findOrFail($this->editingTypeId)->update(['name' => trim($validated['typeName'])]);
        }

        $this->editingTypeId = null;
        $this->typeName = '';
        unset($this->incidentTypeRows, $this->incidentTypeOptions, $this->incidentRows);
    }

    public function deleteType(int $typeId): void
    {
        if (! $this->userMayManageIncidents()) {
            return;
        }

        $incidentType = IncidentType::query()->withCount('incidents')->findOrFail($typeId);

        if ($incidentType->incidents_count > 0) {
            session()->flash('error', 'Le type « '.$incidentType->name.' » est utilisé par '.$incidentType->incidents_count.' incident(s) et ne peut pas être supprimé.');

            return;
        }

        $incidentType->delete();

        unset($this->incidentTypeRows, $this->incidentTypeOptions);
    }

    private function userMayManageIncidents(): bool
    {
        if (PermissionName::ManageIncidents->allowedForCurrentUser()) {
            return true;
        }

        session()->flash('error', PermissionName::ManageIncidents->unauthorizedMessage());

        return false;
    }

    public function render(): View
    {
        return view('livewire.back-office.incident-list')->title('Incidents — Back Office');
    }
}
