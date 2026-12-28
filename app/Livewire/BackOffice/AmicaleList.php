<?php

namespace App\Livewire\BackOffice;

use App\Enums\AmicalePartnershipType;
use App\Enums\PermissionName;
use App\Models\Amicale;
use App\Models\Depart;
use App\Models\Trajet;
use App\Services\AmicaleService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Back office "Amicales" list: the partner student associations, their subdomain, commission per ticket and
 * the account their managers log in with. All rules live in {@see AmicaleService}; this component only checks
 * permissions and surfaces the outcome.
 */
#[Layout('components.layouts.back-office')]
class AmicaleList extends Component
{
    use WithFileUploads;

    public bool $showAmicaleModal = false;

    public string $amicaleName = '';

    public string $amicaleSlug = '';

    public ?string $welcomeMessage = null;

    public string $partnershipType = 'commission';

    public int|string|null $commissionPerTicket = null;

    public int|string|null $bonusAmount = null;

    /** @var array<int, int|string> */
    public array $servedTrajetIds = [];

    public bool $showTrajetsModal = false;

    public ?int $editingTrajetsAmicaleId = null;

    public bool $showEditAmicaleModal = false;

    public ?int $editingAmicaleId = null;

    public string $editAmicaleName = '';

    public ?string $editWelcomeMessage = null;

    public string $editPartnershipType = 'commission';

    public int|string|null $editCommissionPerTicket = null;

    public int|string|null $editBonusAmount = null;

    public bool $showDepartsModal = false;

    public ?int $editingDepartsAmicaleId = null;

    /**
     * What the départs modal edits, keyed by départ id.
     *
     * @var array<int, array{enabled: bool, name: ?string, price: int|string|null}>
     */
    public array $departSelections = [];

    public bool $showLogoModal = false;

    public ?int $editingLogoAmicaleId = null;

    public ?TemporaryUploadedFile $logoUpload = null;

    public ?TemporaryUploadedFile $newAmicaleLogoUpload = null;

    public string $accountUsername = '';

    public string $accountPassword = '';

    public function mount(): void
    {
        PermissionName::ManageAmicales->authorizeForCurrentUser();
    }

    /**
     * @return Collection<int, Amicale>
     */
    #[Computed]
    public function amicales(): Collection
    {
        return Amicale::query()
            ->with('trajets')
            ->withCount(['departs' => fn ($departs) => $departs->notPassed()])
            ->withCount(['bookings as paid_bookings_count' => fn ($bookings) => $bookings->whereNotNull('ticket_id')])
            ->latest()
            ->get();
    }

    /**
     * @return Collection<int, Trajet>
     */
    #[Computed]
    public function trajetOptions(): Collection
    {
        return Trajet::query()->publiclyVisible()->get();
    }

