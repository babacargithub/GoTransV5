<?php

namespace App\Livewire\BackOffice;

use App\Enums\IncidentFollowUpStatus;
use App\Enums\IncidentScope;
use App\Enums\IncidentStatus;
use App\Enums\PermissionName;
use App\Http\Controllers\BookingController;
use App\Http\Resources\BookingResource;
use App\Livewire\BackOffice\Concerns\ManagesBookingActions;
use App\Manager\TicketManager;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Incident;
use App\Models\IncidentCustomer;
use App\Models\TicketPayment;
use App\Services\FreeTicketService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Back office passengers page for a single bus.
 *
 * Replaces the plain Blade page + POST-form mutations: every row action
 * (encaisser un paiement, relancer via Wave/OM, annuler) now runs through
 * Livewire so the table refreshes in place without a full reload. The legacy
 * JSON API keeps hitting BusController@bookings untouched.
 *
 * Annuler / transférer / modifier / rembourser live in the shared
 * {@see ManagesBookingActions} trait (also used by the header customer search);
 * only the bus-scoped bits (payment collection + reminders) stay here.
 */
#[Layout('components.layouts.back-office')]
class BusBookings extends Component
{
    use ManagesBookingActions;
    use WithFileUploads;

    public const PAYMENT_METHOD_CASH = 'cash';

    public const PAYMENT_METHOD_WAVE = 'wave';

    public const PAYMENT_METHOD_ORANGE_MONEY = 'om';

    public Bus $bus;

    /**
     * Bookings ticked in the table, to report an incident for their customers.
     *
     * @var array<int, int|string>
     */
    public array $selectedBookingIds = [];

    public bool $showAddToIncidentModal = false;

    public ?int $incidentToAddToId = null;

    public bool $showPaymentMethodModal = false;

    public ?int $paymentBookingId = null;

    public string $paymentMethodChoice = self::PAYMENT_METHOD_CASH;

    public string $providerTransactionId = '';

    public string $proofNote = '';

    /**
     * @var array<int, TemporaryUploadedFile>
     */
    public array $proofScreenshots = [];

    public string $freeTicketReason = '';

    public bool $isSellingAtDiscountedPrice = false;

    public ?int $discountedTicketPrice = null;

    public string $discountReason = '';

