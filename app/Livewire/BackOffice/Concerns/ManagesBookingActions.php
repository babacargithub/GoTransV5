<?php

namespace App\Livewire\BackOffice\Concerns;

use App\Enums\PermissionName;
use App\Http\Controllers\BookingController;
use App\Manager\BookingManager;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Depart;
use App\Models\Destination;
use App\Models\PointDep;
use App\Models\TicketPayment;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Shared booking row-actions for any back-office Livewire page that lists
 * bookings (the bus passengers page and the header customer-search result
 * dialog).
 *
 * It owns the "annuler / rembourser" confirmation modal, the "transférer"
 * modal and the "modifier" modal, and runs each mutation through an untouched
 * BookingController method. The host component provides:
 *  - resolveBookingForAction(): resolve + authorise a booking id for a row action
 *  - refreshBookingRows(): invalidate the host's own booking listing
 * and may override hostConfirmationModalCopy() / handleHostConfirmationAction()
 * to add its own confirmation actions (e.g. encaisser un paiement).
 */
trait ManagesBookingActions
{
    public ?string $flashStatusMessage = null;

    public ?string $flashErrorMessage = null;

    public bool $showConfirmationModal = false;

    public ?int $pendingBookingId = null;

    public ?string $pendingActionName = null;

    public bool $showTransferModal = false;

    public ?int $transferBookingId = null;

    public ?string $transferErrorMessage = null;

    public bool $showPaymentDetailsModal = false;

    public ?int $paymentDetailsBookingId = null;

    public bool $showEditModal = false;

    public ?int $editBookingId = null;

    public ?int $editPointDepId = null;

    public ?int $editDestinationId = null;

    public bool $showNoteModal = false;

    public ?int $noteBookingId = null;

    public ?string $bookingNoteText = null;

    /**
     * Resolve the booking for a row action, scoped/authorised to what the host
     * page is allowed to touch (a bus's bookings, a customer's bookings, …).
     * Throws ModelNotFoundException when the id is not in scope.
     */
    abstract protected function resolveBookingForAction(int $bookingId): Booking;

    /**
     * Same as resolveBookingForAction(), but a booking that is not in scope
     * yields a flash error instead of an unhandled 404.
     */
    private function resolveBookingForActionOrFlash(int $bookingId): ?Booking
    {
        try {
            return $this->resolveBookingForAction($bookingId);
        } catch (ModelNotFoundException) {
            $this->flashErrorMessage = 'Cette réservation est introuvable.';

            return null;
        }
    }

    /**
     * Invalidate the host component's own booking listing after a mutation.
     */
    abstract protected function refreshBookingRows(): void;

    protected function resetFlashMessages(): void
    {
        $this->flashStatusMessage = null;
        $this->flashErrorMessage = null;
    }

    /**
     * Guard a permission-gated row action. Returns false (and flashes an error)
     * when the current user lacks the permission; a `full-access` holder always
     * passes.
     */
    private function ensurePermittedOrFlash(PermissionName $requiredPermission): bool
    {
        if ($requiredPermission->allowedForCurrentUser()) {
            return true;
        }

        $this->flashErrorMessage = $requiredPermission->unauthorizedMessage();

        return false;
    }

    /* ================= détails du paiement ================= */

    public function openPaymentDetails(int $bookingId): void
    {
        $this->resetFlashMessages();

        if ($this->resolveBookingForActionOrFlash($bookingId) === null) {
            return;
        }

        $this->paymentDetailsBookingId = $bookingId;
        $this->showPaymentDetailsModal = true;
    }

    public function closePaymentDetails(): void
    {
        $this->showPaymentDetailsModal = false;
        $this->paymentDetailsBookingId = null;
    }

