<div class="mx-auto w-full max-w-6xl">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Remises clients</flux:heading>
            <flux:text class="mt-1">Un montant mis de côté pour un client : il est déduit automatiquement du prix de son prochain billet payé</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="openCreateModal">Nouvelle remise</flux:button>
    </div>

    <x-flash-toasts />

    <flux:separator class="my-6" variant="subtle" />

    <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:max-w-2xl">
        <flux:select wire:model.live="statusFilter" aria-label="Filtrer par état">
            <flux:select.option value="">Toutes les remises</flux:select.option>
            <flux:select.option value="{{ \App\Livewire\BackOffice\CustomerDiscountList::STATUS_AVAILABLE }}">À utiliser</flux:select.option>
            <flux:select.option value="{{ \App\Livewire\BackOffice\CustomerDiscountList::STATUS_USED }}">Utilisées</flux:select.option>
            <flux:select.option value="{{ \App\Livewire\BackOffice\CustomerDiscountList::STATUS_CANCELLED }}">Annulées</flux:select.option>
        </flux:select>

        <flux:input wire:model.live.debounce.400ms="searchQuery" icon="magnifying-glass" placeholder="Rechercher un client (nom, téléphone)" clearable />
    </div>

    @if (count($this->discountRows) === 0)
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucune remise</flux:callout.heading>
            <flux:callout.text>Cliquez sur « Nouvelle remise » pour en enregistrer une, ou changez les filtres.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Créée le</flux:table.column>
                    <flux:table.column>Client</flux:table.column>
                    <flux:table.column>Remise</flux:table.column>
                    <flux:table.column>Motif</flux:table.column>
                    <flux:table.column>État</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->discountRows as $discountRow)
                        <flux:table.row wire:key="discount-{{ $discountRow['id'] }}">
                            <flux:table.cell class="whitespace-nowrap">
                                {{ $discountRow['created_at_label'] }}
                                @if ($discountRow['created_by_name'])
                                    <div class="text-xs text-zinc-500">{{ $discountRow['created_by_name'] }}</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="font-medium">{{ $discountRow['customer_name'] }}</div>
                                <div class="text-xs text-zinc-500">{{ $discountRow['customer_phone'] }}</div>
                            </flux:table.cell>
                            <flux:table.cell class="whitespace-nowrap font-medium">{{ number_format($discountRow['amount'], 0, ',', ' ') }} F</flux:table.cell>
                            <flux:table.cell class="max-w-xs whitespace-normal">{{ $discountRow['reason'] }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($discountRow['is_used'])
                                    <flux:badge color="zinc" size="sm" icon="check-circle">Utilisée le {{ $discountRow['used_at_label'] }}</flux:badge>
                                    <div class="mt-1 text-xs text-zinc-500">{{ number_format($discountRow['applied_amount'] ?? 0, 0, ',', ' ') }} F déduits</div>
                                @elseif ($discountRow['is_cancelled'])
                                    <flux:badge color="red" size="sm" icon="x-circle">Annulée le {{ $discountRow['cancelled_at_label'] }}</flux:badge>
                                @else
                                    <flux:badge color="green" size="sm" icon="ticket">À utiliser</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($discountRow['is_available'])
                                    <x-back-office.delete-button wire:click="askToCancelDiscount({{ $discountRow['id'] }})" icon="x-mark" label="Annuler la remise" />
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    <flux:modal wire:model.self="showCreateModal" wire:key="discount-create-modal" class="w-full max-w-lg">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Nouvelle remise</flux:heading>
                <flux:text class="mt-1">Elle sera déduite du prochain billet payé par ce client, quel que soit le moyen de paiement. Un billet ne descend jamais sous {{ \App\Services\CustomerDiscountService::MINIMUM_PAYABLE_PRICE }} F.</flux:text>
            </div>

            @if ($this->selectedCustomer)
                <div class="flex items-center justify-between rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                    <div>
                        <div class="font-medium">{{ $this->selectedCustomer->full_name }}</div>
                        <div class="text-xs text-zinc-500">{{ $this->selectedCustomer->phone_number }}</div>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="clearSelectedCustomer" aria-label="Changer de client" />
                </div>
            @else
                <flux:field>
                    <flux:label>Client</flux:label>
                    <flux:input wire:model.live.debounce.300ms="customerSearchQuery" icon="magnifying-glass" placeholder="Nom ou téléphone (3 caractères minimum)" autocomplete="off" />
                    <flux:error name="selectedCustomerId" />
                </flux:field>

                @foreach ($this->customerSearchResults as $customerResult)
                    <button type="button" wire:key="discount-customer-{{ $customerResult['id'] }}" wire:click="selectCustomer({{ $customerResult['id'] }})" class="flex w-full items-center justify-between rounded-lg border border-zinc-200 px-3 py-2 text-left hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">
                        <span class="font-medium">{{ $customerResult['full_name'] }}</span>
                        <span class="text-xs text-zinc-500">{{ $customerResult['phone_number'] }}</span>
                    </button>
                @endforeach
            @endif

            <flux:field>
                <flux:label>Montant de la remise (F)</flux:label>
                <x-back-office.money-input property="discountAmount" />
                <flux:error name="discountAmount" />
            </flux:field>

            <flux:field>
                <flux:label>Motif</flux:label>
                <flux:input wire:model="discountReason" placeholder="Ex : bus tombé en panne le 24/12" maxlength="255" />
                <flux:error name="discountReason" />
            </flux:field>

            <div class="flex justify-end gap-2">
                <flux:button wire:click="closeCreateModal">Fermer</flux:button>
                <flux:button variant="primary" wire:click="createDiscount">Enregistrer la remise</flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showCancelDiscountModal" wire:key="discount-cancel-modal" class="w-full max-w-md">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Annuler cette remise ?</flux:heading>
                <flux:text class="mt-1">Le client ne la recevra plus sur son prochain billet. Cette action est définitive.</flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:button wire:click="closeCancelDiscountModal">Garder la remise</flux:button>
                <flux:button variant="danger" wire:click="confirmCancelDiscount">Annuler la remise</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
