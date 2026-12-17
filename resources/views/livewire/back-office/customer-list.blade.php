<div class="mx-auto w-full max-w-7xl">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Clients</flux:heading>
            <flux:text class="mt-1">
                @if (trim($searchQuery) !== '')
                    Résultats de la recherche dans tous les clients
                @elseif ($selectedMonth !== '')
                    Les derniers clients créés sur la période sélectionnée
                @else
                    Les derniers clients créés, toutes périodes confondues
                @endif
            </flux:text>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="openCreateCustomer">
            Ajouter un client
        </flux:button>
    </div>

    <x-flash-toasts />

    <div class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <div class="lg:col-span-2">
            <flux:input wire:model.live.debounce.300ms="searchQuery" icon="magnifying-glass" placeholder="Nom, téléphone ou email" clearable />
        </div>

        <div class="flex items-center gap-2">
            <flux:input type="month" wire:model.live="selectedMonth" aria-label="Mois de création" />
            @if ($selectedMonth !== '')
                <flux:button size="sm" variant="ghost" wire:click="showAllPeriods">Tout</flux:button>
            @else
                <flux:button size="sm" variant="ghost" wire:click="showCurrentMonth">Ce mois</flux:button>
            @endif
        </div>

        <flux:select wire:model.live="categoryFilterId" placeholder="Toutes les catégories">
            <flux:select.option value="">Toutes les catégories</flux:select.option>
            @foreach ($this->categoryOptions as $categoryId => $categoryName)
                <flux:select.option value="{{ $categoryId }}">{{ $categoryName }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="tagFilterId" placeholder="Toutes les étiquettes">
            <flux:select.option value="">Toutes les étiquettes</flux:select.option>
            @foreach ($this->tagOptions as $tagOption)
                <flux:select.option value="{{ $tagOption['id'] }}">{{ $tagOption['name'] }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <flux:separator class="my-6" variant="subtle" />

    @if ($this->customers->isEmpty())
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucun client</flux:callout.heading>
            <flux:callout.text>Aucun client ne correspond à ces critères.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Client</flux:table.column>
                    <flux:table.column>Téléphone</flux:table.column>
                    <flux:table.column>Catégorie</flux:table.column>
                    <flux:table.column>Étiquettes</flux:table.column>
                    <flux:table.column align="end">Réservations</flux:table.column>
                    <flux:table.column>Créé le</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->customers as $customer)
                        <flux:table.row wire:key="customer-{{ $customer->id }}">
                            <flux:table.cell variant="strong">
                                {{ $customer->full_name }}
                                @if ($customer->email)
                                    <div class="text-xs font-normal text-zinc-500">{{ $customer->email }}</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $customer->phone_number }}</flux:table.cell>
                            <flux:table.cell>{{ $customer->category?->name ?? '—' }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="flex flex-wrap items-center gap-1">
                                    @foreach ($customer->tags as $customerTag)
                                        <x-back-office.customer-tag-badge :color="$customerTag->color">{{ $customerTag->name }}</x-back-office.customer-tag-badge>
                                    @endforeach
                                    <flux:tooltip content="Gérer les étiquettes">
                                        <flux:button size="xs" variant="ghost" icon="tag" aria-label="Gérer les étiquettes" wire:click="openTagsModal({{ $customer->id }})" />
                                    </flux:tooltip>
                                </div>
                            </flux:table.cell>
                            <flux:table.cell align="end">{{ $customer->bookings_count }}</flux:table.cell>
                            <flux:table.cell>{{ $customer->created_at?->locale('fr')->translatedFormat('d M Y H:i') ?? '—' }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="flex items-center justify-end gap-2">
                                    <x-back-office.edit-button
                                        wire:click="openEditCustomer({{ $customer->id }})"
                                        label="Modifier le client"
                                    />
                                    <x-back-office.delete-button
                                        wire:click="askToDeleteCustomer({{ $customer->id }})"
                                        label="Supprimer le client"
                                    />
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>

        <div class="mt-4">
            {{ $this->customers->links() }}
        </div>
    @endif

    {{-- Créer / modifier un client --}}
    <flux:modal wire:model.self="showCustomerModal" wire:key="customer-modal" class="w-full max-w-xl">
        <form wire:submit="saveCustomer" class="space-y-6">
            <flux:heading size="lg">{{ $editingCustomerId ? 'Modifier le client' : 'Ajouter un client' }}</flux:heading>

            <div class="grid gap-6 sm:grid-cols-2">
                <flux:field>
                    <flux:label>Prénom</flux:label>
                    <flux:input wire:model="customerFirstName" />
                    <flux:error name="customerFirstName" />
                </flux:field>

                <flux:field>
                    <flux:label>Nom</flux:label>
                    <flux:input wire:model="customerLastName" />
                    <flux:error name="customerLastName" />
                </flux:field>

                <flux:field>
                    <flux:label>Téléphone</flux:label>
                    <flux:input wire:model="customerPhoneNumber" inputmode="numeric" />
                    <flux:error name="customerPhoneNumber" />
                </flux:field>

                <flux:field>
                    <flux:label>Sexe</flux:label>
                    <flux:select wire:model="customerGender" placeholder="Non précisé">
                        <flux:select.option value="">Non précisé</flux:select.option>
                        <flux:select.option value="M">Homme</flux:select.option>
                        <flux:select.option value="F">Femme</flux:select.option>
                    </flux:select>
                    <flux:error name="customerGender" />
                </flux:field>

                <flux:field>
                    <flux:label>Email</flux:label>
                    <flux:input type="email" wire:model="customerEmail" />
                    <flux:error name="customerEmail" />
                </flux:field>

                <flux:field>
                    <flux:label>Catégorie</flux:label>
                    <flux:select wire:model="customerCategoryId" placeholder="Aucune">
                        <flux:select.option value="">Aucune</flux:select.option>
                        @foreach ($this->categoryOptions as $categoryId => $categoryName)
                            <flux:select.option value="{{ $categoryId }}">{{ $categoryName }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="customerCategoryId" />
                </flux:field>
            </div>

            <flux:field>
                <flux:label>Adresse</flux:label>
                <flux:input wire:model="customerAddress" />
                <flux:error name="customerAddress" />
            </flux:field>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeCustomerModal">Annuler</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveCustomer">
                    Enregistrer
                </flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Étiquettes d'un client --}}
    <flux:modal wire:model.self="showTagsModal" wire:key="customer-tags-modal" class="w-full max-w-md">
        <form wire:submit="saveCustomerTags" class="space-y-6">
            <div>
                <flux:heading size="lg">Étiquettes</flux:heading>
                <flux:text class="mt-1">{{ $showTagsModal ? $this->taggingCustomerLabel() : '' }}</flux:text>
            </div>

            @if (count($this->tagOptions) === 0)
                <flux:callout icon="information-circle">
                    <flux:callout.text>
                        Aucune étiquette n'existe encore.
                        <flux:link :href="route('back-office.customer-tags.index')" wire:navigate>Créer une étiquette</flux:link>
                    </flux:callout.text>
                </flux:callout>
            @else
                <flux:checkbox.group wire:model="selectedTagIds" class="space-y-3">
                    @foreach ($this->tagOptions as $tagOption)
                        <div class="flex items-center gap-3" wire:key="tag-option-{{ $tagOption['id'] }}">
                            <flux:checkbox value="{{ $tagOption['id'] }}" id="customer-tag-option-{{ $tagOption['id'] }}" :aria-label="$tagOption['name']" />
                            <label for="customer-tag-option-{{ $tagOption['id'] }}" class="cursor-pointer">
                                <x-back-office.customer-tag-badge :color="$tagOption['color']">{{ $tagOption['name'] }}</x-back-office.customer-tag-badge>
                            </label>
                        </div>
                    @endforeach
                </flux:checkbox.group>
            @endif

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeTagsModal">Annuler</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveCustomerTags">
                    Enregistrer
                </flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Supprimer un client --}}
    <flux:modal wire:model.self="showDeleteCustomerModal" wire:key="delete-customer-modal" class="min-w-[22rem] max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Supprimer ce client ?</flux:heading>
                <flux:text class="mt-2">
                    Voulez-vous vraiment supprimer « {{ $this->deleteCustomerLabel() }} » ?
                </flux:text>
            </div>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeDeleteCustomerModal">Retour</flux:button>
                <flux:button variant="danger" wire:click="confirmDeleteCustomer" wire:loading.attr="disabled" wire:target="confirmDeleteCustomer">
                    Supprimer
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