    /**
     * Full payment picture of the booking: the ticket, plus every TicketPayment linked to
     * it (manual settlement: provider transaction id, screenshots, raw text) or to its
     * booking group (online Wave / OM payment).
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function paymentDetails(): ?array
    {
        if ($this->paymentDetailsBookingId === null) {
            return null;
        }

        $booking = $this->resolveBookingForAction($this->paymentDetailsBookingId)->load('ticket');
        $ticket = $booking->ticket;

        if ($ticket === null) {
            return ['hasTicket' => false];
        }

        $ticketPayments = TicketPayment::query()
            ->where(function ($query) use ($ticket, $booking) {
                $query->where('ticket_id', $ticket->id);

                if ($booking->group_id !== null) {
                    $query->orWhere('group_id', $booking->group_id);
                }
            })
            ->with('recordedBy')
            ->orderBy('id')
            ->get();

        return [
            'hasTicket' => true,
            'ticketNumber' => $ticket->number,
            'ticketPrice' => (int) $ticket->price,
            'ticketPaymentMethod' => $ticket->payment_method,
            'soldBy' => $ticket->soldBy,
            'soldAt' => $ticket->soldAt ?? $ticket->created_at,
            'ticketComment' => $ticket->comment,
            'payments' => $ticketPayments->map(fn (TicketPayment $ticketPayment): array => [
                'id' => $ticketPayment->id,
                'method' => $ticketPayment->payement_method,
                'status' => $ticketPayment->status,
                'amount' => (int) $ticketPayment->montant,
                'phoneNumber' => $ticketPayment->phone_number,
                'providerTransactionId' => $ticketPayment->provider_transaction_id,
                'proofNote' => $ticketPayment->proof_note,
                'recordedBy' => $ticketPayment->recordedBy?->username,
                'isManual' => $ticketPayment->recorded_by_user_id !== null,
                'createdAt' => $ticketPayment->created_at,
                'proofUrls' => collect($ticketPayment->proofs ?? [])
                    ->keys()
                    ->map(fn (int $proofIndex): string => route('back-office.payment-proofs.show', [$ticketPayment, $proofIndex]))
                    ->all(),
            ])->all(),
        ];
    }

    /* ================= annuler / rembourser ================= */

    public function askToConfirmBookingCancellation(int $bookingId): void
    {
        $this->openConfirmationModal($bookingId, 'cancel-booking');
    }

    public function askToConfirmBookingRestoration(int $bookingId): void
    {
        $this->openConfirmationModal($bookingId, 'restore-booking');
    }

    public function askToConfirmRefund(int $bookingId): void
    {
        $this->openConfirmationModal($bookingId, 'refund-booking');
    }

    protected function openConfirmationModal(int $bookingId, string $actionName): void
    {
        $this->resetFlashMessages();
        $this->pendingBookingId = $bookingId;
        $this->pendingActionName = $actionName;
        $this->showConfirmationModal = true;
    }

    protected function closeConfirmationModal(): void
    {
        $this->showConfirmationModal = false;
        $this->pendingBookingId = null;
        $this->pendingActionName = null;
    }

    /**
     * @return array{heading: string, body: string, confirmLabel: string, confirmVariant: string}
     */
    #[Computed]
    public function confirmationModalCopy(): array
    {
        return match ($this->pendingActionName) {
            'cancel-booking' => [
                'heading' => 'Annuler la réservation',
                'body' => 'La réservation sera annulée et le siège éventuellement attribué sera libéré. Cette action est irréversible.',
                'confirmLabel' => 'Annuler la réservation',
                'confirmVariant' => 'danger',
            ],
            'restore-booking' => [
                'heading' => 'Remettre la réservation',
                'body' => "La réservation annulée sera remise : un siège libre lui sera attribué. Elle n'est remise que si le départ n'est ni fermé ni gelé et que le bus est ouvert avec assez de places.",
                'confirmLabel' => 'Remettre la réservation',
                'confirmVariant' => 'primary',
            ],
            'refund-booking' => [
                'heading' => 'Rembourser la réservation',
                'body' => 'Le paiement sera remboursé au numéro qui a payé et la réservation sera annulée. Cette action est irréversible.',
                'confirmLabel' => 'Rembourser',
                'confirmVariant' => 'danger',
            ],
            default => $this->hostConfirmationModalCopy($this->pendingActionName),
        };
    }

    /**
     * Copy for host-specific confirmation actions. Override in the host and fall
     * back to {@see neutralConfirmationModalCopy()} for actions it does not know.
     *
     * @return array{heading: string, body: string, confirmLabel: string, confirmVariant: string}
     */
    protected function hostConfirmationModalCopy(?string $actionName): array
    {
        return $this->neutralConfirmationModalCopy();
    }

    /**
     * @return array{heading: string, body: string, confirmLabel: string, confirmVariant: string}
     */
    protected function neutralConfirmationModalCopy(): array
    {
        return [
            'heading' => '',
            'body' => '',
            'confirmLabel' => 'Confirmer',
            'confirmVariant' => 'primary',
        ];
    }

