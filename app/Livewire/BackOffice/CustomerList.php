<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Livewire\BackOffice\Concerns\ManagesCustomerAdvancedSearch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerTag;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Back office "Clients" list.
 *
 * Shows the latest customers created in the selected month (the current month by
 * default; an empty month means "toute la période"), searchable by name / phone and
 * filterable by category and tag. Customers are created, edited, deleted and tagged
 * in place. The mobile/legacy CustomerController does not handle email, category or
 * tags, so the mutations are guarded model writes here (same permissions as the controller).
 */
#[Layout('components.layouts.back-office')]
class CustomerList extends Component
{
    use ManagesCustomerAdvancedSearch;
    use WithPagination;

    private const CUSTOMERS_PER_PAGE = 25;

    /** Month filter as "YYYY-MM"; an empty string lists customers of every period. */
    public string $selectedMonth = '';

    public string $searchQuery = '';

    public ?int $categoryFilterId = null;

    public ?int $tagFilterId = null;

    public bool $showCustomerModal = false;

    public ?int $editingCustomerId = null;

    public string $customerFirstName = '';

    public string $customerLastName = '';

    public string $customerPhoneNumber = '';

    public ?string $customerGender = null;

    public ?string $customerEmail = null;

    public ?string $customerAddress = null;

    public ?int $customerCategoryId = null;

    public bool $showDeleteCustomerModal = false;

    public ?int $deletingCustomerId = null;

    public bool $showTagsModal = false;

    public ?int $taggingCustomerId = null;

    /** @var array<int, string> Ids (as strings, from the checkbox group) of the tags to attach. */
    public array $selectedTagIds = [];

    public bool $showBulkTagsModal = false;

    /** @var array<int, string> Ids of the tags to add to every customer of the search results. */
    public array $bulkTagIds = [];

    public function mount(): void
    {
        $this->selectedMonth = now()->format('Y-m');
    }

    public function updatedSelectedMonth(): void
    {
        $this->resetPage();
    }

    public function updatedSearchQuery(): void
    {
        $this->resetPage();
    }

    public function updatedCategoryFilterId(): void
    {
        $this->categoryFilterId = $this->categoryFilterId ?: null;
        $this->resetPage();
    }

    public function updatedTagFilterId(): void
    {
        $this->tagFilterId = $this->tagFilterId ?: null;
        $this->resetPage();
    }

    public function showAllPeriods(): void
    {
        $this->selectedMonth = '';
        $this->resetPage();
    }

    public function showCurrentMonth(): void
    {
        $this->selectedMonth = now()->format('Y-m');
        $this->resetPage();
    }

