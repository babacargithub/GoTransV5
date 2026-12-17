<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Models\CustomerCategory;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Back office "Catégories de clients": create, rename and delete the categories a
 * customer can belong to. A category that still has customers cannot be deleted.
 */
#[Layout('components.layouts.back-office')]
class CustomerCategoryList extends Component
{
    public bool $showCategoryModal = false;

    public ?int $editingCategoryId = null;

    public string $categoryName = '';

    public string $categoryAbbreviation = '';

    public ?string $categoryComments = null;

    public bool $showDeleteCategoryModal = false;

    public ?int $deletingCategoryId = null;

    /**
     * @return array<int, array{id: int, name: string, abbreviation: string, comments: string|null, customersCount: int}>
     */
    #[Computed]
    public function categoryRows(): array
    {
        return CustomerCategory::query()
            ->withCount('customers')
            ->orderBy('name')
            ->get()
            ->map(fn (CustomerCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'abbreviation' => $category->abrv,
                'comments' => $category->comments,
                'customersCount' => $category->customers_count,
            ])
            ->all();
    }

    public function openCreateCategory(): void
    {
        $this->resetCategoryForm();
        $this->editingCategoryId = null;
        $this->showCategoryModal = true;
    }

    public function openEditCategory(int $categoryId): void
    {
        $category = CustomerCategory::findOrFail($categoryId);

        $this->resetCategoryForm();
        $this->editingCategoryId = $category->id;
        $this->categoryName = $category->name;
        $this->categoryAbbreviation = $category->abrv;
        $this->categoryComments = $category->comments;
        $this->showCategoryModal = true;
    }

    public function closeCategoryModal(): void
    {
        $this->showCategoryModal = false;
        $this->editingCategoryId = null;
        $this->resetValidation();
    }

    private function resetCategoryForm(): void
    {
        $this->categoryName = '';
        $this->categoryAbbreviation = '';
        $this->categoryComments = null;
        $this->resetValidation();
    }

    public function saveCategory(): void
    {
        if (! PermissionName::UpdateCustomerInfo->allowedForCurrentUser()) {
            session()->flash('error', "Vous n'avez pas la permission de gérer les catégories de clients.");
            $this->closeCategoryModal();

            return;
        }

        $validated = $this->validate([
            'categoryName' => ['required', 'string', 'max:255', Rule::unique('customer_categories', 'name')->ignore($this->editingCategoryId)],
            'categoryAbbreviation' => ['required', 'string', 'max:5', Rule::unique('customer_categories', 'abrv')->ignore($this->editingCategoryId)],
            'categoryComments' => ['nullable', 'string', 'max:2000'],
        ], attributes: [
            'categoryName' => 'nom',
            'categoryAbbreviation' => 'abréviation',
            'categoryComments' => 'commentaires',
        ]);

        $attributes = [
            'name' => $validated['categoryName'],
            'abrv' => $validated['categoryAbbreviation'],
            'comments' => $validated['categoryComments'],
        ];

        if ($this->editingCategoryId === null) {
            CustomerCategory::create($attributes);
            $statusMessage = 'La catégorie « '.$attributes['name'].' » a été créée.';
        } else {
            CustomerCategory::findOrFail($this->editingCategoryId)->update($attributes);
            $statusMessage = 'La catégorie « '.$attributes['name'].' » a été modifiée.';
        }

        unset($this->categoryRows);
        $this->closeCategoryModal();
        session()->flash('status', $statusMessage);
    }

    public function askToDeleteCategory(int $categoryId): void
    {
        $this->deletingCategoryId = $categoryId;
        $this->showDeleteCategoryModal = true;
    }

    public function closeDeleteCategoryModal(): void
    {
        $this->showDeleteCategoryModal = false;
        $this->deletingCategoryId = null;
    }

    public function deleteCategoryLabel(): ?string
    {
        return $this->deletingCategoryId === null
            ? null
            : CustomerCategory::findOrFail($this->deletingCategoryId)->name;
    }

    public function confirmDeleteCategory(): void
    {
        $categoryId = $this->deletingCategoryId;

        $this->closeDeleteCategoryModal();

        if ($categoryId === null) {
            return;
        }

        if (! PermissionName::DeleteCustomer->allowedForCurrentUser()) {
            session()->flash('error', "Vous n'avez pas la permission de supprimer une catégorie de clients.");

            return;
        }

        $category = CustomerCategory::withCount('customers')->findOrFail($categoryId);

        if ($category->customers_count > 0) {
            session()->flash('error', 'La catégorie « '.$category->name.' » est utilisée par '.$category->customers_count.' client(s) : elle ne peut pas être supprimée.');

            return;
        }

        $category->delete();

        unset($this->categoryRows);
        session()->flash('status', 'La catégorie « '.$category->name.' » a été supprimée.');
    }

    public function render(): View
    {
        return view('livewire.back-office.customer-category-list')->title('Catégories de clients — Back Office');
    }
}