    public function confirmPendingAction(): void
    {
        $bookingId = $this->pendingBookingId;
        $actionName = $this->pendingActionName;

        $this->closeConfirmationModal();

        if ($bookingId === null) {
            return;
        }

        match ($actionName) {
            'cancel-booking' => $this->cancelBooking($bookingId),
            'refund-booking' => $this->refundBooking($bookingId),
            'restore-booking' => $this->restoreBooking($bookingId),
            default => $this->handleHostConfirmationAction($actionName, $bookingId),
        };
    }

    /**
     * Handle host-specific confirmation actions. Override in the host.
     */
    protected function handleHostConfirmationAction(?string $actionName, int $bookingId): void
    {
        //
    }

    protected function cancelBooking(int $bookingId): void
    {
        $this->resetFlashMessages();

        $booking = $this->resolveBookingForActionOrFlash($bookingId);

        if ($booking === null) {
            return;
        }

        $requiredPermission = $booking->hasTicket()
            ? PermissionName::CancelPaidBooking
            : PermissionName::CancelUnpaidBooking;

        if (! $this->ensurePermittedOrFlash($requiredPermission)) {
            return;
        }

        $customerFullName = normalize_passenger_display_name($booking->customer->full_name);

        try {
            app(BookingController::class)->cancelBooking($booking);
            $this->flashStatusMessage = 'Réservation de '.$customerFullName.' annulée.';
        } catch (\Throwable $exception) {
            $this->flashErrorMessage = $exception->getMessage();
        }

        $this->refreshBookingRows();
    }

    /**
     * Resolve a cancelled (soft-deleted) booking for {@see restoreBooking()}. Hosts that list cancelled
     * bookings override this to include trashed rows within their own scope.
     */
    protected function resolveCancelledBookingForRestore(int $bookingId): Booking
    {
        return $this->resolveBookingForAction($bookingId);
    }

    protected function restoreBooking(int $bookingId): void
    {
        $this->resetFlashMessages();

        try {
            $cancelledBooking = $this->resolveCancelledBookingForRestore($bookingId);
        } catch (ModelNotFoundException) {
            $this->flashErrorMessage = 'Cette réservation est introuvable.';

            return;
        }

        $requiredPermission = $cancelledBooking->hasTicket()
            ? PermissionName::CancelPaidBooking
            : PermissionName::CancelUnpaidBooking;

        if (! $this->ensurePermittedOrFlash($requiredPermission)) {
            return;
        }

        $customerFullName = normalize_passenger_display_name($cancelledBooking->customer->full_name);

        try {
            app(BookingManager::class)->restoreCancelledBooking($cancelledBooking);
            $this->flashStatusMessage = 'Réservation de '.$customerFullName.' remise.';
        } catch (\Throwable $exception) {
            $this->flashErrorMessage = $exception->getMessage();
        }

        $this->refreshBookingRows();
    }

    protected function refundBooking(int $bookingId): void
    {
        $this->resetFlashMessages();

        $booking = $this->resolveBookingForActionOrFlash($bookingId);

        if ($booking === null) {
            return;
        }

        if (! $this->ensurePermittedOrFlash(PermissionName::RefundTicket)) {
            return;
        }

        $customerFullName = normalize_passenger_display_name($booking->customer->full_name);

        try {
            $legacyResponse = app(BookingController::class)->refundTicket($booking);

            if ($legacyResponse->getStatusCode() === SymfonyResponse::HTTP_OK) {
                // JSON responses (manual Wave refund, Orange Money refund) carry their own message.
                $this->flashStatusMessage = $legacyResponse instanceof JsonResponse
                    ? $this->extractLegacyResponseMessage($legacyResponse, 'Réservation annulée.')
                    : 'Remboursement Wave effectué pour '.$customerFullName.'.';
            } else {
                $this->flashErrorMessage = $this->extractLegacyResponseMessage($legacyResponse, 'Le remboursement a échoué.');
            }
        } catch (\Throwable $exception) {
            $this->flashErrorMessage = $exception->getMessage();
        }

        $this->refreshBookingRows();
    }

    /**
     * Pull a human message out of either an Illuminate JSON response
     * ({"message": ...}) or a plain Symfony response (the Wave API error body).
     */
    protected function extractLegacyResponseMessage(SymfonyResponse $response, string $fallback): string
    {
        if ($response instanceof JsonResponse) {
            return data_get($response->getData(true), 'message', $fallback);
        }

        $content = trim((string) $response->getContent());

        return $content !== '' ? $content : $fallback;
    }

