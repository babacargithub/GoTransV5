<div class="mx-auto w-full max-w-4xl">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Étiquettes de client</flux:heading>
            <flux:text class="mt-1">Des étiquettes colorées à attacher aux clients pour les repérer ou les regrouper</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="openCreateTag">
            Ajouter une étiquette
        </flux:button>
    </div>

    <x-flash-toasts />

    <flux:separator class="my-6" variant="subtle" />

    @if (count($this->tagRows) === 0)
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucune étiquette</flux:callout.heading>
            <flux:callout.text>Ajoutez une étiquette pour commencer.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Étiquette</flux:table.column>
                    <flux:table.column>Description</flux:table.column>
                    <flux:table.column align="end">Clients</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->tagRows as $tagRow)
                        <flux:table.row wire:key="tag-{{ $tagRow['id'] }}">
                            <flux:table.cell><x-back-office.customer-tag-badge :color="$tagRow['color']">{{ $tagRow['name'] }}</x-back-office.customer-tag-badge></flux:table.cell>
                            <flux:table.cell>{{ $tagRow['description'] ?? '—' }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($tagRow['customersCount'], 0, ',', ' ') }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="flex items-center justify-end gap-2">
                                    <x-back-office.edit-button
                                        wire:click="openEditTag({{ $tagRow['id'] }})"
                                        label="Modifier l'étiquette"
                                    />
                                    <x-back-office.delete-button
                                        wire:click="askToDeleteTag({{ $tagRow['id'] }})"
                                        label="Supprimer l'étiquette"
                                    />
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    {{-- Créer / modifier une étiquette --}}
    <flux:modal wire:model.self="showTagModal" wire:key="tag-modal" class="w-full max-w-lg">
        <form wire:submit="saveTag" class="space-y-6">
            <flux:heading size="lg">{{ $editingTagId ? 'Modifier l\'étiquette' : 'Ajouter une étiquette' }}</flux:heading>

            @if ($errors->any())
                <flux:callout variant="danger" icon="exclamation-triangle">
                    <flux:callout.text>{{ $errors->first() }}</flux:callout.text>
                </flux:callout>
            @endif

            <flux:field>
                <flux:label>Nom</flux:label>
                <flux:input wire:model="tagLabel" />
                <flux:error name="tagLabel" />
            </flux:field>

            <flux:field>
                <flux:label>Couleur</flux:label>
                <div class="flex items-center gap-3">
                    <input
                        type="color"
                        wire:model.live="tagColor"
                        aria-label="Couleur de l'étiquette"
                        class="h-10 w-14 cursor-pointer rounded-lg border border-zinc-200 bg-white p-1 dark:border-white/10 dark:bg-white/10"
                    />
                    <span class="font-mono text-sm text-zinc-500">{{ strtoupper($tagColor) }}</span>
                    <x-back-office.customer-tag-badge :color="$tagColor">{{ $tagLabel !== '' ? $tagLabel : 'Aperçu' }}</x-back-office.customer-tag-badge>
                </div>
                <flux:error name="tagColor" />
            </flux:field>

            <flux:field>
                <flux:label>Description</flux:label>
                <flux:textarea wire:model="tagDescription" rows="3" />
                <flux:error name="tagDescription" />
            </flux:field>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeTagModal">Annuler</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveTag">
                    Enregistrer
                </flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Supprimer une étiquette --}}
    <flux:modal wire:model.self="showDeleteTagModal" wire:key="delete-tag-modal" class="min-w-[22rem] max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Supprimer cette étiquette ?</flux:heading>
                <flux:text class="mt-2">
                    Voulez-vous vraiment supprimer « {{ $this->deleteTagLabel() }} » ? Elle sera retirée de tous les clients qui la portent.
                </flux:text>
            </div>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeDeleteTagModal">Retour</flux:button>
                <flux:button variant="danger" wire:click="confirmDeleteTag" wire:loading.attr="disabled" wire:target="confirmDeleteTag">
                    Supprimer
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
