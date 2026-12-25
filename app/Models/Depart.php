<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

/**
 * @property bool $closed
 */
class Depart extends Model
{
    //
    const VISIBILITE_ALL_CUSTOMERS = 1;

    const VISIBILITE_GP_CUSTOMERS_ONLY = 2;

    const VISIBILITE_ST_CUSTOMERS_ONLY = 3;

    const VISIBILITE_STAFF_ONLY = 4;

    /** Only offered on the website of the amicales that were given the départ, never on the main site or the mobile app. */
    const VISIBILITE_AMICALE_ONLY = 5;

    protected $fillable = [
        'name',
        'date',
        'horaire_id',
        'trajet_id',
        'event_id',
        'closed',
        'locked',
        'visibilite',
        'deleted_at',
        'canceled',
        'canceled_at',
        'canceled_by',
        'created_by',
        'updated_by',
        'created_at',
        'updated_at',
        'allows_seat_selection',
        'should_show_seat_numbers',
        'arrived_at',
        'arrived_marked_by',
        'feedback_conclusion',

    ];

    // add a scope to filter departs only that are not passed
    public function scopeNotPassed($query)
    {
        return $query->where('date', '>=', now());
    }

    public function isAmicaleOnly(): bool
    {
        return (int) $this->visibilite === self::VISIBILITE_AMICALE_ONLY;
    }

    public function trajet(): BelongsTo
    {
        return $this->belongsTo(Trajet::class);
    }

    public function horaire(): BelongsTo
    {
        return $this->belongsTo(Horaire::class);
    }

    protected $casts = [
        'date' => 'datetime',
        'closed' => 'boolean',
        'locked' => 'boolean',
        'arrived_at' => 'datetime',
        'shouldShowSeatNumbers' => 'boolean',
    ];

    /** @noinspection PhpUnused */
    public function getIsPassedAttribute(): bool
    {
        return $this->date->isPast();
    }

    public function buses(): HasMany
    {
        return $this->hasMany(Bus::class);

    }

    /** @noinspection PhpUnused */
    public function hasEnoughSeatsForBookings(int $numberOfBookings): bool
    {
        // uses a function to check if there is at least one bus with enough seats
        return $this->buses->some(fn (Bus $bus) => $bus->seatsLeft() >= $numberOfBookings);

    }

    public function isPassed(): bool
    {
        return $this->date->isPast();

    }

    public function heuresDeparts(): HasMany
    {
        return $this->hasMany(HeureDepart::class);
    }

    public function bookings(): HasManyThrough
    {
        return $this->hasManyThrough(Booking::class, Bus::class);
    }

    public function feedbacks(): HasMany
    {
        return $this->hasMany(DepartFeedback::class);
    }

    public function hasArrived(): bool
    {
        return $this->arrived_at !== null;
    }

    public function costReport(): HasOne
    {
        return $this->hasOne(DepartCostReport::class);
    }