    /* ================= transférer ================= */

    public function openBookingTransferModal(int $bookingId): void
    {
        $this->resetFlashMessages();
        $this->transferErrorMessage = null;
        $this->transferBookingId = $bookingId;
        $this->showTransferModal = true;
    }

    public function closeBookingTransferModal(): void
    {
        $this->showTransferModal = false;
        $this->transferBookingId = null;
        $this->transferErrorMessage = null;
    }

    /**
     * Upcoming departs (soonest first) with the buses a booking can be
     * transferred to. The booking's current bus is excluded; full buses are
     * kept but flagged so the UI can disable them.
     *
     * @return array<int, array{
     *     id: int,
     *     label: string,
     *     date: string,
     *     buses: array<int, array{id: int, name: string, numberOfSeatsLeft: int, isFull: bool}>
     * }>
     */
    #[Computed]
    public function transferDepartOptions(): array
    {
        $currentBusId = $this->transferBookingId !== null
            ? $this->resolveBookingForActionOrFlash($this->transferBookingId)?->bus_id
            : null;

        return Depart::query()
            ->notPassed()
            ->with(['trajet', 'buses'])
            ->orderBy('date')
            ->get()
            ->map(function (Depart $upcomingDepart) use ($currentBusId): array {
                return [
                    'id' => $upcomingDepart->id,
                    'label' => $upcomingDepart->identifier(with_trajet_prefix: true),
                    'date' => $upcomingDepart->date->format('d/m/Y H:i'),
                    'buses' => $upcomingDepart->buses
                        ->reject(fn (Bus $candidateBus): bool => $candidateBus->id === $currentBusId)
                        ->map(function (Bus $candidateBus): array {
                            $numberOfSeatsLeft = $candidateBus->seatsLeft();

                            return [
                                'id' => $candidateBus->id,
                                'name' => $candidateBus->name,
                                'numberOfSeatsLeft' => $numberOfSeatsLeft,
                                'isFull' => $numberOfSeatsLeft <= 0,
                            ];
                        })
                        ->values()
                        ->all(),
                ];
            })
            ->reject(fn (array $departOption): bool => $departOption['buses'] === [])
            ->values()
            ->all();
    }

    public function transferBookingToBus(int $targetBusId): void
    {
        $this->resetFlashMessages();
        $this->transferErrorMessage = null;

        if ($this->transferBookingId === null) {
            return;
        }

        $booking = $this->resolveBookingForActionOrFlash($this->transferBookingId);

        if ($booking === null) {
            return;
        }

        $isDepartPassed = $booking->depart->isPassed();

        $bookingController = app(BookingController::class);

        if (! $bookingController->isBookingTransferAllowedForCurrentUser($isDepartPassed)) {
            $this->flashErrorMessage = $bookingController->requiredBookingTransferPermission($isDepartPassed)->unauthorizedMessage();

            return;
        }

        $customerFullName = normalize_passenger_display_name($booking->customer->full_name);
        $targetBus = Bus::findOrFail($targetBusId);

        try {
            $legacyResponse = app(BookingController::class)->transferBooking($booking, $targetBus);

            if ($legacyResponse->getStatusCode() === SymfonyResponse::HTTP_OK) {
                $this->closeBookingTransferModal();
                $this->flashStatusMessage = 'Réservation de '.$customerFullName.' transférée vers '.$targetBus->name.'.';
                unset($this->transferDepartOptions);
                $this->refreshBookingRows();

                return;
            }

            $this->transferErrorMessage = data_get($legacyResponse->getData(true), 'message', "Le transfert n'a pas pu être effectué.");
        } catch (\Throwable $exception) {
            $this->transferErrorMessage = $exception->getMessage();
        }
    }

    /* ================= modifier ================= */

    public function openBookingEditModal(int $bookingId): void
    {
        $this->resetFlashMessages();
        $this->resetValidation();

        $booking = $this->resolveBookingForActionOrFlash($bookingId);

        if ($booking === null) {
            return;
        }

        $this->editBookingId = $bookingId;
        $this->editPointDepId = $booking->point_dep_id;
        $this->editDestinationId = $booking->destination_id;
        $this->showEditModal = true;
    }

    public function closeBookingEditModal(): void
    {
        $this->showEditModal = false;
        $this->editBookingId = null;
        $this->editPointDepId = null;
        $this->editDestinationId = null;
        $this->resetValidation();
    }

