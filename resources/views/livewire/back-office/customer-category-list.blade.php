<div class="mx-auto w-full max-w-4xl">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Catégories de clients</flux:heading>
            <flux:text class="mt-1">Les catégories auxquelles un client peut appartenir</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="openCreateCategory">
            Ajouter une catégorie
        </flux:button>
    </div>

    <x-flash-toasts />

    <flux:separator class="my-6" variant="subtle" />

    @if (count($this->categoryRows) === 0)
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucune catégorie</flux:callout.heading>
            <flux:callout.text>Ajoutez une catégorie pour commencer.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Nom</flux:table.column>
                    <flux:table.column>Abréviation</flux:table.column>
                    <flux:table.column>Commentaires</flux:table.column>
                    <flux:table.column align="end">Clients</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->categoryRows as $categoryRow)
                        <flux:table.row wire:key="category-{{ $categoryRow['id'] }}">
                            <flux:table.cell variant="strong">{{ $categoryRow['name'] }}</flux:table.cell>
                            <flux:table.cell><flux:badge size="sm">{{ $categoryRow['abbreviation'] }}</flux:badge></flux:table.cell>
                            <flux:table.cell>{{ $categoryRow['comments'] ?? '—' }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($categoryRow['customersCount'], 0, ',', ' ') }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="flex items-center justify-end gap-2">
                                    <x-back-office.edit-button
                                        wire:click="openEditCategory({{ $categoryRow['id'] }})"
                                        label="Modifier la catégorie"
                                    />
                                    <x-back-office.delete-button
                                        wire:click="askToDeleteCategory({{ $categoryRow['id'] }})"
                                        label="Supprimer la catégorie"
                                    />
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    {{-- Créer / modifier une catégorie --}}
    <flux:modal wire:model.self="showCategoryModal" wire:key="category-modal" class="w-full max-w-lg">
        <form wire:submit="saveCategory" class="space-y-6">
            <flux:heading size="lg">{{ $editingCategoryId ? 'Modifier la catégorie' : 'Ajouter une catégorie' }}</flux:heading>

            <flux:field>
                <flux:label>Nom</flux:label>
                <flux:input wire:model="categoryName" />
                <flux:error name="categoryName" />
            </flux:field>

            <flux:field>
                <flux:label>Abréviation</flux:label>
                <flux:input wire:model="categoryAbbreviation" maxlength="5" />
                <flux:description>5 caractères maximum, unique.</flux:description>
                <flux:error name="categoryAbbreviation" />
            </flux:field>

            <flux:field>
                <flux:label>Commentaires</flux:label>
                <flux:textarea wire:model="categoryComments" rows="3" />
                <flux:error name="categoryComments" />
            </flux:field>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeCategoryModal">Annuler</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveCategory">
                    Enregistrer
                </flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Supprimer une catégorie --}}
    <flux:modal wire:model.self="showDeleteCategoryModal" wire:key="delete-category-modal" class="min-w-[22rem] max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Supprimer cette catégorie ?</flux:heading>
                <flux:text class="mt-2">
                    Voulez-vous vraiment supprimer « {{ $this->deleteCategoryLabel() }} » ? Cette action est irréversible.
                </flux:text>
            </div>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeDeleteCategoryModal">Retour</flux:button>
                <flux:button variant="danger" wire:click="confirmDeleteCategory" wire:loading.attr="disabled" wire:target="confirmDeleteCategory">
                    Supprimer
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
