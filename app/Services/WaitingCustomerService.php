<?php

namespace App\Services;

use App\Models\Bus;
use App\Models\Customer;
use App\Models\Depart;
use App\Models\WaitingCustomer;

class WaitingCustomerService
{
    const REASON_BUS_FULL = 'bus_full';

    const REASON_BUS_CLOSED = 'bus_closed';

    const REASON_DEPART_CLOSED = 'depart_closed';

    const REASON_NO_BUS_AVAILABLE = 'no_bus_available';

    /**
     * Keeps track of a customer whose booking failed because the targeted bus/depart is full or
     * closed, so the depart can't silently lose the lead: staff can later reach out (e.g. once a
     * new depart opens on the same trajet) instead of the customer simply disappearing.
     *
     * A customer appears only once per depart: when they try again, their existing waiting row is
     * refreshed (latest bus, reason, payload and booking time) instead of adding a duplicate.
     * $data is the request's validated() array (the attempted booking payload), with "reason"
     * merged in.
     */
    public function recordFailedBooking(
        Customer $customer,
        Depart $depart,
        ?Bus $bus,
        string $reason,
        array $data
    ): WaitingCustomer {
        $waitingCustomer = WaitingCustomer::query()
            ->where('customer_id', $customer->id)
            ->where('depart_id', $depart->id)
            ->oldest('id')
            ->firstOrNew();

        $waitingCustomer->fill([
            'customer_id' => $customer->id,
            'depart_id' => $depart->id,
            'bus_id' => $bus?->id,
            'data' => array_merge(['reason' => $reason], $data),
        ]);
        $waitingCustomer->created_at = now();
        $waitingCustomer->save();

        return $waitingCustomer;
    }

    /**
     * Waiting list of a départ as display rows, oldest booking time first. Shared by the
     * waiting list dialog and its printable PDF export so both always show the same data.
     *
     * @return array<int, array{id: int, fullName: string, phoneNumber: string|null, busName: string|null, reasonLabel: string|null, bookedAt: string}>
     */
    public function waitingCustomerRowsForDepart(int $departId): array
    {
        $reasonLabels = [
            self::REASON_BUS_FULL => 'Bus complet',
            self::REASON_BUS_CLOSED => 'Bus clôturé',
            self::REASON_DEPART_CLOSED => 'Départ clôturé',
            self::REASON_NO_BUS_AVAILABLE => 'Aucun bus disponible',
        ];

        return WaitingCustomer::query()
            ->where('depart_id', $departId)
            ->with(['customer', 'bus'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (WaitingCustomer $waitingCustomer): array => [
                'id' => $waitingCustomer->id,
                'fullName' => $waitingCustomer->customer?->full_name ?? 'Client supprimé',
                'phoneNumber' => $waitingCustomer->customer?->phone_number,
                'busName' => $waitingCustomer->bus?->name,
                'reasonLabel' => $reasonLabels[$waitingCustomer->data['reason'] ?? null] ?? null,
                'bookedAt' => $waitingCustomer->created_at->format('d/m/Y à H:i:s'),
            ])
            ->all();
    }
}
