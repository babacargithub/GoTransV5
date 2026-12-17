<?php

namespace App\Livewire\BackOffice;

use App\Enums\PermissionName;
use App\Models\CustomerTag;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Back office "Étiquettes de client": create, edit and delete the coloured tags that
 * can be attached to customers. Deleting a tag detaches it from every customer.
 */
#[Layout('components.layouts.back-office')]
class CustomerTagList extends Component
{
    public bool $showTagModal = false;

    public ?int $editingTagId = null;

    public string $tagLabel = '';

    public string $tagColor = CustomerTag::DEFAULT_COLOR;

    public ?string $tagDescription = null;

    public bool $showDeleteTagModal = false;

    public ?int $deletingTagId = null;

    /**
     * @return array<int, array{id: int, name: string, color: string, description: string|null, customersCount: int}>
     */
    #[Computed]
    public function tagRows(): array
    {
        return CustomerTag::query()
            ->withCount('customers')
            ->orderBy('name')
            ->get()
            ->map(fn (CustomerTag $tag): array => [
                'id' => $tag->id,
                'name' => $tag->name,
                'color' => $tag->color,
                'description' => $tag->description,
                'customersCount' => $tag->customers_count,
            ])
            ->all();
    }

    public function openCreateTag(): void
    {
        $this->resetTagForm();
        $this->editingTagId = null;
        $this->showTagModal = true;
    }

    public function openEditTag(int $tagId): void
    {
        $tag = CustomerTag::findOrFail($tagId);

        $this->resetTagForm();
        $this->editingTagId = $tag->id;
        $this->tagLabel = $tag->name;
        $this->tagColor = $tag->color;
        $this->tagDescription = $tag->description;
        $this->showTagModal = true;
    }

    public function closeTagModal(): void
    {
        $this->showTagModal = false;
        $this->editingTagId = null;
        $this->resetValidation();
    }

    private function resetTagForm(): void
    {
        $this->tagLabel = '';
        $this->tagColor = CustomerTag::DEFAULT_COLOR;
        $this->tagDescription = null;
        $this->resetValidation();
    }

    public function saveTag(): void
    {
        if (! PermissionName::UpdateCustomerInfo->allowedForCurrentUser()) {
            session()->flash('error', "Vous n'avez pas la permission de gérer les étiquettes de clients.");
            $this->closeTagModal();

            return;
        }

        $validated = $this->validate([
            'tagLabel' => ['required', 'string', 'max:255', Rule::unique('customer_tags', 'name')->ignore($this->editingTagId)],
            'tagColor' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'tagDescription' => ['nullable', 'string', 'max:2000'],
        ], attributes: [
            'tagLabel' => 'nom',
            'tagColor' => 'couleur',
            'tagDescription' => 'description',
        ]);

        $attributes = [
            'name' => $validated['tagLabel'],
            'color' => $validated['tagColor'],
            'description' => $validated['tagDescription'],
        ];

        if ($this->editingTagId === null) {
            CustomerTag::create($attributes);
            $statusMessage = 'L\'étiquette « '.$attributes['name'].' » a été créée.';
        } else {
            CustomerTag::findOrFail($this->editingTagId)->update($attributes);
            $statusMessage = 'L\'étiquette « '.$attributes['name'].' » a été modifiée.';
        }

        unset($this->tagRows);
        $this->closeTagModal();
        session()->flash('status', $statusMessage);
    }

    public function askToDeleteTag(int $tagId): void
    {
        $this->deletingTagId = $tagId;
        $this->showDeleteTagModal = true;
    }

    public function closeDeleteTagModal(): void
    {
        $this->showDeleteTagModal = false;
        $this->deletingTagId = null;
    }

    public function deleteTagLabel(): ?string
    {
        return $this->deletingTagId === null
            ? null
            : CustomerTag::findOrFail($this->deletingTagId)->name;
    }

    public function confirmDeleteTag(): void
    {
        $tagId = $this->deletingTagId;

        $this->closeDeleteTagModal();

        if ($tagId === null) {
            return;
        }

        if (! PermissionName::UpdateCustomerInfo->allowedForCurrentUser()) {
            session()->flash('error', "Vous n'avez pas la permission de supprimer une étiquette de clients.");

            return;
        }

        $tag = CustomerTag::findOrFail($tagId);
        $tagLabel = $tag->name;
        $tag->delete();

        unset($this->tagRows);
        session()->flash('status', 'L\'étiquette « '.$tagLabel.' » a été supprimée.');
    }

    public function render(): View
    {
        return view('livewire.back-office.customer-tag-list')->title('Étiquettes de client — Back Office');
    }
}
