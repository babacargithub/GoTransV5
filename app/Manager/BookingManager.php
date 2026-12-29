<?php

namespace App\Manager;

use App\Enums\OrangeMoneyRefundStatus;
use App\Http\Controllers\WavePaiementController;
use App\Jobs\RecordTicketPaymentInCaisse;
use App\Models\AccountTransaction;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\BusSeat;
use App\Models\Depart;
use App\Models\OrangeMoneyRefund;
use App\Models\Seat;
use App\Models\Ticket;
use App\Models\TicketPayment;
use App\Models\User;
use App\Services\AmbassadorEarningService;
use App\Services\CustomerDiscountService;
use App\Services\FreeTicketService;
use App\Services\NotificationService;
use DB;
use DomainException;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Log;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class BookingManager
{
    private TicketManager $ticketManager;

    private NotificationService $notificationService;

    public function __construct(TicketManager $ticketManager, NotificationService $notificationService)
    {
        $this->ticketManager = $ticketManager;
        $this->notificationService = $notificationService;
    }

    /**
     * Generates an id shared by every Booking row created together in one multi-passenger/round-trip
     * request (see BookingService::buildBookingsForLeg and MobileMultipleBookingRequest::normalizeBookings).
     *
     * Deliberately NOT derived from "the next booking id" or the current time: predicting the next
     * autoincrement id via Booking::latest() is a read-then-write race — two unrelated requests can read
     * the same "latest id" before either has inserted, and (combined with the old minute-only timestamp
     * suffix) end up with the exact same group_id, silently merging two strangers' bookings into one
     * "group" on their tickets. Drawing from a large random space and checking for a clash instead removes
     * the dependency on other rows' state entirely.
     */
    public static function generateBookingGroupId(): string
    {
        do {
            $candidate = (string) random_int(100_000_000_000, 999_999_999_999);
        } while (Booking::where('group_id', $candidate)->exists());

        return $candidate;
    }

    /**
     * Returns the group's public uuid, stamping one onto every uuid-less booking of the group
     * first if it doesn't have one yet (e.g. a group created through the mobile app, which never
     * sets uuid — see StudentBooking::tagGroupBookingsWithUuid for the website's own, similar,
     * post-creation stamping). Idempotent: safe to call on a group that already has a uuid.
     */
    public static function ensureGroupHasUuid(string $groupId): string
    {
        $existingUuid = Booking::where('group_id', $groupId)->whereNotNull('uuid')->value('uuid');
        if ($existingUuid !== null) {
            return $existingUuid;
        }

        $uuid = (string) Str::uuid();
        Booking::where('group_id', $groupId)->whereNull('uuid')->update(['uuid' => $uuid]);

        return $uuid;
    }

    /**
     * @throws Exception
     */
    public function saveTicketPayementForOnlineUsers(Booking $booking, LoggerInterface $logger, $paymentMethod =
    null, array $data = []): void
    {
        if ($booking->ticket?->payment_method === FreeTicketService::PAYMENT_METHOD) {
            app(FreeTicketService::class)->alertSupervisorIfPaidForFreeTicket($booking, $paymentMethod);

            return;
        }

        try {
            $transactionSuccess = DB::transaction(function () use ($booking, $paymentMethod, $logger, $data) {
                $stackTrace = __FUNCTION__.'-- '.__CLASS__.' -- '.__FILE__;

                if ($booking->bus->isFull() || $booking->bus->isClosed()) {

                    // we find another bus for another seat, of the same vehicle type when possible
                    $bus = $this->findBusHonouringCustomerChoice($booking->depart, $booking->bus_id, 1)
                        ?? $booking->depart->getBusForBooking(climatise: is_request_for_gp_customers());
                    if (! $bus->isFull() && ! $bus->isClosed()) {

                        $booking->bus()->associate($bus);
                        $booking->depart()->associate($bus->depart);

                    } else {
                        $logger->error('Bus '.$booking->bus->full_name.' is full or closed for booking with id '.
                            $booking->id." in $stackTrace");
                        throw new UnprocessableEntityHttpException('Bus '.$booking->bus->full_name.' is full or closed for booking with id '.
                            $booking->id." in $stackTrace");

                    }

                }

                $this->assignTicketToBooking($booking, $paymentMethod, $data);

                $seatBus = $booking->bus->getOneAvailableSeat();
                if ($seatBus instanceof BusSeat) {
                    $seatBus->book();
                    $seatBus->save();
                    $booking->seat()->associate($seatBus);
                    $booking->save();
                } else {
                    $logger->error('No available seat for booking with id '.$booking->id." in $stackTrace");
                    throw new UnprocessableEntityHttpException('No available seat for booking with id '.$booking->id." in $stackTrace");
                }

                return true;
            });
            // <-- send notification to user -->
            if ($transactionSuccess) {
                $this->notificationService->notifyCustomerOfTicketPayment($booking, true);
                $bookingManager = app(BookingManager::class);
                $bookingManager->closeBusIfFull($booking);
            }
        } catch (Exception $e) {
            $logger->error($e->getMessage().' --'.$e->getTraceAsString());

        }

    }

    /**
     * @param  Depart  $depart  Kept for caller compatibility (historically "the" depart of the group);
     *                          no longer relied on internally — a group can span two different departs
     *                          (a round trip's outbound and return legs), so bus/seat assignment is done
     *                          per booking's own depart instead. See assignBusAndSeatsForUnseatedBookings().
     *
     * @throws Exception
     */
    public function saveTicketPaymentMultipleBooking(Depart $depart, ?Bus $bus, Collection $bookings, LoggerInterface $logger, string $payment_method, array $data): JsonResponse
    {
        foreach ($bookings as $booking) {
            app(FreeTicketService::class)->alertSupervisorIfPaidForFreeTicket($booking, $payment_method);
        }

        try {
            $notifiedBookings = collect();

            $result = DB::transaction(function () use ($bookings, $payment_method, $logger, $data, &$notifiedBookings) {
                // Idempotency: ignore bookings that already have a ticket from a previous callback
                $unpaidBookings = $bookings->filter(fn (Booking $booking) => ! $booking->hasTicket());

                if ($unpaidBookings->isEmpty()) {
                    return true;
                }

                // Bookings that already have a seat pre-assigned only need a ticket
                $bookingsWithSeats = $unpaidBookings->filter(fn (Booking $booking) => $booking->has_seat);
                $bookingsWithoutSeats = $unpaidBookings->reject(fn (Booking $booking) => $booking->has_seat);

                foreach ($bookingsWithSeats as $booking) {
                    $this->assignTicketToBooking($booking, $payment_method, $data);
                }

                // Bookings without seats need a bus + seat assignment. A round-trip group can span two
                // different departs (outbound/return), each with their own buses, so this is done once
                // per depart actually present in the group rather than against a single shared depart.
                foreach ($bookingsWithoutSeats->groupBy('depart_id') as $bookingsForDepart) {
                    $this->assignBusAndSeatsForUnseatedBookings($bookingsForDepart, $payment_method, $data, $logger);
                }

                foreach ($unpaidBookings as $entity) {
                    $entity->refresh();
                }
                $notifiedBookings = $unpaidBookings;

                return true;
            });

            if ($result && $notifiedBookings->isNotEmpty()) {
                $this->notificationService->notifyCustomerOfGroupTicketPayment($notifiedBookings);

                // A round-trip group involves two departs (outbound + return); name both in the alert.
                $departNames = $bookings->pluck('depart.name')->filter()->unique()->implode(', ');

                $bookingManager = app(BookingManager::class);
                // Check every distinct bus involved (outbound and return legs can use different buses).
                foreach ($bookings->unique('bus_id') as $bookingOnBus) {
                    $bookingManager->closeBusIfFull($bookingOnBus);
                }
            }

            return response()->json(['message' => 'Finished: Booking saved successfully']);

        } catch (Exception $e) {
            $stackTrace = __FUNCTION__.'-- '.__CLASS__.' -- '.__FILE__;
            Log::error('Saving multiple transactions failed '.$stackTrace);
            Log::error($e->getMessage().' --'.$e->getTraceAsString());
        }

        return response()->json(['message' => 'Booking saved successfully']);
    }

    /**
     * The bus a paid, still unseated group must sit in: the bus the customer picked when booking if it can
     * still take everyone, else (it filled up or closed meanwhile) an open bus of the same vehicle type so
     * they do not silently end up in another class of bus, else any open bus with enough seats.
     */
    private function findBusHonouringCustomerChoice(Depart $depart, ?int $chosenBusId, int $seatsNeeded): ?Bus
    {
        $hasEnoughSeats = fn (Bus $candidateBus): bool => ! $candidateBus->isClosed()
            && $candidateBus->getAvailableSeats()->count() >= $seatsNeeded;

        $chosenBus = $depart->buses->firstWhere('id', $chosenBusId);

        if ($chosenBus !== null && $hasEnoughSeats($chosenBus)) {
            return $chosenBus;
        }

        if ($chosenBus !== null) {
            $busOfSameVehicleType = $depart->buses->first(
                fn (Bus $candidateBus): bool => $candidateBus->vehicule_id === $chosenBus->vehicule_id
                    && $candidateBus->id !== $chosenBus->id
                    && $hasEnoughSeats($candidateBus)
            );

            if ($busOfSameVehicleType !== null) {
                return $busOfSameVehicleType;
            }
        }

        return $depart->buses->first($hasEnoughSeats);
    }

    /**
     * Assigns a bus (with enough available seats) and seats to a set of unseated bookings that all
     * belong to the same depart, then tickets them. Extracted so saveTicketPaymentMultipleBooking can
     * run this once per depart present in a group — a round trip's outbound and return legs have
     * different departs, each with their own pool of buses/seats.
     *
     * @throws Exception
     */
    private function assignBusAndSeatsForUnseatedBookings(Collection $bookingsForDepart, string $paymentMethod, array $data, LoggerInterface $logger): void
    {
        /** @var Booking $firstBooking */
        $firstBooking = $bookingsForDepart->first();
        $depart = $firstBooking->depart;

        $busForBookings = $this->findBusHonouringCustomerChoice($depart, $firstBooking->bus_id, $bookingsForDepart->count());

        if ($busForBookings === null) {
            $alertMessage = 'Le client '.$firstBooking->customer->full_name
                .' '.$firstBooking->customer->phone_number
                .' vient de faire un paiement pour une réservation groupée sans assez de places disponibles sur le départ '
                .$depart->name;
            $this->notificationService->notifyManagerOfBusEvent($alertMessage);
            $this->notificationService->notifyGpTeamOfBusEvent($alertMessage);
            throw new Exception('No bus available for unseated bookings in group payment');
        }

        $availableSeats = $busForBookings->getAvailableSeats()->take($bookingsForDepart->count());
        if ($availableSeats->count() < $bookingsForDepart->count()) {
            $logger->error('Not enough available seats for the number of bookings.');
            throw new UnprocessableEntityHttpException('Not enough available seats for the number of bookings.');
        }

        foreach ($bookingsForDepart as $booking) {
            $booking->bus()->associate($busForBookings);
            $booking->depart()->associate($busForBookings->depart);
            $booking->save();
            $booking->refresh();
            $this->assignTicketToBooking($booking, $paymentMethod, $data);

            $seat = $availableSeats->shift();
            $seat->book();
            $seat->save();
            $booking->seat()->associate($seat);
            $booking->save();
        }
    }

    /**
     * @param  mixed  $paymentMethod
     * @return void
     *
     * @throws Exception
     */
    public function assignTicketToBooking(Booking $booking, string $paymentMethod, array $data = []): Booking
    {
        $ticketPrice = $this->ticketManager->calculateTicketPriceForBooking($booking, $paymentMethod);
        $priceBeforeCustomerDiscounts = $this->ticketManager->calculateTicketPriceForBooking($booking, $paymentMethod, withCustomerDiscounts: false);
        $ticket = $this->ticketManager->provideOneForBooking($ticketPrice);
        $soldBy = User::requireMobileAppUser()->username;
        $ticket->price = $ticketPrice;
        $ticket->soldBy = $soldBy;
        $ticket->comment = $data['checkout_id'] ?? null;
        $ticket->payment_method = $paymentMethod;

        $ticket->save();
        $booking->ticket()->associate($ticket);
        $booking->save();
        $this->consumeCustomerDiscounts($booking, $ticket, $priceBeforeCustomerDiscounts, $ticketPrice);

        // Recording the caisse/account deposit is dispatched to a queued job — it must
        // never run inline here, so a caisse/account problem can never fail or delay a
        // ticket sale (the customer's success SMS is unaffected either way). The job
        // itself routes to the right caisse (or skips silently) based on payment_method;
        // no staff user initiated this deposit, so user_id stays null.
        RecordTicketPaymentInCaisse::dispatch($ticket->id);

        $this->recordAmbassadorAcquisitionEarning($booking);

        return $booking;
    }

    /**
     * Marks the customer's saved discounts as used by this paid ticket. Like ambassador earnings, a problem here is
     * reported and never fails the sale: the customer has already paid.
     */
    public function consumeCustomerDiscounts(Booking $paidBooking, Ticket $ticket, int $priceBeforeCustomerDiscounts, int $pricePaid): void
    {
        try {
            $amountDeducted = app(CustomerDiscountService::class)->consumeFor($paidBooking, $ticket, $priceBeforeCustomerDiscounts);
            if ($priceBeforeCustomerDiscounts - $amountDeducted !== $pricePaid) {
                report(new \RuntimeException("Remise client: le billet #{$ticket->id} a été vendu {$pricePaid} F mais les remises consommées ({$amountDeducted} F) ne correspondent pas au prix {$priceBeforeCustomerDiscounts} F."));
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Ambassador and amicale earnings must never fail or delay a ticket sale, a cancellation or a transfer: a problem
     * here is reported for manual follow-up and the customer-facing operation carries on.
     */
    public function recordAmbassadorAcquisitionEarning(Booking $paidBooking): void
    {
        try {
            app(AmbassadorEarningService::class)->recordAcquisitionEarning($paidBooking);
            app(AmbassadorEarningService::class)->recordExistingCustomerBookingEarning($paidBooking);
        } catch (\Throwable $exception) {
            report($exception);
        }

        try {
            app(AmbassadorEarningService::class)->recordAmicaleCommissionEarning($paidBooking);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Puts a cancelled booking back: it gets a free seat again and is live as before.
     *
     * Refused (with a message meant for the operator) when the booking is not cancelled, its départ is closed or
     * frozen, its bus is closed or has no seat left, the customer already holds another live booking on the
     * départ, or its ticket was refunded (the money has left: a new sale is needed instead). Ambassador earnings
     * cancelled with the booking stay cancelled — their accounting reserve was already released.
     *
     * @throws UnprocessableEntityHttpException
     */
    public function restoreCancelledBooking(Booking $cancelledBooking): void
    {
        if (! $cancelledBooking->trashed()) {
            throw new UnprocessableEntityHttpException("Cette réservation n'est pas annulée.");
        }

        $depart = $cancelledBooking->depart;
        $bus = $cancelledBooking->bus;

        if ($depart === null || $bus === null) {
            throw new UnprocessableEntityHttpException('Le départ ou le bus de cette réservation est annulé : impossible de la remettre.');
        }

        if ($depart->isClosed() || $depart->locked) {
            throw new UnprocessableEntityHttpException('Le départ est fermé ou gelé : impossible de remettre cette réservation.');
        }

        if ($bus->isClosed()) {
            throw new UnprocessableEntityHttpException('Le bus est fermé : impossible de remettre cette réservation.');
        }

        if ($bus->isFull() || ! $bus->hasEnoughSeatsForBookings(1)) {
            throw new UnprocessableEntityHttpException("Le bus est plein : il n'y a plus de place pour remettre cette réservation.");
        }

        if ($this->hasRefundedTicket($cancelledBooking)) {
            throw new UnprocessableEntityHttpException('Le ticket de cette réservation a été remboursé : impossible de la remettre.');
        }

        $customerHasLiveBookingOnDepart = Booking::query()
            ->where('customer_id', $cancelledBooking->customer_id)
            ->where('depart_id', $cancelledBooking->depart_id)
            ->whereKeyNot($cancelledBooking->getKey())
            ->exists();

        if ($customerHasLiveBookingOnDepart) {
            throw new UnprocessableEntityHttpException('Ce client a déjà une réservation en cours sur ce départ.');
        }

        DB::transaction(function () use ($cancelledBooking, $bus): void {
            try {
                app(FreeTicketService::class)->spendAgainForRestoredBooking($cancelledBooking);
            } catch (DomainException $exception) {
                throw new UnprocessableEntityHttpException($exception->getMessage());
            }

            $seatToBook = $bus->getOneAvailableSeat();
            $seatToBook->book();
            $seatToBook->save();

            $cancelledBooking->restore();
            $cancelledBooking->seat()->associate($seatToBook);
            $cancelledBooking->deleted_by = null;
            $cancelledBooking->save();
        });
    }

    /**
     * Whether money was sent back for the booking's ticket (ledger refund, or a non-failed Orange Money refund).
     */
    private function hasRefundedTicket(Booking $booking): bool
    {
        if ($booking->ticket_id === null) {
            return false;
        }

        $ledgerRefundExists = AccountTransaction::query()
            ->where('reference_type', 'TICKET_REFUND')
            ->where('reference_id', $booking->ticket_id)
            ->exists();

        return $ledgerRefundExists || OrangeMoneyRefund::query()
            ->where('booking_id', $booking->id)
            ->where('status', '!=', OrangeMoneyRefundStatus::Failed->value)
            ->exists();
    }

    public function cancelAmbassadorEarningsOfBooking(Booking $cancelledBooking): void
    {
        try {
            app(AmbassadorEarningService::class)->cancelEarningsOfBooking($cancelledBooking);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function rescheduleAmbassadorEarningsOfTransferredBooking(Booking $transferredBooking): void
    {
        try {
            app(AmbassadorEarningService::class)->rescheduleEarningsOfTransferredBooking($transferredBooking);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * A Wave payment covering several bookings can only be refunded as a whole through the Wave API, so
     * cancelling one of them must not refund it automatically. Asks the operations manager, by SMS, to refund
     * the cancelled booking's share by hand from the Wave app, with everything needed to find and refund it.
     *
     * @return bool False when the SMS could not be sent, so the caller can tell the agent to warn the manager.
     */
    public function requestManualPartialRefund(Booking $cancelledBooking): bool
    {
        $groupId = $cancelledBooking->group_id;
        // TODO change this later to use reference_id instead of comment
        $storedWaveReference = (string) $cancelledBooking->ticket?->comment;
        $waveReference = str_starts_with($storedWaveReference, 'cos')
            ? (WavePaiementController::findTransactionIdOfCheckoutSession($storedWaveReference) ?? $storedWaveReference)
            : $storedWaveReference;

        $groupPassengerCount = Booking::withTrashed()
            ->where('group_id', $groupId)
            ->where(fn ($query) => $query->whereNull('trip_leg')->orWhere('trip_leg', '!=', Booking::TRIP_LEG_RETURN))
            ->count();

        $totalAmountPaid = (int) (TicketPayment::where('group_id', $groupId)
            ->where('payement_method', 'wave')
            ->latest('id')
            ->value('montant')
            ?? Ticket::whereIn('id', Booking::withTrashed()->where('group_id', $groupId)->pluck('ticket_id')->filter())
                ->sum('price'));

        try {
            return $this->notificationService->notifyManagerOfManualPartialRefund(
                $cancelledBooking,
                $waveReference,
                (int) $cancelledBooking->ticket?->price,
                $groupPassengerCount,
                $totalAmountPaid,
            );
        } catch (\Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Closes a bus whose last seat was just sold. The "one seat left" SMS is BookingObserver's job.
     */
    public function closeBusIfFull(Booking $booking): void
    {
        $numberOfTicketsSold = $booking->bus->bookings()->whereHas('ticket')->count();

        if ($numberOfTicketsSold >= $booking->bus->nombre_place && ! $booking->bus->isClosed()) {
            $booking->bus->close();
            $booking->bus->save();
        }
    }
}
