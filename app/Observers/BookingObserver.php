<?php

namespace App\Observers;

use App\Jobs\SyncCustomerTagsJob;
use App\Models\Booking;
use App\Services\FreeTicketService;
use App\Services\NotificationService;

class BookingObserver
{
    /**
     * Handle the Booking "created" event.
     */
    public function created(Booking $booking): void
    {
        //
        $this->updateCustomerLastActivity($booking);
        // check if bus is full and closes it if yes
        $this->notifyIfOneSeatIsLeft($booking);
        $this->checkIfBusIsFullAndClosesItIfYes($booking);
        SyncCustomerTagsJob::dispatch($booking->customer_id)->afterCommit();
    }

    /**
     * Handle the Booking "updated" event.
     */
    public function updated(Booking $booking): void
    {
        //
        $this->updateCustomerLastActivity($booking);
        // check if bus is full and closes it if yes
        if ($booking->wasChanged('ticket_id')) {
            $this->notifyIfOneSeatIsLeft($booking);
            // Every ticket payment path ends by giving the booking its ticket, so this covers them all.
            if ($booking->ticket_id !== null) {
                SyncCustomerTagsJob::dispatch($booking->customer_id)->afterCommit();
            }
        }
        $this->checkIfBusIsFullAndClosesItIfYes($booking);
    }

    /**
     * Handle the Booking "deleted" event.
     */
    public function deleted(Booking $booking): void
    {
        //
        //        $this->updateCustomerLastActivity($booking);
        app(FreeTicketService::class)->returnToStockOfCancelledBooking($booking);
    }

    /**
     * Handle the Booking "restored" event.
     */
    public function restored(Booking $booking): void
    {
        //
        $this->updateCustomerLastActivity($booking);
        $this->notifyIfOneSeatIsLeft($booking);
        $this->checkIfBusIsFullAndClosesItIfYes($booking);
    }

    /**
     * Handle the Booking "force deleted" event.
     */
    public function forceDeleted(Booking $booking): void
    {
        //
    }

    public function updateCustomerLastActivity(Booking $booking): void
    {
        $customer = $booking->customer;
        $customer->updateLastActivity();
        $customer->save();
    }

    public function checkIfBusIsFullAndClosesItIfYes(Booking $booking): void
    {
        if ($booking->bus->nombre_place == $booking->bus->numberOfTicketsSold()) {
            $bus = $booking->bus;
            $bus->close();
            $bus->save();
        }
    }

    /**
     * Texts the operations manager and dispatch when the ticket just given to this booking leaves a single seat on the bus.
     */
    private function notifyIfOneSeatIsLeft(Booking $booking): void
    {
        if ($booking->ticket_id === null) {
            return;
        }

        $numberOfTicketsSold = $booking->bus->numberOfTicketsSold();

        if ($booking->bus->nombre_place - $numberOfTicketsSold === 1) {
            app(NotificationService::class)->notifyOneSeatLeft(
                'Le bus '.$booking->bus->full_name.' est arrivé à '.$numberOfTicketsSold.', il reste 1 place.'
            );
        }
    }
}