    /**
     * Ticket sales amount (FCFA) of each bus of the départ, keyed by bus id; buses with no sold ticket are absent.
     * Same rule as DepartController@ticketSales: only bookings holding a ticket count.
     *
     * @return array<int, int>
     */
    public function ticketSalesAmountByBusId(): array
    {
        return Booking::query()
            ->countedInTicketSales()
            ->where('bookings.depart_id', $this->id)
            ->whereNotNull('bookings.ticket_id')
            ->join('tickets', 'bookings.ticket_id', '=', 'tickets.id')
            ->selectRaw('bookings.bus_id as bus_id, SUM(tickets.received_amount) as total')
            ->groupBy('bookings.bus_id')
            ->pluck('total', 'bus_id')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    public function cancel(): self
    {
        $this->closed = true;
        $this->locked = true;
        $this->canceled = true;
        $this->canceled_at = now();

        $this->updated_by = auth()->user()?->username;

        return $this;
    }

    // add global scope to filter out canceled departs
    protected static function booted(): void
    {
        static::addGlobalScope('notCanceled', function ($builder) {
            $builder->where(function ($query) {
                $query->where('canceled', false)->orWhereNull('canceled');
            });
            $builder->orderBy('date');
        });
    }

    public function getBusForBooking(bool $climatise = false): ?Bus
    {
        // TODO make this dynamic later
        $gpCanBookOnNonClimatise = true;
        if (! $climatise) {
            $openedBuses = $this->buses->filter(fn (Bus $bus) => ! $bus->isFull() && ! $bus->isClosed());
            if (! $openedBuses->isEmpty()) {
                return $openedBuses->first();
            }

            return $this->buses()->latest()->firstOrFail();
        } else {
            $openedBuses = $this->buses->filter(fn (Bus $bus) => ! $bus->isFull() && ! $bus->isClosed() &&
                ($bus->climatise || $gpCanBookOnNonClimatise));
            if (! $openedBuses->isEmpty()) {
                return $openedBuses->first();
            }

            return $this->buses()
                ->join('vehicules', 'vehicules.id', '=', 'buses.vehicule_id')
                ->where('vehicules.vehicule_type', '=', Vehicule::VEHICULE_TYPE_CLIMATISE)
                ->where('buses.depart_id', '=', $this->id)
                ->orderBy('buses.created_at')
                ->first();
        }

    }

    public function numberOfSeatsAvailableInAllBuses(): int
    {
        return $this->buses->sum(fn (Bus $bus) => $bus->seatsLeft());
    }

    /**
     * The buses a customer is offered when booking this départ: at most one non-air-conditioned
     * ("ordinaire") bus plus the first customer-visible bus of each vehicle type. Falls back to
     * {@see self::getBusForBooking()} when none of those criteria match.
     *
     * Shared by the mobile départ list (MobileTrajetDepartsResource) and the public website
     * caravane page (CaravaneDepartsResource). Reads the loaded `buses` collection so callers
     * that eager-load `buses` (and `buses.vehicule`) pay no extra queries per bus. Callers that
     * resolve this for many départs should pass a shared `$availableVehicules` collection so the
     * vehicle list is fetched once instead of once per départ.
     *
     * @param  Collection<int, Vehicule>|null  $availableVehicules
     * @return Collection<int, Bus>
     */
    public function getBusesForBooking(?Collection $availableVehicules = null): Collection
    {
        $availableVehicules ??= Vehicule::all();
        $customerVisibleVisibilities = [self::VISIBILITE_ALL_CUSTOMERS, self::VISIBILITE_ST_CUSTOMERS_ONLY];

        $busesForBooking = collect();

        $ordinaryBusOpenForBooking = $this->buses
            ->first(fn (Bus $bus) => $bus->vehicule_id == null && ! $bus->isFull() && ! $bus->isClosed());
        $ordinaryBus = $ordinaryBusOpenForBooking
            ?? $this->buses->first(fn (Bus $bus) => $bus->vehicule_id == null);
        if ($ordinaryBus !== null) {
            $busesForBooking->push($ordinaryBus);
        }

        foreach ($availableVehicules as $vehicule) {
            $busForVehicule = $this->buses->first(
                fn (Bus $bus) => (int) $bus->vehicule_id === (int) $vehicule->id
                    && in_array((int) $bus->visibilite, $customerVisibleVisibilities, true)
            );
            if ($busForVehicule !== null) {
                $busesForBooking->push($busForVehicule);
            }
        }

        if ($busesForBooking->isEmpty()) {
            $busesForBooking->push($this->getBusForBooking());
        }

        return $busesForBooking->values();
    }

    public function isFull(): bool
    {
        return $this->buses->every(fn (Bus $bus) => $bus->isFull());
    }

    public function isClosed(): bool
    {
        return $this->closed;

    }

    public function getClosestNextDepart(): ?Depart
    {
        return $this->trajet->departs()
            ->where('date', '>=', now())
            ->where('date', '>', $this->date)
            ->where('closed', false)
            ->whereTrajetId($this->trajet_id)
            ->orderBy('date')
            ->first();
    }

    public function waitingCustomers(): HasMany
    {
        return $this->hasMany(WaitingCustomer::class);

    }

    public function identifier($with_trajet_prefix = false): string
    {
        return ($with_trajet_prefix ? $this->trajet->name.' - ' : '').$this->name;
    }

    public function getNameAttribute(): string
    {
        if (is_request_for_gp_customers()) {
            return ucfirst($this->date->translatedFormat('l j F').
                ' '.$this->heuresDeparts()
                    ->where('point_dep_id', '=', ($this->trajet->id == 1 ? 40 : 2))
                    ->orderBy('heureDepart')
                    ->limit(1)->first()?->heureDepart?->format('H\hi'));
        }

        return $this->attributes['name'];

    }
}