    /**
     * Parsed month filter, or null for "toute la période" (also when the value is not a valid YYYY-MM).
     */
    private function selectedMonthStart(): ?Carbon
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->selectedMonth)) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $this->selectedMonth.'-01')->startOfMonth();
    }

    /**
     * The page of customers matching the filters, latest created first.
     */
    #[Computed]
    public function customers(): LengthAwarePaginator
    {
        return $this->matchingCustomersQuery()
            ->with(['category:id,name,abrv', 'tags:id,name,color'])
            ->withCount('bookings')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::CUSTOMERS_PER_PAGE);
    }

    /**
     * Every customer matching the current search and filters, across all pages.
     *
     * @return Builder<Customer>
     */
    private function matchingCustomersQuery(): Builder
    {
        $searchTerm = trim($this->searchQuery);
        // A search (simple or advanced) looks through every customer in the database, not only the month being browsed.
        $monthStart = $searchTerm === '' && $this->appliedCriteria === [] ? $this->selectedMonthStart() : null;

        return Customer::query()
            ->when($monthStart, fn ($query) => $query->whereBetween('created_at', [$monthStart, $monthStart->copy()->endOfMonth()]))
            ->when($searchTerm !== '', function ($query) use ($searchTerm) {
                $escapedTerm = addcslashes($searchTerm, '%_\\');

                $query->where(function ($query) use ($escapedTerm) {
                    $query->where('prenom', 'like', "%{$escapedTerm}%")
                        ->orWhere('nom', 'like', "%{$escapedTerm}%")
                        ->orWhere('phone_number', 'like', "%{$escapedTerm}%")
                        ->orWhere('email', 'like', "%{$escapedTerm}%");
                });
            })
            ->when($this->appliedCriteria !== [], fn ($query) => $this->constrainByAppliedCriteria($query))
            ->when($this->categoryFilterId, fn ($query, $categoryId) => $query->where('customer_category_id', $categoryId))
            ->when($this->tagFilterId, fn ($query, $tagId) => $query->whereHas('tags', fn ($tagQuery) => $tagQuery->whereKey($tagId)));
    }

    /**
     * Bulk tagging is only offered on search results, never on the plain list of customers.
     */
    public function hasSearchOrFilter(): bool
    {
        return trim($this->searchQuery) !== ''
            || $this->appliedCriteria !== []
            || $this->categoryFilterId !== null
            || $this->tagFilterId !== null;
    }

    public function openBulkTagsModal(): void
    {
        $this->bulkTagIds = [];
        $this->resetValidation();
        $this->showBulkTagsModal = true;
    }

    public function closeBulkTagsModal(): void
    {
        $this->showBulkTagsModal = false;
        $this->bulkTagIds = [];
        $this->resetValidation();
    }

    /**
     * Add the ticked tags to every customer of the search results, keeping the tags they already have.
     */
    public function attachTagsToSearchResults(): void
    {
        if (! PermissionName::UpdateCustomerInfo->allowedForCurrentUser()) {
            session()->flash('error', "Vous n'avez pas la permission de modifier les étiquettes des clients.");
            $this->closeBulkTagsModal();

            return;
        }

        if (! $this->hasSearchOrFilter()) {
            $this->closeBulkTagsModal();

            return;
        }

        $tagIds = CustomerTag::query()->whereIn('id', array_map('intval', $this->bulkTagIds))->pluck('id');

        if ($tagIds->isEmpty()) {
            $this->addError('bulkTagIds', 'Choisissez au moins une étiquette.');

            return;
        }

        // Ids are read once before writing: tagging can change what a tag criterion matches.
        $customerIds = $this->matchingCustomersQuery()->pluck('customers.id');

        DB::transaction(function () use ($customerIds, $tagIds): void {
            $attachedAt = now();

            foreach ($customerIds->chunk(500) as $customerIdsChunk) {
                DB::table('customer_customer_tag')->insertOrIgnore(
                    $customerIdsChunk->crossJoin($tagIds)->map(fn (array $pair): array => [
                        'customer_id' => $pair[0],
                        'customer_tag_id' => $pair[1],
                        'created_at' => $attachedAt,
                        'updated_at' => $attachedAt,
                    ])->all(),
                );
            }
        });

        unset($this->customers);
        $this->closeBulkTagsModal();
        session()->flash('status', $tagIds->count().' étiquette(s) ajoutée(s) à '.$customerIds->count().' client(s).');
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function categoryOptions(): array
    {
        return CustomerCategory::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<int, array{id: int, name: string, color: string}>
     */
    #[Computed]
    public function tagOptions(): array
    {
        return CustomerTag::query()->orderBy('name')->get(['id', 'name', 'color'])
            ->map(fn (CustomerTag $tag): array => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color])
            ->all();
    }

    public function openCreateCustomer(): void
    {
        $this->resetCustomerForm();
        $this->editingCustomerId = null;
        $this->showCustomerModal = true;
    }

    public function openEditCustomer(int $customerId): void
    {
        $customer = Customer::findOrFail($customerId);

        $this->resetCustomerForm();
        $this->editingCustomerId = $customer->id;
        $this->customerFirstName = (string) $customer->prenom;
        $this->customerLastName = (string) $customer->nom;
        $this->customerPhoneNumber = (string) $customer->phone_number;
        $this->customerGender = $customer->sexe;
        $this->customerEmail = $customer->email;
        $this->customerAddress = $customer->adresse;
        $this->customerCategoryId = $customer->customer_category_id;
        $this->showCustomerModal = true;
    }

    public function closeCustomerModal(): void
    {
        $this->showCustomerModal = false;
        $this->editingCustomerId = null;
        $this->resetValidation();
    }

    private function resetCustomerForm(): void
    {
        $this->customerFirstName = '';
        $this->customerLastName = '';
        $this->customerPhoneNumber = '';
        $this->customerGender = null;
        $this->customerEmail = null;
        $this->customerAddress = null;
        $this->customerCategoryId = null;
        $this->resetValidation();
    }

    public function saveCustomer(): void
    {
        $requiredPermission = $this->editingCustomerId === null
            ? PermissionName::CreateCustomer
            : PermissionName::UpdateCustomerInfo;

        if (! $requiredPermission->allowedForCurrentUser()) {
            session()->flash('error', "Vous n'avez pas la permission d'effectuer cette action sur les clients.");
            $this->closeCustomerModal();

            return;
        }

        $validated = $this->validate([
            'customerFirstName' => ['required', 'string', 'max:100'],
            'customerLastName' => ['required', 'string', 'max:50'],
            'customerPhoneNumber' => ['required', 'digits_between:8,15', Rule::unique('customers', 'phone_number')->ignore($this->editingCustomerId)],
            'customerGender' => ['nullable', Rule::in(['M', 'F'])],
            'customerEmail' => ['nullable', 'email', 'max:255', Rule::unique('customers', 'email')->ignore($this->editingCustomerId)],
            'customerAddress' => ['nullable', 'string', 'max:255'],
            'customerCategoryId' => ['nullable', 'integer', Rule::exists('customer_categories', 'id')],
        ], attributes: [
            'customerFirstName' => 'prénom',
            'customerLastName' => 'nom',
            'customerPhoneNumber' => 'téléphone',
            'customerGender' => 'sexe',
            'customerEmail' => 'email',
            'customerAddress' => 'adresse',
            'customerCategoryId' => 'catégorie',
        ]);

        $attributes = [
            'prenom' => $validated['customerFirstName'],
            'nom' => $validated['customerLastName'],
            'phone_number' => $validated['customerPhoneNumber'],
            'sexe' => $validated['customerGender'],
            'email' => filled($validated['customerEmail']) ? $validated['customerEmail'] : null,
            'adresse' => $validated['customerAddress'],
            'customer_category_id' => $validated['customerCategoryId'],
        ];

        if ($this->editingCustomerId === null) {
            Customer::create($attributes);
            $statusMessage = 'Le client « '.$attributes['prenom'].' '.$attributes['nom'].' » a été créé.';
        } else {
            Customer::findOrFail($this->editingCustomerId)->update($attributes);
            $statusMessage = 'Le client « '.$attributes['prenom'].' '.$attributes['nom'].' » a été modifié.';
        }

        unset($this->customers);
        $this->closeCustomerModal();
        session()->flash('status', $statusMessage);
    }

    public function askToDeleteCustomer(int $customerId): void
    {
        $this->deletingCustomerId = $customerId;
        $this->showDeleteCustomerModal = true;
    }

    public function closeDeleteCustomerModal(): void
    {
        $this->showDeleteCustomerModal = false;
        $this->deletingCustomerId = null;
    }

    public function deleteCustomerLabel(): ?string
    {
        return $this->deletingCustomerId === null
            ? null
            : Customer::findOrFail($this->deletingCustomerId)->full_name;
    }

    public function confirmDeleteCustomer(): void
    {
        $customerId = $this->deletingCustomerId;

        $this->closeDeleteCustomerModal();

        if ($customerId === null) {
            return;
        }

        if (! PermissionName::DeleteCustomer->allowedForCurrentUser()) {
            session()->flash('error', "Vous n'avez pas la permission de supprimer un client.");

            return;
        }

        $customer = Customer::findOrFail($customerId);
        $customerName = $customer->full_name;
        $customer->delete();

        unset($this->customers);
        session()->flash('status', 'Le client « '.$customerName.' » a été supprimé.');
    }

    public function openTagsModal(int $customerId): void
    {
        $customer = Customer::findOrFail($customerId);

        $this->taggingCustomerId = $customer->id;
        $this->selectedTagIds = $customer->tags()->pluck('customer_tags.id')->map(fn ($tagId) => (string) $tagId)->all();
        $this->showTagsModal = true;
    }

    public function closeTagsModal(): void
    {
        $this->showTagsModal = false;
        $this->taggingCustomerId = null;
        $this->selectedTagIds = [];
    }

    public function taggingCustomerLabel(): ?string
    {
        return $this->taggingCustomerId === null
            ? null
            : Customer::findOrFail($this->taggingCustomerId)->full_name;
    }

    /**
     * Replace the tags attached to the customer with the ticked ones.
     */
    public function saveCustomerTags(): void
    {
        $customerId = $this->taggingCustomerId;

        if ($customerId === null) {
            return;
        }

        if (! PermissionName::UpdateCustomerInfo->allowedForCurrentUser()) {
            session()->flash('error', "Vous n'avez pas la permission de modifier les étiquettes d'un client.");
            $this->closeTagsModal();

            return;
        }

        $customer = Customer::findOrFail($customerId);
        $existingTagIds = CustomerTag::query()
            ->whereIn('id', array_map('intval', $this->selectedTagIds))
            ->pluck('id')
            ->all();

        $customer->tags()->sync($existingTagIds);

        unset($this->customers);
        $this->closeTagsModal();
        session()->flash('status', 'Les étiquettes de « '.$customer->full_name.' » ont été mises à jour.');
    }

    public function render(): View
    {
        return view('livewire.back-office.customer-list')->title('Clients — Back Office');
    }
}
