<?php

namespace App\Services;

use App\Models\Bus;
use App\Models\BusSeat;
use App\Models\Seat;
use App\Models\Trajet;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Throwable;

class BusService
{
    /**
     * Buses of the non-cancelled départs whose date falls in the period, optionally on a single trajet.
     */
    public function countBuses(CarbonInterface $periodStart, CarbonInterface $periodEnd, ?Trajet $trajet = null): int
    {
        return Bus::query()
            ->whereHas('depart', function (Builder $departs) use ($periodStart, $periodEnd, $trajet): void {
                $departs->whereBetween('date', [$periodStart, $periodEnd])
                    ->when($trajet, fn (Builder $trajetDeparts) => $trajetDeparts->where('trajet_id', $trajet->id));
            })
            ->count();
    }

    /**
     * Fetches every seat marked as booked (either via the `booked` flag or a
     * lingering `booked_at` timestamp) that has no active booking attached
     * to it, and frees them one by one using BusSeat::freeSeat().
     *
     * @throws Throwable
     */
    public function freeAllBusSeatsRegardlessOfBus(): void
    {
        $this->freeBookedSeatsWithoutActiveBooking(BusSeat::query());
    }

    /**
     * Same as freeAllBusSeatsRegardlessOfBus() but scoped to the seats of a single bus.
     *
     * @throws Throwable
     */
    public function freeBusSeats(Bus $bus): void
    {
        $this->freeBookedSeatsWithoutActiveBooking($bus->seats());
    }

    /**
     * @throws Throwable
     */
    private function freeBookedSeatsWithoutActiveBooking(Builder|HasMany $query): void
    {
        DB::transaction(function () use ($query) {
            $query->where(function ($query) {
                $query->where('booked', true)
                    ->orWhereNotNull('booked_at');
            })
                ->whereNotExists(function ($query) {
                    $query->select('id')
                        ->from('bookings')
                        ->whereColumn('bookings.seat_id', 'bus_seats.id')
                        ->whereNull('bookings.deleted_at');
                })
                ->get()
                ->each(function (BusSeat $busSeat) {
                    $busSeat->freeSeat();
                    $busSeat->save();
                });
        });
    }

    /**
     * Adds seats to, or removes seats from, a bus whose vehicle changed. Positive $seatCountDelta adds the
     * next seat numbers missing from the bus (57 seats + 2 gives 58 and 59); negative removes the highest
     * numbered seats that are free, skipping any with an active booking or marked as booked.
     *
     * Afterwards nombre_place matches the real number of seats, a closed bus that has room again is
     * reopened, and the operations manager is alerted when a single ticket is left to sell.
     *
     * @return array{addedOrRemovedSeatNumbers: array<int, int>, newSeatCount: int, wasReopened: bool}
     *
     * @throws DomainException When the change is zero, or the seat catalogue / free seats cannot cover it.
     */
    public function adjustSeatCount(Bus $bus, int $seatCountDelta): array
    {
        if ($seatCountDelta === 0) {
            throw new DomainException('Indiquez un nombre de sièges différent de zéro.');
        }

        $wasReopened = false;

        $changedSeatNumbers = DB::transaction(function () use ($bus, $seatCountDelta, &$wasReopened): array {
            $bus = Bus::query()->lockForUpdate()->findOrFail($bus->id);

            $changedSeatNumbers = $seatCountDelta > 0
                ? $this->addSeatsToBus($bus, $seatCountDelta)
                : $this->removeSeatsFromBus($bus, abs($seatCountDelta));

            $bus->nombre_place = $bus->seats()->count();

            if ($bus->closed && $bus->numberOfTicketsSold() < $bus->nombre_place) {
                $bus->open();
                $wasReopened = true;
            }

            $bus->save();

            return $changedSeatNumbers;
        });

        $bus->refresh();
        $this->notifyIfOneSeatIsLeft($bus);

        return [
            'addedOrRemovedSeatNumbers' => $changedSeatNumbers,
            'newSeatCount' => (int) $bus->nombre_place,
            'wasReopened' => $wasReopened,
        ];
    }

    /**
     * @return array<int, int> Numbers of the seats added.
     */
    private function addSeatsToBus(Bus $bus, int $numberOfSeatsToAdd): array
    {
        $seatsToAdd = Seat::query()
            ->whereNotIn('id', $bus->seats()->select('seat_id'))
            ->orderBy('number')
            ->limit($numberOfSeatsToAdd)
            ->get();

        if ($seatsToAdd->count() < $numberOfSeatsToAdd) {
            throw new DomainException('Il n\'y a pas assez de sièges disponibles pour en ajouter '.$numberOfSeatsToAdd.'.');
        }

        $bus->seats()->createMany(
            $seatsToAdd->map(fn (Seat $seat): array => [
                'seat_id' => $seat->id,
                'booked' => false,
                'price' => $bus->ticket_price,
            ])->all()
        );

        return $seatsToAdd->pluck('number')->map(fn ($number): int => (int) $number)->all();
    }

    /**
     * @return array<int, int> Numbers of the seats removed.
     */
    private function removeSeatsFromBus(Bus $bus, int $numberOfSeatsToRemove): array
    {
        $removableBusSeats = $bus->seats()
            ->join('seats', 'seats.id', '=', 'bus_seats.seat_id')
            ->where('bus_seats.booked', false)
            ->whereNotExists(function ($query): void {
                $query->select('id')
                    ->from('bookings')
                    ->whereColumn('bookings.seat_id', 'bus_seats.id')
                    ->whereNull('bookings.deleted_at');
            })
            ->orderByDesc('seats.number')
            ->limit($numberOfSeatsToRemove)
            ->get(['bus_seats.*', 'seats.number as seat_number']);

        if ($removableBusSeats->count() < $numberOfSeatsToRemove) {
            throw new DomainException('Seulement '.$removableBusSeats->count().' siège(s) libre(s) peuvent être retirés (les sièges réservés sont conservés).');
        }

        BusSeat::query()->whereIn('id', $removableBusSeats->pluck('id'))->delete();

        return $removableBusSeats->pluck('seat_number')->map(fn ($number): int => (int) $number)->all();
    }

    /**
     * Same alert as when a sale leaves one seat: texts the operations manager and dispatch.
     */
    private function notifyIfOneSeatIsLeft(Bus $bus): void
    {
        if ($bus->nombre_place - $bus->numberOfTicketsSold() !== 1) {
            return;
        }

        try {
            app(NotificationService::class)->notifyOneSeatLeft(
                'Le bus '.$bus->full_name.' est arrivé à '.$bus->numberOfTicketsSold().', il reste 1 place.'
            );
        } catch (Throwable) {
            // The seat change is already saved; a failed SMS must not make it look failed.
        }
    }
}