    /**
     * Pickup points and destinations of the booking's own trajet — the only
     * coherent choices.
     *
     * @return array{
     *     pointDeps: array<int, array{id: int, name: string}>,
     *     destinations: array<int, array{id: int, name: string}>
     * }
     */
    #[Computed]
    public function editableTrajetStops(): array
    {
        $booking = $this->editBookingId !== null
            ? $this->resolveBookingForActionOrFlash($this->editBookingId)
            : null;

        if ($booking === null) {
            return ['pointDeps' => [], 'destinations' => []];
        }

        $trajet = $booking->depart->trajet;

        return [
            'pointDeps' => $trajet->pointDeps
                ->map(fn (PointDep $pointDep): array => ['id' => $pointDep->id, 'name' => $pointDep->name])
                ->all(),
            'destinations' => $trajet->destinations
                ->map(fn (Destination $destination): array => ['id' => $destination->id, 'name' => $destination->name])
                ->all(),
        ];
    }

    public function openBookingNoteModal(int $bookingId): void
    {
        $this->resetFlashMessages();

        $booking = $this->resolveBookingForActionOrFlash($bookingId);

        if ($booking === null) {
            return;
        }

        $this->noteBookingId = $booking->id;
        $this->bookingNoteText = $booking->agent_note;
        $this->resetValidation();
        $this->showNoteModal = true;
    }

    public function closeBookingNoteModal(): void
    {
        $this->showNoteModal = false;
        $this->noteBookingId = null;
        $this->bookingNoteText = null;
        $this->resetValidation();
    }

    /**
     * Attach (or clear, when empty) the note meant for the field agents.
     */
    public function saveBookingNote(): void
    {
        $this->resetFlashMessages();

        if ($this->noteBookingId === null) {
            return;
        }

        $booking = $this->resolveBookingForActionOrFlash($this->noteBookingId);

        if ($booking === null) {
            return;
        }

        $validated = $this->validate([
            'bookingNoteText' => ['nullable', 'string', 'max:1000'],
        ], attributes: ['bookingNoteText' => 'note']);

        $noteText = trim((string) $validated['bookingNoteText']);
        $booking->update(['agent_note' => $noteText !== '' ? $noteText : null]);

        $this->closeBookingNoteModal();
        $this->flashStatusMessage = $noteText !== ''
            ? 'Note enregistrée pour '.normalize_passenger_display_name($booking->customer->full_name).'.'
            : 'Note supprimée pour '.normalize_passenger_display_name($booking->customer->full_name).'.';
        $this->refreshBookingRows();
    }

    public function saveBookingEdit(): void
    {
        $this->resetFlashMessages();

        if ($this->editBookingId === null) {
            return;
        }

        $booking = $this->resolveBookingForActionOrFlash($this->editBookingId);

        if ($booking === null) {
            return;
        }

        $trajetId = $booking->depart->trajet_id;

        $this->validate([
            'editPointDepId' => ['required', Rule::exists('point_deps', 'id')->where('trajet_id', $trajetId)],
            'editDestinationId' => ['required', Rule::exists('destinations', 'id')->where('trajet_id', $trajetId)],
        ], [
            'editPointDepId.required' => 'Le point de départ est obligatoire.',
            'editPointDepId.exists' => "Ce point de départ n'appartient pas au trajet de la réservation.",
            'editDestinationId.required' => 'La destination est obligatoire.',
            'editDestinationId.exists' => "Cette destination n'appartient pas au trajet de la réservation.",
        ]);

        $customerFullName = normalize_passenger_display_name($booking->customer->full_name);

        try {
            request()->merge([
                'point_dep_id' => $this->editPointDepId,
                'destination_id' => $this->editDestinationId,
            ]);

            $legacyResponse = app(BookingController::class)->update(request(), $booking);

            if ($legacyResponse->getStatusCode() === SymfonyResponse::HTTP_OK) {
                $this->closeBookingEditModal();
                $this->flashStatusMessage = 'Réservation de '.$customerFullName.' mise à jour.';
                $this->refreshBookingRows();

                return;
            }

            $this->flashErrorMessage = data_get($legacyResponse->getData(true), 'message', "La réservation n'a pas pu être mise à jour.");
        } catch (\Throwable $exception) {
            $this->flashErrorMessage = $exception->getMessage();
        }
    }
}
