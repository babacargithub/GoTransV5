<?php

namespace App\Http\Controllers;

use App\Enums\PermissionName;
use App\Http\Resources\BookingForExportResource;
use App\Http\Resources\BookingResource;
use App\Http\Resources\DepartResource;
use App\Models\Booking;
use App\Models\Bus;
use App\Models\BusSeat;
use App\Models\Depart;
use App\Models\Event;
use App\Models\HeureDepart;
use App\Models\Horaire;
use App\Models\PointDep;
use App\Models\PointDepBus;
use App\Models\Seat;
use App\Models\Trajet;
use App\Models\User;
use App\Models\Vehicule;
use App\Models\WaitingCustomer;
use App\Services\WaitingCustomerService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class DepartController extends Controller
{
    /**
     * Display a listing of the resource for the legacy JSON API.
     *
     * The Livewire/Flux back office renders the same resource through the
     * App\Livewire\BackOffice\DepartList full-page component instead.
     */
    public function index()
    {
        $upcomingDeparts = Depart::where('date', '>', now())
            ->with(['trajet', 'buses' => fn ($buses) => $buses->withDepartListCounts()])
            ->get();

        return DepartResource::collection($upcomingDeparts);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        PermissionName::CreateDeparts->authorizeForCurrentUser();

        // request payload looks like this

        $validated = $request->validate([
            'departs' => 'required|array',
            'departs.*.name' => 'required|string',
            'departs.*.date' => 'required|date',
            'departs.*.event_id' => 'nullable|integer|exists:events,id',
            'departs.*.trajet_id' => 'required|integer|exists:trajets,id',
            'departs.*.type_of_bus_to_create' => 'required|string',
            'departs.*.visibilite' => 'required|integer',
            'departs.*.bus' => 'array',
            'departs.*.bus.name' => 'required|string',
            'departs.*.bus.ticket_price' => 'required|numeric',
            'departs.*.bus.gp_ticket_price' => 'required|numeric',
            'departs.*.bus.nombre_place' => 'required|integer',
            'departs.*.bus.vehicule_id' => 'required|integer|exists:vehicules,id',
            'departs.*.bus.agent_numbers' => 'nullable|string',
            'departs.*.horaire_id' => 'required|integer|exists:horaires,id',
            'departs.*.time' => 'nullable|date_format:H:i',
            'departs.*.bus.itinerary_id' => 'nullable|integer|exists:itineraries,id',
            'departs.*.bus_stop_schedules' => 'nullable|array',
            'departs.*.bus_stop_schedules.*.point_dep_id' => 'required|integer|exists:point_deps,id',
            'departs.*.bus_stop_schedules.*.arret_bus' => 'required|string',
            'departs.*.bus_stop_schedules.*.heure_depart' => 'required|date_format:H:i',
            'departs.*.bus_stop_schedules.*.disabled' => 'boolean',
        ]);
        $departs = [];
        foreach ($validated['departs'] as $depart) {
            $departs[] = new Depart([
                'name' => $depart['name'],
                'date' => $depart['date'],
                'event_id' => Event::orderByDesc('date_end')->limit(1)->firstOrFail()->id,
                'trajet_id' => $depart['trajet_id'],
                'visibilite' => $depart['visibilite'],
                'horaire_id' => $depart['horaire_id'],
                'closed' => false,
                'canceled' => false,
                'locked' => false,
            ]);
        }
        $busInformation = $validated['departs'][0]['bus'];
        $departureTimeOverride = $validated['departs'][0]['time'] ?? null;
        $busStopScheduleOverrides = $validated['departs'][0]['bus_stop_schedules'] ?? null;
        DB::transaction(function () use ($departs, $busInformation, $departureTimeOverride, $busStopScheduleOverrides) {

            foreach ($departs as $depart) {
                $defaultBus = new Bus($busInformation);
                /** @var $depart Depart */
                // create seats for bus
                $date = $depart->date;
                $depart->date = $departureTimeOverride !== null
                    ? $date->setTimeFromTimeString($departureTimeOverride)
                    : $date->setTime($depart->horaire->bus_leave_time->hour, $depart->horaire->bus_leave_time->minute);
                $depart->created_by = User::requiredLoggedInUser()->username;
                $depart->save();
                $defaultBus->closed = false;
                $defaultBus->itinerary_id = $busInformation['itinerary_id'] ?? (
                    $depart->trajet->id == Trajet::DAKAR_UGB && $defaultBus->climatise ? 1 : null
                );
                $depart->buses()->save($defaultBus);
                $busSeats = $this->generateBusSeats($defaultBus);
                $defaultBus->seats()->createMany($busSeats->toArray());
                $busStopSchedules = $busStopScheduleOverrides !== null
                    ? $this->buildBusStopSchedulesFromOverrides($depart, $defaultBus, $busStopScheduleOverrides)
                    : $this->generateDefaultBusStopSchedules($depart, $defaultBus, Horaire::findOrFail($depart->horaire_id));
                $depart->heuresDeparts()->createMany($busStopSchedules->toArray());

            }
        });

        return response()->json($departs, Response::HTTP_CREATED);
    }

    /**
     * Display the specified resource.
     */
    public function show(Depart $depart)
    {
        //

        return $depart;
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Depart $depart)
    {
        PermissionName::UpdateDeparts->authorizeForCurrentUser();

        $validated = $request->validate([
            'name' => 'string',
            'date' => 'date',
            'horaire_id' => 'integer|exists:horaires,id',
            'event_id' => 'integer|exists:events,id',
            'visibilite' => 'integer',
        ]);

        $depart->update($validated);

        return response()->json($depart);

    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Depart $depart)
    {
        PermissionName::CancelDeparts->authorizeForCurrentUser();

        return $this->cancelDepart($depart);
    }

    public function addBusToDepart(Depart $depart, Request $request)
    {
        PermissionName::CreateBus->authorizeForCurrentUser();

        $validated = $request->validate([
            'name' => 'required|string',
            'ticket_price' => 'required|numeric',
            'nombre_place' => 'required|integer',
            'vehicule_id' => 'required|integer|exists:vehicules,id',
            'gp_ticket_price' => 'nullable|numeric',
            'itinerary_id' => 'nullable|integer',
            'agent_numbers' => 'nullable|string',
            'visibilite' => 'nullable|integer',
        ]);
        // validate name bus is unique for depart
        if ($depart->buses()->where('name', $validated['name'])->exists()) {
            return response()->json(['message' => 'Un bus avec le même nom est déja crée !'],
                Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $bus = new Bus($validated);
        DB::transaction(function () use ($depart, $bus) {

            $bus->closed = false;

            $depart->buses()->save($bus);
            if ($bus->vehicule_id != Vehicule::where('default', true)->firstOrFail()->id) {
                $point_departs_ids = [2, 16, 17, 39];
                foreach ($point_departs_ids as $id) {
                    $pointDepBus = new PointDepBus(['bus_id' => $bus->id, 'point_dep_id' => $id]);
                    $pointDepBus->save();
                }

            }
            $busSeats = $this->generateBusSeats($bus);
            $bus->seats()->createMany($busSeats->toArray());
            $bus->refresh();
            $busStopSchedules = $this->generateDefaultBusStopSchedules($depart, $bus, Horaire::findOrFail($depart->horaire_id));
            $bus->heuresDeparts()->createMany($busStopSchedules->toArray());

        });

        return response()->json($bus, Response::HTTP_CREATED);

    }

    public function bookingGroupingsCount(Depart $depart, Request $request)
    {

        // count bookings of each point depart
        $query = Booking::where('depart_id', $depart->id)
            ->join('point_deps', 'bookings.point_dep_id', '=', 'point_deps.id')
            ->whereNotNull('ticket_id');

        // Apply bus_id filter only if the query parameter is present
        if ($request->has('bus_id')) {
            $query->where('bookings.bus_id', $request->bus_id);
        }

        // Complete the query with grouping, ordering, and selection
        $groupingsCount = $query->selectRaw('point_deps.name as name, COUNT(bookings.id) as bookingsCount')
            ->groupBy('point_deps.id', 'point_deps.name')
            ->orderBy('point_deps.id')
            ->get();

        return response()->json($groupingsCount);

    }

    public function busStopSchedules(Depart $depart, Request $request)
    {
        // get all heures departs and point departs
        $bus = Bus::find($request->bus_id);

        $query = $bus != null ? $bus->heuresDeparts() : $depart->heuresDeparts();

        $query
            ->join('point_deps', 'heure_departs.point_dep_id', '=', 'point_deps.id')
            ->where('point_deps.disabled', false)
            ->select('heure_departs.*', 'point_deps.position')
            ->orderBy('point_deps.position');

        $busStopSchedules = $query->get();

        return response()->json($busStopSchedules->map(function (HeureDepart $busStopSchedule) {
            return [
                'id' => $busStopSchedule->id,
                'pointDep' => $busStopSchedule->pointDep->name,
                'rendezVousPoint' => $busStopSchedule->arretBus,
                'rendezVousSchedule' => $busStopSchedule->heureDepart->format('H:i'),
                'disabled' => $busStopSchedule->disabled,
            ];
        }));

    }

    public function updateBusStopSchedules(Depart $depart, Request $request)
    {
        PermissionName::UpdateSchedules->authorizeForCurrentUser();

        $validated = $request->validate([
            'busStopSchedules' => 'required|array',
            'busStopSchedules.*.id' => 'required|integer|exists:heure_departs,id',
            'busStopSchedules.*.pointDep' => 'required|string',
            'busStopSchedules.*.rendezVousPoint' => 'required|string',
            'busStopSchedules.*.rendezVousSchedule' => 'required|date_format:H:i',
            'busStopSchedules.*.disabled' => 'boolean',
        ]);
        $busStopSchedules = collect($validated['busStopSchedules'])
            ->map(function ($busStopSchedule) {
                $data = [
                    'id' => $busStopSchedule['id'],
                    'heureDepart' => $busStopSchedule['rendezVousSchedule'],
                    'arretBus' => $busStopSchedule['rendezVousPoint'],

                ];
                if (isset($busStopSchedule['disabled'])) {
                    $data['disabled'] = $busStopSchedule['disabled'];
                }

                return $data;
            })->toArray();
        DB::transaction(function () use ($busStopSchedules) {
            foreach ($busStopSchedules as $busStopSchedule) {
                HeureDepart::where('id', $busStopSchedule['id'])
                    ->update([
                        'heureDepart' => $busStopSchedule['heureDepart'],
                        'arretBus' => $busStopSchedule['arretBus'],
                        'disabled' => $busStopSchedule['disabled'] ?? false,
                    ]);
            }
        });
    }

    public function bookingsForNotification(Depart $depart)
    {

        $bookings = $depart->bookings->map(function (Booking $booking) {
            return [
                'id' => $booking->id,
                'client' => $booking->customer->nom,
                'clientShort' => $booking->customer->shortName,
                'phoneNumber' => $booking->customer->phone_number,
                'pointDep' => $booking->point_dep->name,
                'destination' => $booking->destination->name,
                'bus' => $booking->bus?->name,
                'schedule' => $booking->formatted_schedule,
                'formattedSchedule' => $booking->formatted_schedule,
                'rendezVousPoint' => $booking->point_dep->arret_bus,
                'seatNumber' => $booking->seat_number,
                'ticketSoldBy' => $booking->ticket?->soldBy,
                'hasSeat' => $booking->seat_id != null,
                'hasTicket' => $booking->ticket_id != null,
            ];
        });

        return response()->json([
            'depart' => $depart->name,
            'bookings' => $bookings,
            'buses' => $depart->buses->map(fn ($bus) => $bus->name),
            'destinations' => $depart->trajet->destinations->map(fn ($destination) => $destination->name),
            'pointDeparts' => $depart->trajet->pointDeps->map(fn (PointDep $pointDep) => $pointDep->name),

        ]);

    }

    public function ticketSales(Depart $depart)
    {
        //  Select ticket sales for depart and group by soldBy
        $ticketSales = Booking::countedInTicketSales()
            ->where('bookings.depart_id', $depart->id)
            ->whereNotNull('ticket_id')
            ->join('tickets', 'bookings.ticket_id', '=', 'tickets.id')
            ->selectRaw('tickets.soldBy as soldBy, SUM(tickets.received_amount) as total')
            ->groupBy('tickets.soldBy')
            ->get();

        return response()->json($ticketSales);

    }

    public function cancelDepart(Depart $depart)
    {
        PermissionName::CancelDeparts->authorizeForCurrentUser();

        // cancel depart
        if ($depart->bookings()->count() > 0) {
            $depart->cancel();
            $depart->save();

            return response()->noContent();
        } else {
            DB::transaction(function () use ($depart) {
                $depart->heuresDeparts()->delete();
                BusSeat::whereIn('bus_id', $depart->buses->pluck('id'))->delete();
                $depart->buses()->delete();
                $depart->delete();
            });

        }

        return response()->noContent();

    }

    public function generateBusSeats(Bus $bus): Collection
    {
        $seats = Seat::limit($bus->vehicule != null ? $bus->vehicule->nombre_place : $bus->nombre_place)
            ->orderBy('number')
            ->get();

        // transform seats to bus seats
        return $seats->map(function (Seat $seat) use ($bus) {
            return new BusSeat([
                'seat_id' => $seat->id,
                'booked' => false,
                'price' => $bus->ticket_price,
            ]);
        });
    }

    public function bookingsCount()
    {
        $data = [];
        $departs = Depart::where('date', '>', now())
            ->with(['trajet', 'buses' => fn ($buses) => $buses->withBookingStatsCounts()])
            ->get();
        foreach ($departs as $depart) {
            $buses = $depart->buses;
            $busData = [];
            foreach ($buses as $bus) {
                $bookingsCount = $bus->numberOfBookings();
                $bookedSeatsCount = $bus->numberOfSeatsMarkedBooked();
                $ticketsSoldCount = $bus->numberOfTicketsSold();
                $hasSeatsLeft = $bookedSeatsCount < $bus->nombre_place;
                $busData[] = [
                    'id' => $bus->id,
                    'bus' => $bus->name,
                    'name' => $bus->name,
                    'bookingsCount' => $bookingsCount,
                    'bookedSeatsCount' => $bookedSeatsCount,
                    'ticketsSoldCount' => $ticketsSoldCount,
                    'closed' => $bus->closed,
                    'shouldShowSeatNumbers' => $bus->should_show_seat_numbers,
                    'hasSeatsLeft' => $hasSeatsLeft,
                ];
            }
            $data[] = [
                'depart' => $depart->trajet->code.'-'.$depart->name,
                'buses' => $busData,
            ];
        }

        return response()->json($data);

    }

    public function bookings(Depart $depart)
    {
        return response()->json(BookingResource::collection($depart->bookings));

    }

    public function bookingsForExport(Depart $depart, Request $request)
    {
        $query = $depart->bookings()->getQuery();
        $query = Booking::bookingsOrdererByTrajet($depart->trajet, $query);
        $bookings = $query->with(['seat.seat', 'customer.tags', 'point_dep', 'ticket'])->get();

        if ($request->routeIs('back-office.*')) {
            return $this->filteredBookingsExportResponse(
                $bookings,
                $request,
                'Réservations — '.$depart->identifier(with_trajet_prefix: true),
                [
                    'Départ : '.$depart->identifier(with_trajet_prefix: true),
                    'Date : '.$depart->date->translatedFormat('d F Y à H:i'),
                ],
                'reservations-depart-'.$depart->identifier(with_trajet_prefix: true),
            );
        }

        return response()->json(BookingForExportResource::collection($bookings));

    }

    /**
     * Waiting list of a départ in the formats chosen by the `format` query value:
     * - "pdf" (default): printable page (browser print dialog -> "Enregistrer au format PDF"), same approach as the
     *   bookings export since no server-side PDF library is installed;
     * - "text": plain-text file, one customer per line.
     * The third option, "Format de contact", is the in-dialog copyable phone list (see ContactExportService).
     */
    public function waitingCustomersExport(Depart $depart, Request $request, WaitingCustomerService $waitingCustomerService): Response
    {
        $departLabel = $depart->identifier(with_trajet_prefix: true);
        $departDateLabel = $depart->date->translatedFormat('d F Y à H:i');
        $waitingCustomerRows = $waitingCustomerService->waitingCustomerRowsForDepart($depart->id);
        $fileNameWithoutExtension = Str::slug('liste-attente-'.$departLabel);

        if ($request->query('format') === 'text') {
            $textLines = [
                "Liste d'attente — ".$departLabel,
                'Date : '.$departDateLabel,
                count($waitingCustomerRows).' client(s) en attente',
                '',
            ];
            foreach ($waitingCustomerRows as $waitingCustomerRow) {
                $textLines[] = implode(' | ', [
                    $waitingCustomerRow['fullName'],
                    $waitingCustomerRow['phoneNumber'] ?? '—',
                    $waitingCustomerRow['busName'] ?? '—',
                    $waitingCustomerRow['reasonLabel'] ?? '—',
                    $waitingCustomerRow['bookedAt'],
                ]);
            }

            return response(implode("\n", $textLines)."\n")
                ->header('Content-Type', 'text/plain; charset=UTF-8')
                ->header('Content-Disposition', 'attachment; filename="'.$fileNameWithoutExtension.'.txt"');
        }

        return response(view('back-office.exports.waiting-customers', [
            'documentTitle' => 'Liste d\'attente — '.$departLabel,
            'headerLines' => [
                'Départ : '.$departLabel,
                'Date : '.$departDateLabel,
            ],
            'waitingCustomerRows' => $waitingCustomerRows,
            'downloadFileName' => $fileNameWithoutExtension.'.pdf',
        ])->render())->header('Content-Type', 'text/html; charset=UTF-8');
    }

    public function getDataForDepartCreation()
    {
        return response()->json([
            'events' => Event::orderByDesc('date_end')->limit(1)->get(),
            'trajets' => Trajet::all(),
            'horaires' => Horaire::all(),
            'vehicules' => Vehicule::all(),
        ]);

    }

    public function getAutresDeparts()
    {
        $event = Event::orderByDesc('date_end')->firstOrFail();
        $departs = Depart::where('event_id', $event->id)
            ->where('date', '<', now())
            ->orderByDesc('date')
            ->limit(30)
            ->get();

        return response()->json(DepartResource::collection($departs));

    }

    public function waitingCustomers(Depart $depart)
    {
        $customers = $depart->waitingCustomers()->get()
            ->map(function (WaitingCustomer $waitingCustomer) {
                return [
                    'id' => $waitingCustomer->customer->id,
                    'full_name' => $waitingCustomer->customer->full_name,
                    'phone_umber' => $waitingCustomer->customer->phone_number,
                    'created_at' => $waitingCustomer->created_at->format('d/m/Y H:i'),
                ];
            });

        return response()->json($customers);

    }

    /**
     * Lists a depart's trajet's point deps and destinations (id + name), used by the admin
     * "edit booking" form to populate the point de départ / destination dropdowns with real ids.
     */
    public function pointDepsAndDestinations(Depart $depart)
    {
        $trajet = $depart->trajet;

        return response()->json([
            'point_deps' => $trajet->pointDeps()->get(['id', 'name']),
            'destinations' => $trajet->destinations()->get(['id', 'name']),
        ]);
    }

    /**
     * @param  array<int, array{point_dep_id: int, arret_bus: string, heure_depart: string, disabled?: bool}>  $busStopScheduleOverrides
     */
    private function buildBusStopSchedulesFromOverrides(Depart $depart, Bus $bus, array $busStopScheduleOverrides)
    {
        return collect($busStopScheduleOverrides)->map(fn (array $override) => new HeureDepart([
            'depart_id' => $depart->id,
            'bus_id' => $bus->id,
            'point_dep_id' => $override['point_dep_id'],
            'heureDepart' => $override['heure_depart'],
            'arretBus' => $override['arret_bus'],
            'disabled' => $override['disabled'] ?? false,
        ]));
    }

    private function generateDefaultBusStopSchedules(Depart $depart, Bus $bus, Horaire $horaire)
    {
        $busStopSchedules = [];
        $pointDeps = $depart->trajet->pointDeps->where('disabled', false);
        foreach ($pointDeps as $pointDep) {
            $heure_point_dep = $this->determineHeureDepartForPointDepartBasedOnHoraire($horaire, $pointDep);

            $busStopSchedules[] = new HeureDepart([
                'depart_id' => $depart->id,
                'bus_id' => $bus->id,
                'point_dep_id' => $pointDep->id,
                'heureDepart' => $heure_point_dep,
                'arretBus' => $pointDep->arret_bus,
            ]);
        }

        return collect($busStopSchedules);
    }

    public function upcomingDepartsForMessenger()
    {
        $departs = Depart::with(['trajet', 'horaire', 'buses', 'heuresDeparts.pointDep'])
            ->notPassed()
            ->where('visibilite', 1)
            ->orderByDESC('date')
            ->get()
            ->map(function ($depart) {
                return [
                    'id' => $depart->id,
                    'name' => $depart->name,
                    'date' => $depart->date->format('Y-m-d H:i'),
                    'trajet' => $depart->trajet->name,
                    'is_full' => $depart->isFull(),
                    'is_closed' => $depart->isClosed(),
                ];
            });

        return response()->json($departs);
    }

    public function addPointDepsSchedulesForBus(Bus $bus)
    {
        PermissionName::UpdateSchedules->authorizeForCurrentUser();

        $depart = $bus->depart;
        $pointDeps = PointDep::where('trajet_id', $bus->depart->trajet_id)
            ->where('disabled', false)
            ->orderBy('position')
            ->get();
        $busStopSchedules = [];
        foreach ($pointDeps as $pointDep) {
            if (! $bus->heuresDeparts()->where('point_dep_id', $pointDep->id)->exists()) {
                $busStopSchedules[] = new HeureDepart([
                    'bus_id' => $bus->id,
                    'depart_id' => $depart->id,
                    'point_dep_id' => $pointDep->id,
                    'heureDepart' => $this->determineHeureDepartForPointDepartBasedOnHoraire($depart->horaire, $pointDep),
                    'arretBus' => $pointDep->arret_bus,
                ]);
            }
        }
        $bus->heuresDeparts()->saveMany($busStopSchedules);

        return response()->json($busStopSchedules);

    }

    public function determineHeureDepartForPointDepartBasedOnHoraire(Horaire $horaire, mixed $pointDep): mixed
    {
        if ($horaire->periode == Horaire::PERIODE_MATIN) {
            $heure_point_dep = $pointDep->heure_point_dep;
        } elseif ($horaire->periode == Horaire::PERIODE_APRES_MIDI) {
            $heure_point_dep = $pointDep->heure_point_dep_soir;
        } elseif ($horaire->periode == Horaire::PERIODE_NUIT) {
            $heure_point_dep = $pointDep->heure_point_dep_soir->addHours(11);
        } else {
            throw new HttpResponseException(response()->json(['message' => Horaire::PERIODE_NUIT.' '
                .$horaire->periode.' Horaire non pris en charge'],
                Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $heure_point_dep;
    }
}
