<?php

namespace App\Services;

use App\Manager\BookingManager;
use App\Manager\TicketManager;
use App\Models\Booking;
use App\Models\FreeTicket;
use App\Models\FreeTicketBatch;
use App\Models\Ticket;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * A free ticket is a real ticket priced 0 with the "free" payment method, so the booking behaves like any paid one.
 * No money moves: nothing is recorded in a caisse and no ambassador commission is earned.
 */
class FreeTicketService
{
    public const PAYMENT_METHOD = 'free';

    public const DEFAULT_BATCH_QUANTITY = 3;

    public function remainingStockOf(User $agent): int
    {
        $grantedQuantity = (int) FreeTicketBatch::query()->where('agent_user_id', $agent->id)->sum('quantity');
        $spentQuantity = FreeTicket::query()
            ->where('offered_by_user_id', $agent->id)
            ->whereNull('returned_to_stock_at')
            ->count();

        return max(0, $grantedQuantity - $spentQuantity);
    }

    public function grantBatch(User $agent, int $quantity, User $grantedBy): FreeTicketBatch
    {
        return FreeTicketBatch::create([
            'agent_user_id' => $agent->id,
            'quantity' => $quantity,
            'granted_by_user_id' => $grantedBy->id,
        ]);
    }

    /**
     * Tickets an unpaid booking for free and spends one of the agent's stock. Permission is checked by the caller.
     *
     * @throws DomainException with a message meant for the agent
     */
    public function offer(Booking $booking, User $agent, string $reason): FreeTicket
    {
        $freeTicket = DB::transaction(function () use ($booking, $agent, $reason): FreeTicket {
            $this->assertStockAvailableAndLockIt($agent);

            $lockedBooking = Booking::query()->lockForUpdate()->find($booking->id);

            if ($lockedBooking === null) {
                throw new DomainException('Cette réservation est annulée.');
            }

            if ($lockedBooking->hasTicket()) {
                throw new DomainException('Cette réservation a déjà un billet.');
            }

            $seat = $lockedBooking->seat ?? $lockedBooking->bus->getAvailableSeats()->first();

            if ($seat === null) {
                throw new DomainException("Il n'y a plus de place disponible dans ce bus.");
            }

            $ticket = app(TicketManager::class)->provideOne(0);
            $ticket->soldBy = $agent->username ?? $agent->name;
            $ticket->payment_method = self::PAYMENT_METHOD;
            $ticket->save();

            $seat->book();
            $seat->save();

            $lockedBooking->ticket()->associate($ticket);
            $lockedBooking->seat()->associate($seat);
            $lockedBooking->paye = true;
            $lockedBooking->save();

            return FreeTicket::create([
                'offered_by_user_id' => $agent->id,
                'booking_id' => $lockedBooking->id,
                'ticket_id' => $ticket->id,
                'reason' => $reason,
            ]);
        });

        $this->notifyWithoutFailingTheTicket($booking->refresh());

        return $freeTicket;
    }

    /**
     * A free booking cancelled before its départ leaves gives the ticket back to the agent.
     */
    public function returnToStockOfCancelledBooking(Booking $cancelledBooking): void
    {
        if ($cancelledBooking->ticket_id === null || $cancelledBooking->depart?->isPassed()) {
            return;
        }

        FreeTicket::query()
            ->where('ticket_id', $cancelledBooking->ticket_id)
            ->whereNull('returned_to_stock_at')
            ->update(['returned_to_stock_at' => now()]);
    }

    /**
     * Putting back a cancelled free booking spends the returned ticket again. Must run inside a transaction.
     *
     * @throws DomainException when the agent who offered it has no stock left
     */
    public function spendAgainForRestoredBooking(Booking $restoredBooking): void
    {
        $returnedFreeTicket = FreeTicket::query()
            ->where('ticket_id', $restoredBooking->ticket_id)
            ->whereNotNull('returned_to_stock_at')
            ->lockForUpdate()
            ->first();

        if ($returnedFreeTicket === null) {
            return;
        }

        // Locking reads only until the stock is locked, so the count that follows sees other agents' commits.
        $offeringAgent = User::query()->lockForUpdate()->find($returnedFreeTicket->offered_by_user_id)
            ?? throw new DomainException("L'agent qui avait offert ce billet n'existe plus.");

        $this->assertStockAvailableAndLockIt($offeringAgent);
        $returnedFreeTicket->update(['returned_to_stock_at' => null]);
    }

    /**
     * Called when a Wave / OM payment arrives for a booking: if it already holds a free ticket, the customer has
     * paid for nothing and the supervisor must refund them by hand. Alerts once, and never breaks the callback.
     */
    public function alertSupervisorIfPaidForFreeTicket(Booking $booking, string $paymentMethod): void
    {
        try {
            $freeTicket = $booking->ticket_id === null ? null : FreeTicket::query()
                ->where('ticket_id', $booking->ticket_id)
                ->whereNull('payment_alert_sent_at')
                ->first();

            if ($freeTicket === null) {
                return;
            }

            app(NotificationService::class)->notifyManagerOfBusEvent(
                'Paiement '.strtoupper($paymentMethod).' recu pour un billet gratuit. A rembourser a la main. Client: '
                .$booking->customer->full_name.' '.$booking->customer->phone_number
                .', reservation '.$booking->id.', depart '.$booking->depart?->name
            );
            $freeTicket->update(['payment_alert_sent_at' => now()]);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Locking the agent's batches serialises their spending, so two clicks cannot both take the last ticket.
     */
    private function assertStockAvailableAndLockIt(User $agent): void
    {
        FreeTicketBatch::query()->where('agent_user_id', $agent->id)->lockForUpdate()->get();

        if ($this->remainingStockOf($agent) < 1) {
            throw new DomainException('Stock de billets gratuits épuisé : appelez le superviseur.');
        }
    }

    private function notifyWithoutFailingTheTicket(Booking $booking): void
    {
        try {
            app(NotificationService::class)->notifyCustomerOfTicketPayment($booking, true);
            app(BookingManager::class)->closeBusIfFull($booking);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
