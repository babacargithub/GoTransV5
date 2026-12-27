<?php

namespace App\Models;

use App\Manager\TicketManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * `price` is what the customer paid. `fees` is the share of it the payment provider keeps and
 * `received_amount` (price - fees) is the money that actually reaches us — the figure every sales
 * report, caisse and account must use.
 *
 * @property int $price
 * @property int $fees
 * @property int $received_amount
 */
class Ticket extends Model
{
    protected static function booted(): void
    {
        // Derived on every save so no code path that sells a ticket can forget it.
        static::saving(function (Ticket $ticket): void {
            if ($ticket->received_amount === null || $ticket->isDirty(['price', 'payment_method'])) {
                $ticket->applyPaymentBreakdown();
            }
        });
    }

    /**
     * Splits the price paid into the provider's fees and the amount we receive. Wave keeps the 1% surcharge
     * added to its tickets (TicketManager::WAVE_FEES), so we receive price / 1.01 (3939 paid -> 3900 received).
     * Orange Money and cash deduct nothing at payment time: Orange Money only takes its 1% when we pay out
     * of the merchant balance.
     */
    public function applyPaymentBreakdown(): void
    {
        $amountPaid = (int) $this->price;
        $isWavePayment = strtolower(trim((string) $this->payment_method)) === 'wave';

        $this->received_amount = $isWavePayment
            ? (int) round($amountPaid / (1 + TicketManager::WAVE_FEES))
            : $amountPaid;
        $this->fees = $amountPaid - $this->received_amount;
    }

    /**
     * The booking this ticket was issued for, including one deleted afterwards (a refunded ticket keeps its history).
     */
    public function booking(): HasOne
    {
        return $this->hasOne(Booking::class)->withTrashed();
    }

    /**
     * Present when the ticket was sold below the standard price by a back office user.
     */
    public function discountRecord(): HasOne
    {
        return $this->hasOne(DiscountedTicket::class);
    }
}
