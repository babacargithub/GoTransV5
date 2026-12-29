<?php

namespace App\Services;

use App\Enums\AmicalePartnershipType;
use App\Models\Amicale;
use App\Models\Booking;
use App\Models\Depart;
use App\Models\Trajet;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Read-only figures about what an amicale earns from the bookings made on its website. It never writes anything.
 * The commissions themselves live in the earnings ledger shared with the ambassadors (see AmbassadorEarningService).
 */
class AmicalePerformanceService
{
    public function __construct(private readonly AmbassadorPerformanceService $ambassadorPerformanceService) {}

    /**
     * What the company still owes the amicale, according to its partnership type: with a commission, the commissions
     * of its ledger not yet paid out (pending ones, waiting for the departure to be over, included; cancelled ones
     * never); with a bonus, the fixed bonus amount, which is not part of the ledger; with better travel conditions
     * only, nothing.
     */
    public function getBalance(Amicale $amicale): int
    {
        return match ($amicale->partnership_type) {
            AmicalePartnershipType::Commission => $this->ambassadorPerformanceService->getAccountBalance($amicale)->totalBalance,
            AmicalePartnershipType::Bonus => $amicale->bonus_amount,
            AmicalePartnershipType::BetterConditions => 0,
        };
    }

    /**
     * What the company already paid the amicale out of its commissions.
     */
    public function getTotalPaid(Amicale $amicale): int
    {
        return $this->ambassadorPerformanceService->getAccountBalance($amicale)->paidBalance;
    }

    public function countPaidBookings(Amicale $amicale): int
    {
        return $this->paidBookingsOf($amicale)->count();
    }

    /**
     * The bookings made on the amicale's website, newest first.
     */
    public function paginateBookings(Amicale $amicale, int $perPage = 15): LengthAwarePaginator
    {
        return $this->bookingsOf($amicale)
            ->with(['customer', 'depart'])
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * The bookings made on the amicale's website that are paid, meaning they have their ticket (see Booking::isPaid()).
     *
     * @return Builder<Booking>
     */
    private function paidBookingsOf(Amicale $amicale): Builder
    {
        return $this->bookingsOf($amicale)->whereNotNull('ticket_id');
    }

    /**
     * @return Builder<Booking>
     */
    private function bookingsOf(Amicale $amicale): Builder
    {
        return Booking::query()->where('amicale_id', $amicale->id);
    }

    /**
     * The upcoming départs the amicale's site offers, soonest first, with the name they are shown under on that
     * site and how many tickets its members have already paid for each.
     *
     * @return Collection<int, array{depart: Depart, displayed_name: string, trajet_label: string, special_ticket_price: ?int, paid_tickets_count: int}>
     */
    public function getPlannedDeparts(Amicale $amicale): Collection
    {
        $servedTrajets = $amicale->limitToServedTrajets(Trajet::query()->publiclyVisible())->get();
        $chosenDeparts = $amicale->departs()->get()->keyBy('id');

        $paidTicketsCountByDepartId = $this->paidBookingsOf($amicale)->selectRaw('depart_id, count(*) as paid_tickets_count')->groupBy('depart_id')->pluck('paid_tickets_count', 'depart_id');

        return Depart::query()
            ->whereIn('trajet_id', $servedTrajets->modelKeys())
            ->notPassed()
            ->where(fn ($visibleDeparts) => $visibleDeparts
                ->whereIn('visibilite', [Depart::VISIBILITE_ALL_CUSTOMERS, Depart::VISIBILITE_ST_CUSTOMERS_ONLY])
                ->orWhere(fn ($amicaleOnlyDeparts) => $amicaleOnlyDeparts
                    ->where('visibilite', Depart::VISIBILITE_AMICALE_ONLY)
                    ->whereIn('id', $chosenDeparts->keys())))
            ->get()
            ->filter(fn (Depart $depart): bool => $amicale->offersDepart($depart, $chosenDeparts->where('trajet_id', $depart->trajet_id)))
            ->map(function (Depart $depart) use ($chosenDeparts, $servedTrajets, $paidTicketsCountByDepartId): array {
                $customName = $chosenDeparts->get($depart->id)?->pivot->custom_name;
                $trajet = $servedTrajets->firstWhere('id', $depart->trajet_id);

                return [
                    'depart' => $depart,
                    'displayed_name' => filled($customName) ? $customName : (string) $depart->name,
                    'trajet_label' => $trajet->public_name ?? $trajet->name,
                    'special_ticket_price' => $chosenDeparts->get($depart->id)?->pivot->special_ticket_price,
                    'paid_tickets_count' => (int) ($paidTicketsCountByDepartId[$depart->id] ?? 0),
                ];
            })
            ->sortBy(fn (array $plannedDepart) => $plannedDepart['depart']->date)
            ->values();
    }
}
