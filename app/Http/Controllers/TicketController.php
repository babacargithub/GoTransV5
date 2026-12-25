<?php

namespace App\Http\Controllers;

use App\Models\AppParams;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\Depart;
use App\Models\Discount;
use App\Models\PromotionalMessage;
use App\Models\Ticket;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        // find total tickets sold by payment method of current departs
        $balancesByPaymentMethods = Booking::join('tickets', 'bookings.ticket_id', '=', 'tickets.id')
            ->join('departs', 'bookings.depart_id', '=', 'departs.id')
            ->where('departs.date', '>', now())
            ->selectRaw('sum(tickets.received_amount) as total, tickets.payment_method as paymentMethod')
            ->groupBy('tickets.payment_method')
            ->get();
        $waveController = app(WavePaiementController::class);
        $orangeMoneyController = app(OrangeMoneyController::class);

        $waveBalance = $waveController->getBalance();
        $orangeMoneyBalance = $orangeMoneyController->balance();

        return response()->json([
            'balances_per_payment_methods' => $balancesByPaymentMethods,
            'wave_balance' => $waveBalance,
            'orange_money_balance' => intval(json_decode($orangeMoneyBalance->content(), true)['balance']),

        ]);

    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Ticket $ticket)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Ticket $ticket)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Ticket $ticket)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Ticket $ticket)
    {
        //
    }

    /**
     * Public ticket download page for a booking group: renders every ticketed booking in the group
     * as a printable/downloadable ticket card. Unauthenticated by design (see routes/web.php) so
     * customers can open it straight from an SMS/WhatsApp link using only their group_id.
     */
    public function showGroupTickets(string $groupId)
    {
        $bookings = Booking::where('group_id', $groupId)
            ->whereNotNull('ticket_id')
            ->with(['customer', 'seat.seat', 'depart.trajet', 'point_dep', 'destination', 'ticket', 'bus'])
            ->get();

        if ($bookings->isEmpty()) {
            abort(404, 'Aucun billet trouvé pour ce groupe de réservations.');
        }

        return view('tickets.group', [
            'bookings' => $bookings,
            'groupId' => $groupId,
            'defaultAgentContactNumber' => AppParams::first()?->getBusAgentDefaultNumber(),
        ]);
    }

    /**
     * Back office single-booking ticket view: renders the one ticketed booking as a printable/
     * downloadable ticket card, reusing the same view as the public group ticket page. Used by the
     * "Télécharger le ticket" button in the passengers page reservation details panel.
     */
    public function showBookingTicket(Booking $booking)
    {
        if ($booking->ticket_id === null) {
            abort(404, "Cette réservation n'a pas de billet.");
        }

        $booking->load(['customer', 'seat.seat', 'depart.trajet', 'point_dep', 'destination', 'ticket', 'bus']);

        return view('tickets.group', [
            'bookings' => collect([$booking]),
            'groupId' => $booking->group_id,
            'defaultAgentContactNumber' => AppParams::first()?->getBusAgentDefaultNumber(),
        ]);
    }

    public function discounts()
    {
        return response()->json([
            'discounts' => Discount::all(),
            'promotionalMessages' => PromotionalMessage::all(),
            'departs' => Depart::where('date', '>', now())->get()->map(function ($depart) {
                return [
                    'id' => $depart->id,
                    'name' => $depart->identifier(),
                ];
            }),
            'buses' => Bus::join('departs', 'buses.depart_id', '=', 'departs.id')
                ->where('departs.date', '>', now())
                ->get()
                ->map(function ($bus) {
                    return [
                        'id' => $bus->id,
                        'name' => $bus->full_name,
                    ];
                }),

        ]);

    }
}
