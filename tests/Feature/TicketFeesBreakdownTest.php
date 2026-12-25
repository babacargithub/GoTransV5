<?php

namespace Tests\Feature;

use App\Models\Ticket;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class TicketFeesBreakdownTest extends TestCase
{
    use DatabaseTransactions;

    private function saveTicket(int $pricePaid, ?string $paymentMethod): Ticket
    {
        $ticket = new Ticket;
        $ticket->forceFill([
            'number' => random_int(1_000_000, 9_999_999_999),
            'price' => $pricePaid,
            'payment_method' => $paymentMethod,
            'used' => true,
            'soldBy' => 'test',
            'soldAt' => now(),
            'expiryDate' => now()->addDays(30),
        ])->save();

        return $ticket->fresh();
    }

    public function test_a_wave_ticket_splits_what_the_customer_paid_into_received_amount_and_fees(): void
    {
        $ticket = $this->saveTicket(3939, 'wave');

        $this->assertSame(3939, (int) $ticket->price);
        $this->assertSame(3900, (int) $ticket->received_amount);
        $this->assertSame(39, (int) $ticket->fees);
    }

    public function test_orange_money_and_cash_tickets_are_received_in_full(): void
    {
        foreach (['om', 'cash', null] as $paymentMethod) {
            $ticket = $this->saveTicket(3939, $paymentMethod);

            $this->assertSame(3939, (int) $ticket->received_amount);
            $this->assertSame(0, (int) $ticket->fees);
        }
    }

    public function test_changing_the_payment_method_recomputes_the_breakdown(): void
    {
        $ticket = $this->saveTicket(3939, 'cash');

        $ticket->payment_method = 'wave';
        $ticket->save();

        $this->assertSame(3900, (int) $ticket->fresh()->received_amount);
        $this->assertSame(39, (int) $ticket->fresh()->fees);
    }
}
