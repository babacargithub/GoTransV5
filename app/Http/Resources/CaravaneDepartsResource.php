<?php

namespace App\Http\Resources;

use App\Models\Bus;
use App\Models\Depart;
use App\Models\PromotionalMessage;
use App\Models\Trajet;
use App\Models\Vehicule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * Lean payload for the public website caravane page (resources/views/website/caravanes/show.blade.php).
 *
 * The mobile app's {@see MobileTrajetDepartsResource} carries per-bus point départs, destinations,
 * attachments and discount fields the website never renders, and resolves them with a query per bus
 * (hundreds of queries on a busy trajet). This resource returns only the fields the caravane page
 * uses and eager-loads everything it needs in 3 queries (départs + buses + one shared promo table) plus a handful for pickup points and times,
 * while reusing the same bus-selection rule ({@see Depart::getBusesForBooking()}). Each bus's pickup
 * points and times come from {@see Bus::pointDepartsWithSchedules()}, fed by relations eager-loaded here.
 *
 * @property-read Trajet $resource
 */
class CaravaneDepartsResource extends JsonResource
{
    /**
     * @return array{departs: list<array<string, mixed>>}
     */
    public function toArray(Request $request): array
    {
        // On an amicale's site: only the départs it chose (if it chose any for this trajet), under its own names.
        $amicale = $request->attributes->get('amicale');
        $chosenDeparts = $amicale?->chosenDepartsOfTrajet($this->resource);
        $upcomingDeparts = $this->loadUpcomingDeparts($chosenDeparts?->keys()->all() ?? []);
        if ($amicale !== null) {
            $upcomingDeparts = $upcomingDeparts->filter(fn (Depart $depart): bool => $amicale->offersDepart($depart, $chosenDeparts))->values();
        }
        $promotionalMessages = PromotionalMessage::all();

        // Every vehicle type present on this trajet's buses, id-ordered — the only vehicles
        // Depart::getBusesForBooking() can match, so deriving them here avoids a Vehicule::all() query.
        $availableVehicules = $upcomingDeparts
            ->pluck('buses')->flatten(1)
            ->pluck('vehicule')->filter()
            ->unique('id')->sortBy('id')->values();

        return [
            'departs' => $upcomingDeparts->map(function (Depart $depart) use ($promotionalMessages, $availableVehicules, $chosenDeparts) {
                $bookableBuses = $this->resolveBookableBuses($depart, $availableVehicules);
                $specialTicketPrice = $chosenDeparts?->get($depart->id)?->pivot->special_ticket_price;
                $promotionalMessage = $promotionalMessages->first(
                    fn (PromotionalMessage $message) => in_array($depart->id, $message->depart_ids ?? [])
                );

                return [
                    'id' => $depart->id,
                    'name' => $this->displayedName($depart, $chosenDeparts),
                    'date' => $depart->date->format('Y-m-d H:i:s'),
                    // No `is_closed`/`full` fields: a full or closed départ/bus stays bookable on
                    // the website — the backend puts the customer on the waiting list instead of
                    // rejecting them outright (see StudentBooking's docblock). Only a départ that
                    // has already left ("is_passed") is a hard block, so that's the only
                    // availability flag the UI needs.
                    'is_passed' => $depart->isPassed(),
                    'ticket_price' => $specialTicketPrice ?? $bookableBuses->first()?->ticket_price,
                    'show_promotional_message' => $promotionalMessage !== null && ! $promotionalMessage->paused,
                    'promotional_message' => $promotionalMessage?->message,
                    'buses' => $bookableBuses->map(fn (Bus $bus) => [
                        'id' => $bus->id,
                        'name' => $bus->vehicule?->name ?? 'Bus ordinaire',
                        'climatise' => (bool) $bus->vehicule?->climatise,
                        'ticket_price' => $specialTicketPrice ?? $bus->ticket_price,
                        'point_departs' => $bus->pointDepartsWithSchedules(include_arret_bus: true)->values()->all(),
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Upcoming départs visible to customers, with their buses + each bus's vehicle and a
     * `has_available_seat` flag (an EXISTS probe, cheaper than counting) so {@see Bus::isFull()}
     * needs no per-bus query. That flag isn't exposed in the output (see toArray()) — it's still
     * loaded because {@see Depart::getBusesForBooking()} calls isFull() internally to prefer an
     * open bus when several share the same vehicle type.
     *
     * @return EloquentCollection<int, Depart>
     */
    /**
     * @param  array<int, int>  $amicaleChosenDepartIds  the départs the amicale of the current site was given: only these amicale-only départs are loaded
     */
    private function loadUpcomingDeparts(array $amicaleChosenDepartIds = []): EloquentCollection
    {
        $departs = $this->resource->departs()
            ->where('date', '>=', now())
            ->where(fn ($visibleDeparts) => $visibleDeparts
                ->whereIn('visibilite', [Depart::VISIBILITE_ALL_CUSTOMERS, Depart::VISIBILITE_ST_CUSTOMERS_ONLY])
                ->orWhere(fn ($amicaleOnlyDeparts) => $amicaleOnlyDeparts
                    ->where('visibilite', Depart::VISIBILITE_AMICALE_ONLY)
                    ->whereIn('id', $amicaleChosenDepartIds)))
            ->orderBy('date')
            ->with(['heuresDeparts', 'buses' => fn ($query) => $query->with(['vehicule', 'itinerary', 'heuresDeparts', 'pointDeparts.pointDep'])->withExists([
                'seats as has_available_seat' => fn ($seatsQuery) => $seatsQuery->whereNotExists(
                    fn ($bookingQuery) => $bookingQuery->select('id')
                        ->from('bookings')
                        ->whereColumn('bookings.seat_id', 'bus_seats.id')
                        ->whereNull('bookings.deleted_at')
                ),
            ])])
            ->get();

        // Point each loaded bus back at its départ so Bus::isClosed() reads $bus->depart->closed
        // from memory instead of lazy-loading the départ again.
        $departs->each(fn (Depart $depart) => $depart->buses->each->setRelation('depart', $depart));

        return $departs;
    }

    /**
     * @param  EloquentCollection<int, Depart>|null  $chosenDeparts  the amicale's chosen départs of this trajet, if on an amicale's site
     */
    private function displayedName(Depart $depart, ?EloquentCollection $chosenDeparts): string
    {
        $customName = $chosenDeparts?->get($depart->id)?->pivot->custom_name;

        return filled($customName) ? $customName : (string) $depart->name;
    }

    /**
     * @param  Collection<int, Vehicule>  $availableVehicules
     * @return Collection<int, Bus>
     */
    private function resolveBookableBuses(Depart $depart, Collection $availableVehicules): Collection
    {
        try {
            return $depart->getBusesForBooking($availableVehicules);
        } catch (ModelNotFoundException) {
            return new Collection;
        }
    }
}
