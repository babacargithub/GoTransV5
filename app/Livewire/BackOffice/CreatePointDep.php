<?php

namespace App\Livewire\BackOffice;

use App\Http\Controllers\DepartController;
use App\Http\Controllers\ItineraryController;
use App\Http\Controllers\PointDepController;
use App\Models\Depart;
use App\Models\HeureDepart;
use App\Models\Itinerary;
use App\Models\PointDep;
use App\Models\Trajet;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Back office "Nouveau point de départ" page.
 *
 * On submit the component reuses the untouched PointDepController@store business logic (position
 * assignment included) through the shared controller and inspects its JsonResponse. It then gives the new
 * point a pickup time on every bus of the trajet's upcoming départs (same rule as DepartController's
 * default schedules), and optionally appends it to one of the trajet's itineraries.
 */
#[Layout('components.layouts.back-office')]
class CreatePointDep extends Component
{
    public ?int $trajetId = null;

    public string $pointDepName = '';

    public string $morningSchedule = '';

    public string $eveningSchedule = '';

    public string $busStop = '';

    public ?string $city = null;

    public ?float $ticketPrice = null;

    public ?int $itineraryId = null;

    public ?string $errorMessage = null;

    /**
     * @return array<int, array{id: int, name: string}>
     */
    #[Computed]
    public function trajetOptions(): array
    {
        return Trajet::query()
            ->orderBy('name')
            ->get(['id', 'name', 'public_name'])
            ->map(fn (Trajet $trajet): array => ['id' => $trajet->id, 'name' => $trajet->public_name ?: $trajet->name])
            ->all();
    }

    /**
     * Itineraries of the chosen trajet the point can be added to.
     *
     * @return array<int, array{id: int, name: string}>
     */
    #[Computed]
    public function itineraryOptions(): array
    {
        if ($this->trajetId === null) {
            return [];
        }

        return Itinerary::query()
            ->where('trajet_id', $this->trajetId)
            ->where('disabled', false)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Itinerary $itinerary): array => ['id' => $itinerary->id, 'name' => $itinerary->name])
            ->all();
    }

    public function updatedTrajetId(): void
    {
        $this->itineraryId = null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'trajetId' => ['required', 'integer', Rule::exists('trajets', 'id')],
            'pointDepName' => ['required', 'string', 'max:255'],
            'morningSchedule' => ['required', 'date_format:H:i'],
            'eveningSchedule' => ['required', 'date_format:H:i'],
            'busStop' => ['required', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'ticketPrice' => ['nullable', 'numeric', 'min:0'],
            'itineraryId' => ['nullable', 'integer', Rule::exists('itineraries', 'id')->where('trajet_id', $this->trajetId)],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'trajetId' => 'trajet',
            'pointDepName' => 'nom',
            'morningSchedule' => 'heure du matin',
            'eveningSchedule' => 'heure du soir',
            'busStop' => 'arrêt bus',
            'city' => 'ville',
            'ticketPrice' => 'prix du ticket',
            'itineraryId' => 'itinéraire',
        ];
    }

    public function save(): void
    {
        $this->errorMessage = null;

        $this->validate();

        request()->merge([
            'name' => $this->pointDepName,
            'trajet_id' => $this->trajetId,
            'heurePointDep' => $this->morningSchedule,
            'heurePointDepSoir' => $this->eveningSchedule,
            'arretBus' => $this->busStop,
            'city' => $this->city,
            'ticket_price' => $this->ticketPrice,
        ]);

        try {
            $legacyResponse = DB::transaction(function (): JsonResponse {
                $storeResponse = app(PointDepController::class)->store(request());

                if ($storeResponse->getStatusCode() === SymfonyResponse::HTTP_CREATED) {
                    $createdPointDep = PointDep::findOrFail($storeResponse->getData(true)['id']);
                    $this->addToUpcomingDepartSchedules($createdPointDep);
                    $this->addToSelectedItinerary($createdPointDep);
                }

                return $storeResponse;
            });
        } catch (\Throwable $exception) {
            $this->errorMessage = $exception->getMessage();

            return;
        }

        if ($legacyResponse->getStatusCode() === SymfonyResponse::HTTP_CREATED) {
            session()->flash('status', 'Le point de départ « '.$this->pointDepName.' » a été créé.');

            $this->redirectRoute('back-office.point-deps.index', navigate: true);

            return;
        }

        $this->errorMessage = data_get($legacyResponse->getData(true), 'message', "Le point de départ n'a pas pu être créé.");
    }

    /**
     * Gives the new point a pickup time on each bus of the trajet's upcoming départs (a départ without
     * bus gets a départ-wide row), skipping départs whose horaire is unsupported and rows that exist.
     */
    private function addToUpcomingDepartSchedules(PointDep $pointDep): void
    {
        $departController = app(DepartController::class);

        $upcomingDeparts = Depart::query()
            ->where('trajet_id', $pointDep->trajet_id)
            ->where('date', '>=', now())
            ->with(['horaire', 'buses'])
            ->get();

        foreach ($upcomingDeparts as $upcomingDepart) {
            if ($upcomingDepart->horaire === null) {
                continue;
            }

            try {
                $pickupTime = $departController->determineHeureDepartForPointDepartBasedOnHoraire($upcomingDepart->horaire, $pointDep);
            } catch (HttpResponseException) {
                continue;
            }

            $busIds = $upcomingDepart->buses->isEmpty() ? [null] : $upcomingDepart->buses->pluck('id')->all();

            foreach ($busIds as $busId) {
                HeureDepart::firstOrCreate(
                    ['depart_id' => $upcomingDepart->id, 'bus_id' => $busId, 'point_dep_id' => $pointDep->id],
                    ['heureDepart' => $pickupTime, 'arretBus' => $pointDep->arret_bus],
                );
            }
        }
    }

    private function addToSelectedItinerary(PointDep $pointDep): void
    {
        if ($this->itineraryId === null) {
            return;
        }

        request()->merge(['point_departs' => [$pointDep->id]]);

        app(ItineraryController::class)->addMultiplePointDeparts(Itinerary::findOrFail($this->itineraryId), request());
    }

    public function render(): View
    {
        return view('livewire.back-office.create-point-dep')->title('Nouveau point de départ — Back Office');
    }
}