    public function openEditTrajets(int $amicaleId): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales)) {
            return;
        }

        $this->editingTrajetsAmicaleId = $amicaleId;
        $this->showTrajetsModal = true;
        $this->servedTrajetIds = Amicale::findOrFail($amicaleId)->trajets()->pluck('trajets.id')->map(fn ($id) => (string) $id)->all();
    }

    public function closeEditTrajets(): void
    {
        $this->showTrajetsModal = false;
        $this->editingTrajetsAmicaleId = null;
        $this->servedTrajetIds = [];
    }

    public function saveServedTrajets(AmicaleService $amicaleService): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales) || $this->editingTrajetsAmicaleId === null) {
            return;
        }

        $validated = $this->validate([
            'servedTrajetIds' => ['array'],
            'servedTrajetIds.*' => ['integer', Rule::exists('trajets', 'id')],
        ]);

        $amicale = Amicale::findOrFail($this->editingTrajetsAmicaleId);
        $amicaleService->syncServedTrajets($amicale, array_map('intval', $validated['servedTrajetIds']));

        $this->closeEditTrajets();
        session()->flash('status', "Les trajets de « {$amicale->name} » ont été mis à jour.");
    }

    /**
     * The upcoming départs, grouped by trajet, that the amicale being edited can be given: those of the trajets
     * its site offers (all publicly visible trajets when it has no chosen trajet).
     *
     * @return \Illuminate\Support\Collection<int, Collection<int, Depart>>
     */
    #[Computed]
    public function departOptionsByTrajet(): \Illuminate\Support\Collection
    {
        if ($this->editingDepartsAmicaleId === null) {
            return collect();
        }

        $amicale = Amicale::findOrFail($this->editingDepartsAmicaleId);
        $servedTrajets = $amicale->limitToServedTrajets(Trajet::query()->publiclyVisible())->get();

        return Depart::query()
            ->whereIn('trajet_id', $servedTrajets->modelKeys())
            ->notPassed()
            ->whereIn('visibilite', [Depart::VISIBILITE_ALL_CUSTOMERS, Depart::VISIBILITE_ST_CUSTOMERS_ONLY, Depart::VISIBILITE_AMICALE_ONLY])
            ->orderBy('date')
            ->get()
            ->groupBy('trajet_id')
            ->mapWithKeys(fn ($departs, $trajetId) => [$servedTrajets->firstWhere('id', $trajetId)->public_name ?? $servedTrajets->firstWhere('id', $trajetId)->name => $departs]);
    }

    public function openEditDeparts(int $amicaleId): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales)) {
            return;
        }

        $this->editingDepartsAmicaleId = $amicaleId;
        $this->departSelections = [];

        foreach (Amicale::findOrFail($amicaleId)->departs as $chosenDepart) {
            $this->departSelections[$chosenDepart->id] = ['enabled' => true, 'name' => $chosenDepart->pivot->custom_name, 'price' => $chosenDepart->pivot->special_ticket_price];
        }

        $this->showDepartsModal = true;
    }

    public function closeEditDeparts(): void
    {
        $this->showDepartsModal = false;
        $this->editingDepartsAmicaleId = null;
        $this->departSelections = [];
        $this->resetValidation();
    }

    public function saveServedDeparts(AmicaleService $amicaleService): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales) || $this->editingDepartsAmicaleId === null) {
            return;
        }

        $this->validate([
            'departSelections.*.name' => ['nullable', 'string', 'max:150'],
            'departSelections.*.price' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ], attributes: ['departSelections.*.name' => 'nom personnalisé', 'departSelections.*.price' => 'prix spécial']);

        $offeredDepartIds = $this->departOptionsByTrajet->flatten()->pluck('id')->all();

        $settingsByDepartId = collect($this->departSelections)
            ->filter(fn (array $selection, int|string $departId): bool => ($selection['enabled'] ?? false) && in_array((int) $departId, $offeredDepartIds, true))
            ->mapWithKeys(fn (array $selection, int|string $departId): array => [(int) $departId => ['custom_name' => $selection['name'] ?? null, 'special_ticket_price' => $selection['price'] ?? null]])
            ->all();

        $amicale = Amicale::findOrFail($this->editingDepartsAmicaleId);
        $amicaleService->syncServedDeparts($amicale, $settingsByDepartId);

        $this->closeEditDeparts();
        session()->flash('status', "Les départs de « {$amicale->name} » ont été mis à jour.");
    }

    public function openEditLogo(int $amicaleId): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales)) {
            return;
        }

        $this->editingLogoAmicaleId = $amicaleId;
        $this->logoUpload = null;
        $this->resetValidation();
        $this->showLogoModal = true;
    }

    public function closeEditLogo(): void
    {
        $this->showLogoModal = false;
        $this->editingLogoAmicaleId = null;
        $this->logoUpload = null;
        $this->resetValidation();
    }

    public function saveLogo(AmicaleService $amicaleService): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales) || $this->editingLogoAmicaleId === null) {
            return;
        }

        $this->validate([
            'logoUpload' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], attributes: ['logoUpload' => 'logo']);

        $amicale = Amicale::findOrFail($this->editingLogoAmicaleId);
        $amicaleService->replaceLogo($amicale, $this->logoUpload);

        $this->closeEditLogo();
        session()->flash('status', "Le logo de « {$amicale->name} » a été mis à jour.");
    }

    public function removeLogo(AmicaleService $amicaleService): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales) || $this->editingLogoAmicaleId === null) {
            return;
        }

        $amicale = Amicale::findOrFail($this->editingLogoAmicaleId);
        $amicaleService->removeLogo($amicale);

        $this->closeEditLogo();
        session()->flash('status', "Le logo de « {$amicale->name} » a été retiré.");
    }

    public function openEditAmicale(int $amicaleId): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales)) {
            return;
        }

        $amicale = Amicale::findOrFail($amicaleId);

        $this->editingAmicaleId = $amicale->id;
        $this->editAmicaleName = $amicale->name;
        $this->editWelcomeMessage = $amicale->welcome_message;
        $this->editPartnershipType = $amicale->partnership_type->value;
        $this->editCommissionPerTicket = $amicale->commission_per_ticket;
        $this->editBonusAmount = $amicale->bonus_amount;
        $this->resetValidation();
        $this->showEditAmicaleModal = true;
    }

    public function closeEditAmicale(): void
    {
        $this->showEditAmicaleModal = false;
        $this->editingAmicaleId = null;
        $this->resetValidation();
    }

    public function saveEditedAmicale(AmicaleService $amicaleService): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales) || $this->editingAmicaleId === null) {
            return;
        }

        $validated = $this->validate([
            'editAmicaleName' => ['required', 'string', 'max:150'],
            'editWelcomeMessage' => ['nullable', 'string', 'max:500'],
            'editPartnershipType' => ['required', Rule::enum(AmicalePartnershipType::class)],
            'editCommissionPerTicket' => ['required_if:editPartnershipType,commission', 'nullable', 'integer', 'min:0', 'max:100000'],
            'editBonusAmount' => ['required_if:editPartnershipType,bonus', 'nullable', 'integer', 'min:0', 'max:100000000'],
        ], attributes: [
            'editAmicaleName' => 'nom',
            'editWelcomeMessage' => 'message de bienvenue',
            'editPartnershipType' => 'type de partenariat',
            'editCommissionPerTicket' => 'commission par billet',
            'editBonusAmount' => 'montant du bonus',
        ]);

        $partnershipType = AmicalePartnershipType::from($validated['editPartnershipType']);
        $amicale = Amicale::findOrFail($this->editingAmicaleId);

        $amicaleService->updateAmicale($amicale, [
            'name' => $validated['editAmicaleName'],
            'welcome_message' => filled($validated['editWelcomeMessage']) ? $validated['editWelcomeMessage'] : null,
            'partnership_type' => $partnershipType,
            'commission_per_ticket' => $partnershipType === AmicalePartnershipType::Commission ? (int) $validated['editCommissionPerTicket'] : 0,
            'bonus_amount' => $partnershipType === AmicalePartnershipType::Bonus ? (int) $validated['editBonusAmount'] : 0,
        ]);

        $this->closeEditAmicale();
        session()->flash('status', "L'amicale « {$amicale->name} » a été modifiée.");
    }

    public function openCreateAmicale(): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales)) {
            return;
        }

        $this->resetAmicaleForm();
        $this->showAmicaleModal = true;
    }

    public function closeAmicaleModal(): void
    {
        $this->showAmicaleModal = false;
        $this->resetAmicaleForm();
    }

    public function saveAmicale(AmicaleService $amicaleService): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales)) {
            return;
        }

        $this->amicaleSlug = mb_strtolower(trim($this->amicaleSlug));

        $validated = $this->validate([
            'amicaleName' => ['required', 'string', 'max:150'],
            'amicaleSlug' => [
                'required', 'string', 'max:63', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/',
                Rule::notIn(Amicale::RESERVED_SLUGS),
                Rule::unique('amicales', 'slug'),
            ],
            'welcomeMessage' => ['nullable', 'string', 'max:500'],
            'partnershipType' => ['required', Rule::enum(AmicalePartnershipType::class)],
            'commissionPerTicket' => ['required_if:partnershipType,commission', 'nullable', 'integer', 'min:0', 'max:100000'],
            'bonusAmount' => ['required_if:partnershipType,bonus', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'newAmicaleLogoUpload' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'accountUsername' => ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')],
            'accountPassword' => ['required', 'string', 'min:8', 'max:255'],
            'servedTrajetIds' => ['array'],
            'servedTrajetIds.*' => ['integer', Rule::exists('trajets', 'id')],
        ], attributes: [
            'amicaleName' => 'nom',
            'amicaleSlug' => 'sous-domaine',
            'welcomeMessage' => 'message de bienvenue',
            'partnershipType' => 'type de partenariat',
            'commissionPerTicket' => 'commission par billet',
            'bonusAmount' => 'montant du bonus',
            'newAmicaleLogoUpload' => 'logo',
            'accountUsername' => 'identifiant',
            'accountPassword' => 'mot de passe',
        ]);

        $partnershipType = AmicalePartnershipType::from($validated['partnershipType']);

        $amicale = $amicaleService->createAmicaleWithAdminAccount(
            [
                'name' => $validated['amicaleName'],
                'slug' => $validated['amicaleSlug'],
                'welcome_message' => filled($validated['welcomeMessage']) ? $validated['welcomeMessage'] : null,
                'partnership_type' => $partnershipType,
                'commission_per_ticket' => $partnershipType === AmicalePartnershipType::Commission ? (int) $validated['commissionPerTicket'] : 0,
                'bonus_amount' => $partnershipType === AmicalePartnershipType::Bonus ? (int) $validated['bonusAmount'] : 0,
            ],
            ['username' => $validated['accountUsername'], 'password' => $validated['accountPassword']],
            array_map('intval', $validated['servedTrajetIds']),
        );

        if ($this->newAmicaleLogoUpload !== null) {
            $amicaleService->replaceLogo($amicale, $this->newAmicaleLogoUpload);
        }

        $this->closeAmicaleModal();
        session()->flash('status', "L'amicale « {$amicale->name} » a été créée avec son compte.");
    }

    public function toggleAmicaleActive(int $amicaleId, AmicaleService $amicaleService): void
    {
        if (! $this->allowed(PermissionName::ManageAmicales)) {
            return;
        }

        $amicale = Amicale::findOrFail($amicaleId);
        $amicaleService->setActive($amicale, ! $amicale->is_active);

        session()->flash('status', $amicale->is_active
            ? "L'amicale « {$amicale->name} » est activée."
            : "L'amicale « {$amicale->name} » est désactivée.");
    }

    #[Computed]
    public function editingLogoAmicale(): ?Amicale
    {
        return $this->editingLogoAmicaleId === null ? null : Amicale::find($this->editingLogoAmicaleId);
    }

    public function render(): View
    {
        return view('livewire.back-office.amicale-list')->title('Amicales — Globe One Transport');
    }

    private function allowed(PermissionName $permission): bool
    {
        if ($permission->allowedForCurrentUser()) {
            return true;
        }

        session()->flash('error', $permission->unauthorizedMessage());

        return false;
    }

    private function resetAmicaleForm(): void
    {
        $this->reset(['amicaleName', 'amicaleSlug', 'welcomeMessage', 'partnershipType', 'commissionPerTicket', 'bonusAmount', 'newAmicaleLogoUpload', 'accountUsername', 'accountPassword', 'servedTrajetIds']);
        $this->resetValidation();
    }
}
