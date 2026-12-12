<?php

namespace App\Livewire\BackOffice;

use App\Http\Controllers\PointDepController;
use App\Models\Trajet;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Back office "Nouveau point de départ" page.
 *
 * On submit the component reuses the untouched PointDepController@store business logic (position
 * assignment included) through the shared controller and inspects its JsonResponse.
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
            $legacyResponse = app(PointDepController::class)->store(request());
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

    public function render(): View
    {
        return view('livewire.back-office.create-point-dep')->title('Nouveau point de départ — Back Office');
    }
}