    public function mount(Bus $bus): void
    {
        $this->bus = $bus;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function bookingRows(): array
    {
        // Loaded on a relation-less copy: relations set on the public $this->bus would be
        // re-hydrated (re-queried) on every Livewire update request.
        $busWithSchedules = $this->bus->withoutRelations()
            ->setRelation('heuresDeparts', $this->bus->heuresDeparts()->get());

        $orderedBookings = $this->bus->bookings()
            ->with([
                'customer.tags',
                'seat.seat',
                'ticket.discountRecord',
                'point_dep',
                'destination',
                'depart.trajet',
                'depart.heuresDeparts',
            ])
            ->get()
            ->each(fn (Booking $booking) => $booking->setRelation('bus', $busWithSchedules))
            ->sortBy(fn (Booking $booking): array => $this->bookingSortKey($booking))
            ->values();

        $customerTagsByBookingId = $orderedBookings->mapWithKeys(
            fn (Booking $booking): array => [$booking->id => $booking->customer->tagBadges()]
        );

        $agentNotesByBookingId = $orderedBookings->mapWithKeys(fn (Booking $booking): array => [$booking->id => $booking->agent_note]);

        $unresolvedIncidentsByCustomerId = $this->unresolvedIncidentsByCustomerId($orderedBookings->pluck('customer_id')->unique()->all());
        $customerIdByBookingId = $orderedBookings->pluck('customer_id', 'id');

        return collect(BookingResource::collection($orderedBookings)->resolve(request()))
            ->map(function (array $bookingRow) use ($customerTagsByBookingId, $agentNotesByBookingId, $unresolvedIncidentsByCustomerId, $customerIdByBookingId): array {
                $bookingRow['client']['fullName'] = normalize_passenger_display_name($bookingRow['client']['fullName']);
                $bookingRow['client']['tags'] = $customerTagsByBookingId[$bookingRow['id']] ?? [];
                $bookingRow['agentNote'] = $agentNotesByBookingId[$bookingRow['id']] ?? null;
                $bookingRow['unresolvedIncidents'] = $unresolvedIncidentsByCustomerId[$customerIdByBookingId[$bookingRow['id']] ?? 0] ?? [];

                return $bookingRow;
            })
            ->all();
    }

    /**
     * Every incident (on any départ) whose follow-up with the customer is not "Résolu" yet, per customer id, so
     * the passengers list warns every agent who can open it before they meet that customer.
     *
     * @param  array<int, int>  $customerIds
     * @return array<int, array<int, array{title: string, typeName: string, dateLabel: string, stateLabel: string, stateIcon: string, isOngoing: bool, stateColor: string}>>
     */
    private function unresolvedIncidentsByCustomerId(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        return IncidentCustomer::query()
            ->whereIn('customer_id', $customerIds)
            ->where('follow_up_status', '!=', IncidentFollowUpStatus::Resolved)
            ->with('incident.incidentType')
            ->get()
            ->sortByDesc(fn (IncidentCustomer $incidentCustomer) => $incidentCustomer->incident->occurred_at)
            ->groupBy('customer_id')
            ->map(fn ($incidentCustomers): array => $incidentCustomers->map(fn (IncidentCustomer $incidentCustomer): array => [
                'title' => $incidentCustomer->incident->title,
                'typeName' => $incidentCustomer->incident->incidentType->name,
                'dateLabel' => $incidentCustomer->incident->occurred_at->format('d/m/Y'),
                'stateLabel' => $incidentCustomer->follow_up_status->label(),
                'stateIcon' => $incidentCustomer->follow_up_status->icon(),
                'isOngoing' => $incidentCustomer->follow_up_status === IncidentFollowUpStatus::OngoingHandling,
                'stateColor' => $incidentCustomer->follow_up_status->badgeColor(),
            ])->values()->all())
            ->all();
    }

    /**
     * Sort key placing every unpaid booking first (newest on top), then the paid
     * bookings ordered by ascending seat number.
     *
     * @return array{0: int, 1: int}
     */
    private function bookingSortKey(Booking $booking): array
    {
        if (! $booking->has_ticket) {
            return [0, -$booking->id];
        }

        return [1, $booking->seat_number ?? PHP_INT_MAX];
    }

    public function selectAllBookings(): void
    {
        $this->selectedBookingIds = collect($this->bookingRows)->pluck('id')->all();
    }

    public function clearSelectedBookings(): void
    {
        $this->selectedBookingIds = [];
    }

    /**
     * "Rapporter un incident": opens the Incidents page with the ticked bookings (of this bus only) already chosen
     * as the affected customers.
     */
    public function reportIncidentForSelectedBookings(): mixed
    {
        if (! PermissionName::ManageIncidents->allowedForCurrentUser()) {
            $this->flashErrorMessage = PermissionName::ManageIncidents->unauthorizedMessage();

            return null;
        }

        $selectedBookingIds = $this->bus->bookings()
            ->whereIn('id', array_map('intval', $this->selectedBookingIds))
            ->pluck('id');

        if ($selectedBookingIds->isEmpty()) {
            $this->flashErrorMessage = 'Sélectionnez au moins une réservation.';

            return null;
        }

        return $this->redirectRoute('back-office.incidents.index', [
            'depart' => $this->bus->depart_id,
            'bus' => $this->bus->id,
            'bookings' => $selectedBookingIds->implode(','),
        ], navigate: true);
    }

    public function openAddToIncidentModal(): void
    {
        if (! PermissionName::ManageIncidents->allowedForCurrentUser()) {
            $this->flashErrorMessage = PermissionName::ManageIncidents->unauthorizedMessage();

            return;
        }

        if ($this->selectedBookingIdsOfThisBus() === []) {
            $this->flashErrorMessage = 'Sélectionnez au moins une réservation.';

            return;
        }

        $this->incidentToAddToId = null;
        $this->resetValidation('incidentToAddToId');
        $this->showAddToIncidentModal = true;
    }

    public function closeAddToIncidentModal(): void
    {
        $this->showAddToIncidentModal = false;
        $this->incidentToAddToId = null;
    }

    /**
     * Incidents still open that the ticked passengers can be added to, newest first. The incident may be about
     * another bus or départ: the customer is what links it to this list.
     *
     * @return array<int, array{id: int, label: string}>
     */
    #[Computed]
    public function openIncidentOptions(): array
    {
        return Incident::query()
            ->where('status', IncidentStatus::Open)
            ->with(['incidentType', 'depart.trajet'])
            ->orderByDesc('occurred_at')
            ->limit(50)
            ->get()
            ->map(fn (Incident $incident): array => [
                'id' => $incident->id,
                'label' => $incident->occurred_at->format('d/m/Y').' · '.$incident->incidentType->name.' · '.$incident->title
                    .' ('.($incident->depart?->identifier(with_trajet_prefix: true) ?? '—').')',
            ])
            ->all();
    }

    /**
     * Adds the customers of the ticked bookings to an existing incident, as "En cours de traitement". Customers
     * already in the incident are left as they are (their follow-up is kept).
     */
    public function addSelectedBookingsToIncident(): void
    {
        if (! PermissionName::ManageIncidents->allowedForCurrentUser()) {
            $this->flashErrorMessage = PermissionName::ManageIncidents->unauthorizedMessage();
            $this->closeAddToIncidentModal();

            return;
        }

        $this->validate(['incidentToAddToId' => ['required', 'integer', 'exists:incidents,id']], attributes: ['incidentToAddToId' => 'incident']);

        $incident = Incident::query()->withCount('incidentCustomers')->findOrFail($this->incidentToAddToId);
        $alreadyAffectedCustomerIds = $incident->incidentCustomers()->pluck('customer_id');

        $bookingsToAdd = $this->bus->bookings()
            ->whereIn('id', $this->selectedBookingIdsOfThisBus())
            ->get()
            ->unique('customer_id')
            ->reject(fn (Booking $booking): bool => $alreadyAffectedCustomerIds->contains($booking->customer_id));

        if ($bookingsToAdd->isEmpty()) {
            $this->addError('incidentToAddToId', 'Ces clients sont déjà dans cet incident.');

            return;
        }

        if ($incident->scope === IncidentScope::SingleCustomer && $incident->incident_customers_count + $bookingsToAdd->count() > 1) {
            $this->addError('incidentToAddToId', 'Cet incident ne touche qu\'un seul client : changez sa portée sur la page Incidents pour y ajouter d\'autres clients.');

            return;
        }

        DB::transaction(function () use ($incident, $bookingsToAdd): void {
            foreach ($bookingsToAdd as $booking) {
                $incident->incidentCustomers()->create([
                    'customer_id' => $booking->customer_id,
                    'booking_id' => $booking->id,
                    'follow_up_status' => IncidentFollowUpStatus::OngoingHandling,
                ]);
            }
        });

        $this->flashStatusMessage = $bookingsToAdd->count().' client(s) ajouté(s) à l\'incident « '.$incident->title.' ».';
        $this->selectedBookingIds = [];
        $this->closeAddToIncidentModal();
        unset($this->bookingRows);
    }

    /**
     * @return array<int, int>
     */
    private function selectedBookingIdsOfThisBus(): array
    {
        return $this->bus->bookings()
            ->whereIn('id', array_map('intval', $this->selectedBookingIds))
            ->pluck('id')
            ->all();
    }

    public function departLabel(): string
    {
        return $this->bus->depart->identifier(with_trajet_prefix: true);
    }

    /* ---- payment collection + reminders (bus-scoped, not shared) ---- */

    /**
     * "Payer": opens the dialog asking how the customer actually paid.
     */
    public function askToConfirmTicketPayment(int $bookingId): void
    {
        $this->resetFlashMessages();
        $this->resetValidation();
        $this->paymentBookingId = $bookingId;
        $this->paymentMethodChoice = self::PAYMENT_METHOD_CASH;
        $this->providerTransactionId = '';
        $this->proofNote = '';
        $this->proofScreenshots = [];
        $this->freeTicketReason = '';
        $this->isSellingAtDiscountedPrice = false;
        $this->discountedTicketPrice = null;
        $this->discountReason = '';
        $this->showPaymentMethodModal = true;
    }

    public function closePaymentMethodModal(): void
    {
        $this->showPaymentMethodModal = false;
        $this->paymentBookingId = null;
        $this->proofScreenshots = [];
        $this->resetValidation();
    }

    /**
     * Settle the booking manually. "Wave / OM non traité" means the customer really paid
     * but the provider callback never handled it: the legacy saveTicketPayment credits
     * the matching caisse, and we additionally keep the provider transaction id and the
     * proofs (screenshots / raw text) on a TicketPayment linked to the ticket.
     */
    public function submitTicketPayment(): void
    {
        $this->resetFlashMessages();

        if ($this->paymentMethodChoice === FreeTicketService::PAYMENT_METHOD) {
            $this->offerFreeTicket();

            return;
        }

        $isProviderPayment = in_array($this->paymentMethodChoice, [self::PAYMENT_METHOD_WAVE, self::PAYMENT_METHOD_ORANGE_MONEY], true);

        $this->validate([
            'paymentMethodChoice' => ['required', 'in:'.implode(',', [self::PAYMENT_METHOD_CASH, self::PAYMENT_METHOD_WAVE, self::PAYMENT_METHOD_ORANGE_MONEY])],
            'providerTransactionId' => [$isProviderPayment ? 'required' : 'nullable', 'string', 'max:100', 'unique:ticket_payments,provider_transaction_id'],
            'proofNote' => ['nullable', 'string', 'max:2000'],
            'proofScreenshots' => ['array', 'max:5'],
            'proofScreenshots.*' => ['image', 'max:5120'],
            'discountedTicketPrice' => [$this->isSellingAtDiscountedPrice ? 'required' : 'nullable', 'integer', 'min:1'],
            'discountReason' => [$this->isSellingAtDiscountedPrice ? 'required' : 'nullable', 'string', 'max:255'],
        ], attributes: [
            'discountedTicketPrice' => 'prix réduit',
            'discountReason' => 'motif',
            'providerTransactionId' => 'ID de transaction',
            'proofNote' => 'texte de preuve',
            'proofScreenshots.*' => 'capture d\'écran',
        ]);

        $booking = $this->resolveBookingForActionOrFail($this->paymentBookingId);
        $customerFullName = normalize_passenger_display_name($booking->customer->full_name);

        $storedProofPaths = $isProviderPayment
            ? array_map(fn ($screenshot): string => $screenshot->store('payment-proofs', 'local'), $this->proofScreenshots)
            : [];

        if ($this->isSellingAtDiscountedPrice && ! $this->ensurePermittedOrFlash(PermissionName::SellDiscountedTicket)) {
            return;
        }

        request()->merge([
            'payment_method' => $this->paymentMethodChoice,
            'discounted_ticket_price' => $this->isSellingAtDiscountedPrice ? $this->discountedTicketPrice : null,
            'discount_reason' => $this->isSellingAtDiscountedPrice ? $this->discountReason : null,
        ]);
        $legacyResponse = app(BookingController::class)->saveTicketPayment($booking, request());

        if ($legacyResponse->getStatusCode() !== 200) {
            Storage::disk('local')->delete($storedProofPaths);
            $this->flashErrorMessage = data_get($legacyResponse->getData(true), 'message', "Le paiement n'a pas pu être encaissé.");
            $this->closePaymentMethodModal();

            return;
        }

        $ticket = $booking->fresh()->ticket;

        DB::transaction(function () use ($ticket, $isProviderPayment, $storedProofPaths): void {
            TicketPayment::create([
                'ticket_id' => $ticket->id,
                'payement_method' => $this->paymentMethodChoice,
                'status' => TicketPayment::STATUS_SUCCESS,
                'montant' => (int) $ticket->price,
                'is_for_multiple_booking' => false,
                'provider_transaction_id' => $isProviderPayment ? trim($this->providerTransactionId) : null,
                'proofs' => $storedProofPaths === [] ? null : $storedProofPaths,
                'proof_note' => $isProviderPayment && trim($this->proofNote) !== '' ? trim($this->proofNote) : null,
                'recorded_by_user_id' => auth()->id(),
            ]);
        });

        $this->flashStatusMessage = 'Paiement encaissé pour '.$customerFullName.'.';
        $this->closePaymentMethodModal();
        unset($this->bookingRows);
    }

    private function resolveBookingForActionOrFail(?int $bookingId): Booking
    {
        return $this->resolveBookingForAction((int) $bookingId);
    }

    /**
     * The price shown next to the discount field: what this booking costs with the chosen payment method.
     */
    #[Computed]
    public function standardTicketPriceForPayment(): ?int
    {
        if ($this->paymentBookingId === null) {
            return null;
        }

        $paymentMethod = in_array($this->paymentMethodChoice, [self::PAYMENT_METHOD_WAVE, self::PAYMENT_METHOD_ORANGE_MONEY], true)
            ? $this->paymentMethodChoice
            : self::PAYMENT_METHOD_CASH;

        return (int) app(TicketManager::class)->calculateTicketPriceForBooking(
            $this->resolveBookingForActionOrFail($this->paymentBookingId),
            $paymentMethod,
        );
    }

    /**
     * What the customer's saved discounts take off the price shown in the payment dialog (0 when they have none).
     */
    #[Computed]
    public function customerDiscountDeductionForPayment(): int
    {
        if ($this->paymentBookingId === null) {
            return 0;
        }

        $booking = $this->resolveBookingForActionOrFail($this->paymentBookingId);
        $paymentMethod = in_array($this->paymentMethodChoice, [self::PAYMENT_METHOD_WAVE, self::PAYMENT_METHOD_ORANGE_MONEY], true)
            ? $this->paymentMethodChoice
            : self::PAYMENT_METHOD_CASH;

        return (int) app(TicketManager::class)->calculateTicketPriceForBooking($booking, $paymentMethod, withCustomerDiscounts: false)
            - (int) app(TicketManager::class)->calculateTicketPriceForBooking($booking, $paymentMethod);
    }

    /* ---- free tickets ---- */

    #[Computed]
    public function freeTicketStock(): int
    {
        return app(FreeTicketService::class)->remainingStockOf(auth()->user());
    }

    /**
     * "Offrir le billet": one of the choices of the payment dialog, spending one of the agent's free tickets.
     */
    private function offerFreeTicket(): void
    {
        if (! $this->ensurePermittedOrFlash(PermissionName::OfferFreeTicket)) {
            return;
        }

        $this->validate(
            ['freeTicketReason' => ['required', 'string', 'max:255']],
            attributes: ['freeTicketReason' => 'motif'],
        );

        $booking = $this->resolveBookingForActionOrFail($this->paymentBookingId);

        try {
            app(FreeTicketService::class)->offer($booking, auth()->user(), trim($this->freeTicketReason));
            $this->flashStatusMessage = 'Billet gratuit offert à '.normalize_passenger_display_name($booking->customer->full_name).'.';
        } catch (DomainException $exception) {
            $this->flashErrorMessage = $exception->getMessage();
        }

        $this->closePaymentMethodModal();
        unset($this->bookingRows, $this->freeTicketStock);
    }

    public function sendWavePaymentReminder(int $bookingId): void
    {
        $this->sendPaymentReminder($bookingId, 'wave');
    }

    public function sendOrangeMoneyPaymentReminder(int $bookingId): void
    {
        $this->sendPaymentReminder($bookingId, 'om');
    }

    protected function resolveBookingForAction(int $bookingId): Booking
    {
        return $this->bus->bookings()->findOrFail($bookingId);
    }

    protected function refreshBookingRows(): void
    {
        unset($this->bookingRows);
    }

    public function render(): View
    {
        return view('livewire.back-office.bus-bookings')
            ->title($this->bus->name.' — Réservations');
    }

    private function sendPaymentReminder(int $bookingId, string $paymentMethod): void
    {
        $this->resetFlashMessages();

        $booking = $this->resolveBookingForAction($bookingId);

        try {
            app(BookingController::class)->triggerPaymentRequestForPaymentMethod($booking, $paymentMethod, request());
            $this->flashStatusMessage = 'Relance de paiement '.strtoupper($paymentMethod).' envoyée à '.normalize_passenger_display_name($booking->customer->full_name).'.';
        } catch (\Throwable $exception) {
            $this->flashErrorMessage = $exception->getMessage();
        }
    }
}
