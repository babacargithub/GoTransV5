<div class="mx-auto w-full max-w-6xl">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Incidents</flux:heading>
            <flux:text class="mt-1">Ce qui s'est mal passé sur les départs et les bus, et le suivi des clients touchés</flux:text>
        </div>

        <div class="flex flex-wrap gap-2">
            <flux:button icon="tag" wire:click="openTypesModal">Types d'incident</flux:button>
            <flux:button variant="primary" icon="plus" wire:click="openReportModal">Rapporter un incident</flux:button>
        </div>
    </div>

    <x-flash-toasts />

    <flux:separator class="my-6" variant="subtle" />

    <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3 lg:max-w-3xl">
        <flux:select wire:model.live="statusFilter" aria-label="Filtrer par statut">
            <flux:select.option value="">Tous les statuts</flux:select.option>
            @foreach (\App\Enums\IncidentStatus::cases() as $incidentStatus)
                <flux:select.option value="{{ $incidentStatus->value }}">{{ $incidentStatus->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="typeFilter" aria-label="Filtrer par type">
            <flux:select.option value="">Tous les types</flux:select.option>
            @foreach ($this->incidentTypeOptions as $incidentTypeOption)
                <flux:select.option value="{{ $incidentTypeOption['id'] }}">{{ $incidentTypeOption['name'] }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="scopeFilter" aria-label="Filtrer par portée">
            <flux:select.option value="">Un ou plusieurs clients</flux:select.option>
            @foreach (\App\Enums\IncidentScope::cases() as $incidentScope)
                <flux:select.option value="{{ $incidentScope->value }}">{{ $incidentScope->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @if (count($this->incidentRows) === 0)
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucun incident</flux:callout.heading>
            <flux:callout.text>{{ $statusFilter === '' && $typeFilter === '' && $scopeFilter === '' ? 'Cliquez sur « Rapporter un incident » pour en enregistrer un.' : 'Aucun incident ne correspond à ces filtres.' }}</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Date</flux:table.column>
                    <flux:table.column>Incident</flux:table.column>
                    <flux:table.column>Départ</flux:table.column>
                    <flux:table.column>Clients touchés</flux:table.column>
                    <flux:table.column>Statut</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->incidentRows as $incidentRow)
                        <flux:table.row wire:key="incident-{{ $incidentRow['id'] }}">
                            <flux:table.cell class="whitespace-nowrap">{{ $incidentRow['occurredAtLabel'] }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="font-medium text-zinc-900 dark:text-white">{{ $incidentRow['title'] }}</div>
                                <flux:badge size="sm" color="zinc" class="mt-1">{{ $incidentRow['typeName'] }}</flux:badge>
                                @if ($incidentRow['descriptionExcerpt'])
                                    <div class="mt-1 max-w-sm text-sm text-zinc-600 dark:text-zinc-400">
                                        {{ $incidentRow['descriptionExcerpt'] }}
                                        @if ($incidentRow['hasLongDescription'])
                                            <button type="button" class="ml-1 font-medium text-indigo-600 hover:underline dark:text-indigo-400" wire:click="openDescriptionModal({{ $incidentRow['id'] }})">Voir plus</button>
                                        @endif
                                    </div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <div>{{ $incidentRow['departLabel'] }}</div>
                                @if ($incidentRow['busName'])
                                    <div class="text-xs text-zinc-500">{{ $incidentRow['busName'] }}</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="flex items-center gap-2">
                                    <span class="font-medium">{{ $incidentRow['customersCount'] }}</span>
                                    <flux:badge size="sm" :color="$incidentRow['scope']->badgeColor()">{{ $incidentRow['scope']->label() }}</flux:badge>
                                </div>
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($incidentRow['stateCounts'] as $stateCount)
                                        <flux:badge size="sm" color="{{ $stateCount['color'] }}">{{ $stateCount['count'] }} · {{ $stateCount['label'] }}</flux:badge>
                                    @endforeach
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:badge size="sm" color="{{ $incidentRow['status'] === \App\Enums\IncidentStatus::Open ? 'amber' : 'green' }}">{{ $incidentRow['status']->label() }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="flex items-center justify-end gap-2">
                                    <flux:button size="sm" icon="users" wire:click="openCustomersModal({{ $incidentRow['id'] }})">Voir les clients</flux:button>
                                    <flux:button size="sm" variant="ghost" wire:click="toggleIncidentStatus({{ $incidentRow['id'] }})">
                                        {{ $incidentRow['status'] === \App\Enums\IncidentStatus::Open ? 'Marquer résolu' : 'Rouvrir' }}
                                    </flux:button>
                                    <x-back-office.edit-button wire:click="openEditModal({{ $incidentRow['id'] }})" label="Modifier l'incident" />
                                    <x-back-office.delete-button wire:click="askToDeleteIncident({{ $incidentRow['id'] }})" label="Supprimer l'incident" />
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    {{-- Rapporter un incident --}}
    <flux:modal wire:model.self="showReportModal" wire:key="incident-report-modal" class="w-full max-w-2xl">
        @if ($showReportModal)
            <form wire:submit="saveIncident" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ $editingIncidentId ? 'Modifier l\'incident' : 'Rapporter un incident' }}</flux:heading>
                    <flux:text class="mt-1">
                        @if ($editingIncidentId)
                            Le départ et le bus ne changent pas. Décocher un client retire aussi son suivi (état, notes, compensation).
                        @else
                            Choisissez le départ puis les clients touchés : chacun apparaîtra dans le suivi.
                        @endif
                    </flux:text>
                </div>

                <flux:field>
                    <flux:label>Titre</flux:label>
                    <flux:input wire:model="reportTitle" placeholder="Ex. Bus Nº7 annulé une heure avant le départ" />
                    <flux:error name="reportTitle" />
                </flux:field>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>Type d'incident</flux:label>
                        <flux:select wire:model="reportTypeId" placeholder="Choisir un type">
                            @foreach ($this->incidentTypeOptions as $incidentTypeOption)
                                <flux:select.option value="{{ $incidentTypeOption['id'] }}">{{ $incidentTypeOption['name'] }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="reportTypeId" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Date et heure</flux:label>
                        <flux:input type="datetime-local" wire:model="reportOccurredAt" />
                        <flux:error name="reportOccurredAt" />
                    </flux:field>
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>Départ</flux:label>
                        <flux:select wire:model.live="reportDepartId" placeholder="Choisir un départ" :disabled="$editingIncidentId !== null">
                            @foreach ($this->reportDepartOptions as $departOption)
                                <flux:select.option value="{{ $departOption['id'] }}">{{ $departOption['label'] }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="reportDepartId" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Bus (facultatif)</flux:label>
                        <flux:select wire:model.live="reportBusId" :disabled="$reportDepartId === null || $editingIncidentId !== null">
                            <flux:select.option value="">Tous les bus du départ</flux:select.option>
                            @foreach ($this->reportBusOptions as $busOption)
                                <flux:select.option value="{{ $busOption['id'] }}">{{ $busOption['name'] }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="reportBusId" />
                    </flux:field>
                </div>

                <flux:field>
                    <flux:label>Portée</flux:label>
                    <flux:radio.group wire:model.live="reportScope" variant="segmented">
                        @foreach (\App\Enums\IncidentScope::cases() as $incidentScope)
                            <flux:radio value="{{ $incidentScope->value }}" label="{{ $incidentScope->label() }}" />
                        @endforeach
                    </flux:radio.group>
                    <flux:error name="reportScope" />
                </flux:field>

                <flux:field>
                    <flux:label>Description (facultatif)</flux:label>
                    <flux:textarea wire:model="reportDescription" rows="3" placeholder="Ce qui s'est passé, la décision prise (ex. départ retardé de 8h)…" />
                    <flux:error name="reportDescription" />
                </flux:field>

                <flux:field>
                    <div class="flex items-center justify-between gap-2">
                        <flux:label>{{ $reportScope === 'single_customer' ? 'Client touché' : 'Clients touchés ('.count($reportBookingIds).' sélectionné(s))' }}</flux:label>
                        @if (count($this->reportBookingOptions) > 0 && $reportScope !== 'single_customer')
                            <div class="flex gap-2">
                                <flux:button size="xs" variant="ghost" wire:click="selectAllReportBookings">Tout sélectionner</flux:button>
                                <flux:button size="xs" variant="ghost" wire:click="clearReportBookings">Tout désélectionner</flux:button>
                            </div>
                        @endif
                    </div>

                    @if ($reportDepartId === null)
                        <flux:text class="text-sm text-zinc-500">Choisissez d'abord un départ.</flux:text>
                    @elseif (count($this->reportBookingOptions) === 0)
                        <flux:text class="text-sm text-zinc-500">Aucune réservation pour cette sélection.</flux:text>
                    @elseif ($reportScope === 'single_customer')
                        <flux:radio.group wire:model.live="reportSingleBookingId" class="max-h-64 space-y-2 overflow-y-auto rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                            @foreach ($this->reportBookingOptions as $bookingOption)
                                <flux:radio
                                    value="{{ $bookingOption['id'] }}"
                                    label="{{ $bookingOption['label'] }}"
                                    wire:key="incident-single-booking-{{ $bookingOption['id'] }}"
                                />
                            @endforeach
                        </flux:radio.group>
                    @else
                        <flux:checkbox.group wire:model.live="reportBookingIds" class="max-h-64 space-y-2 overflow-y-auto rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                            @foreach ($this->reportBookingOptions as $bookingOption)
                                <flux:checkbox
                                    :value="$bookingOption['id']"
                                    :label="$bookingOption['label']"
                                    wire:key="incident-booking-{{ $bookingOption['id'] }}"
                                />
                            @endforeach
                        </flux:checkbox.group>
                    @endif
                    <flux:error name="reportBookingIds" />
                </flux:field>

                <div class="flex items-center justify-end gap-2">
                    <flux:button variant="ghost" wire:click="closeReportModal">Annuler</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveIncident">{{ $editingIncidentId ? 'Enregistrer les modifications' : 'Enregistrer l\'incident' }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Supprimer un incident --}}
    <flux:modal wire:model.self="showDeleteIncidentModal" wire:key="incident-delete-modal" class="w-full max-w-md">
        @if ($showDeleteIncidentModal && $this->incidentToDelete)
            <div class="space-y-4">
                <flux:heading size="lg">Supprimer cet incident ?</flux:heading>
                <flux:text>
                    « {{ $this->incidentToDelete['title'] }} » sera supprimé avec le suivi de ses {{ $this->incidentToDelete['customersCount'] }} client(s) touché(s) (états, notes, compensations). Cette action est définitive.
                </flux:text>
                <div class="flex justify-end gap-2">
                    <flux:button variant="ghost" wire:click="closeDeleteIncidentModal">Annuler</flux:button>
                    <flux:button variant="danger" wire:click="confirmDeleteIncident">Supprimer</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Description complète --}}
    <flux:modal wire:model.self="showDescriptionModal" wire:key="incident-description-modal" class="w-full max-w-lg">
        @if ($showDescriptionModal && $this->describedIncident)
            <div class="space-y-4">
                <flux:heading size="lg">{{ $this->describedIncident['title'] }}</flux:heading>
                <flux:text class="whitespace-pre-line">{{ $this->describedIncident['description'] }}</flux:text>
                <div class="flex justify-end">
                    <flux:button variant="ghost" wire:click="closeDescriptionModal">Fermer</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Clients touchés --}}
    <flux:modal wire:model.self="showCustomersModal" wire:key="incident-customers-modal" class="w-full max-w-5xl">
        @if ($showCustomersModal)
            @php($viewedIncident = $this->viewedIncident)
            @if ($viewedIncident === null)
                <flux:heading size="lg">Incident introuvable</flux:heading>
            @else
                <div class="space-y-5">
                    <div>
                        <flux:heading size="lg">{{ $viewedIncident['title'] }}</flux:heading>
                        <flux:text class="mt-1">
                            {{ $viewedIncident['typeName'] }} · {{ $viewedIncident['occurredAtLabel'] }} · {{ $viewedIncident['departLabel'] }}@if ($viewedIncident['busName']) · {{ $viewedIncident['busName'] }}@endif
                        </flux:text>
                        @if ($viewedIncident['description'])
                            <flux:text class="mt-2 whitespace-pre-line">{{ $viewedIncident['description'] }}</flux:text>
                        @endif
                    </div>

                    <div>
                        <flux:button size="sm" icon="user-plus" wire:click="toggleAddCustomerForm">Ajouter un client</flux:button>

                        @if ($showAddCustomerForm)
                            <div class="mt-3 space-y-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                                <flux:field>
                                    <flux:label>Rechercher un client (nom ou numéro de téléphone)</flux:label>
                                    <flux:input wire:model.live.debounce.300ms="addCustomerSearchQuery" icon="magnifying-glass" placeholder="3 caractères minimum" autocomplete="off" clearable />
                                    <flux:error name="addCustomerSearchQuery" />
                                </flux:field>

                                @if (mb_strlen(trim($addCustomerSearchQuery)) >= 3 && count($this->addCustomerSearchResults) === 0)
                                    <flux:text class="text-sm">Aucun client trouvé (ou déjà dans cet incident).</flux:text>
                                @endif

                                @foreach ($this->addCustomerSearchResults as $searchedCustomer)
                                    <button type="button" wire:key="incident-add-customer-{{ $searchedCustomer['id'] }}" wire:click="addCustomerToViewedIncident({{ $searchedCustomer['id'] }})" class="flex w-full items-center justify-between rounded-lg border border-zinc-200 px-3 py-2 text-left hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">
                                        <span>
                                            <span class="block font-medium">{{ $searchedCustomer['fullName'] }} · {{ $searchedCustomer['phoneNumber'] }}</span>
                                            <span class="block text-xs text-zinc-500">{{ $searchedCustomer['bookingLabel'] }}@if ($searchedCustomer['customerSinceLabel']) · client depuis {{ $searchedCustomer['customerSinceLabel'] }}@endif</span>
                                        </span>
                                        <span class="text-xs font-medium text-indigo-600">Ajouter</span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    @php($selectedCustomerIds = $this->selectedCustomerIdsOfViewedIncident)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <flux:badge color="zinc">{{ count($selectedCustomerIds) }} sélectionné(s)</flux:badge>
                            <flux:button size="xs" variant="ghost" wire:click="selectAllIncidentCustomers">Tout sélectionner</flux:button>
                            <flux:button size="xs" variant="ghost" wire:click="clearSelectedIncidentCustomers">Tout désélectionner</flux:button>
                        </div>

                        @if (count($selectedCustomerIds) > 0)
                            <div class="flex flex-wrap gap-2">
                                <flux:button size="sm" icon="document-arrow-down" target="_blank"
                                             :href="route('back-office.incidents.customers-export', ['incident' => $viewedIncident['id'], 'format' => 'pdf', 'customers' => implode(',', $selectedCustomerIds)])">
                                    Exporter en PDF
                                </flux:button>
                                <flux:button size="sm" icon="document-text"
                                             :href="route('back-office.incidents.customers-export', ['incident' => $viewedIncident['id'], 'format' => 'text', 'customers' => implode(',', $selectedCustomerIds)])">
                                    Exporter en texte
                                </flux:button>
                                <flux:dropdown>
                                    <flux:button size="sm" icon="arrow-path" icon:trailing="chevron-down">Changer l'état</flux:button>
                                    <flux:menu>
                                        @foreach (\App\Enums\IncidentFollowUpStatus::cases() as $followUpStatus)
                                            <flux:menu.item :icon="$followUpStatus->icon()" wire:click="setFollowUpStatusForSelectedCustomers('{{ $followUpStatus->value }}')">{{ $followUpStatus->label() }}</flux:menu.item>
                                        @endforeach
                                    </flux:menu>
                                </flux:dropdown>
                                <flux:button size="sm" icon="chat-bubble-left-ellipsis" variant="primary" wire:click="openSmsModalForSelectedCustomers">
                                    Envoyer un SMS
                                </flux:button>
                                @if (\App\Enums\PermissionName::ManageCustomerDiscounts->allowedForCurrentUser())
                                    <flux:button size="sm" icon="receipt-percent" variant="primary" color="green" wire:click="openDiscountModalForSelectedCustomers">
                                        Accorder une réduction de ticket
                                    </flux:button>
                                @endif
                                <flux:button size="sm" icon="user-minus" variant="danger"
                                             wire:click="removeSelectedCustomers"
                                             wire:confirm="Retirer {{ count($selectedCustomerIds) }} client(s) de cet incident ? Leur suivi (état, notes, compensation) sera supprimé.">
                                    Retirer
                                </flux:button>
                                <flux:button size="sm" icon="clipboard-document" wire:click="toggleContactFormat">
                                    Format de contact
                                </flux:button>
                            </div>
                        @else
                            <flux:text class="text-sm">Cochez des clients pour les exporter.</flux:text>
                        @endif
                    </div>

                    @if ($showContactFormat && count($selectedCustomerIds) > 0)
                        <div x-data="{ copied: false }" class="space-y-3">
                            <flux:field>
                                <flux:label>{{ count($this->selectedCustomerContactNumbers) }} numéro(s)</flux:label>
                                <flux:textarea readonly rows="3" class="font-mono text-xs" x-ref="incidentContactNumbers">{{ implode(',', $this->selectedCustomerContactNumbers) }}</flux:textarea>
                            </flux:field>
                            <flux:button
                                icon="clipboard-document"
                                variant="primary"
                                size="sm"
                                x-on:click="navigator.clipboard.writeText($refs.incidentContactNumbers.value).then(() => { copied = true; setTimeout(() => copied = false, 2000); })"
                            >
                                <span x-text="copied ? 'Copié !' : 'Copier les numéros'"></span>
                            </flux:button>
                        </div>
                    @endif

                    <div class="overflow-x-auto">
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column class="w-8"></flux:table.column>
                                <flux:table.column>Client</flux:table.column>
                                <flux:table.column>Contacter</flux:table.column>
                                <flux:table.column>État du traitement</flux:table.column>
                                <flux:table.column>Notes (réaction du client…)</flux:table.column>
                                <flux:table.column>Compensation décidée</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @foreach ($this->viewedIncidentCustomerRows as $customerRow)
                                    <flux:table.row wire:key="incident-customer-{{ $customerRow['id'] }}">
                                        <flux:table.cell>
                                            <flux:checkbox wire:model.live="selectedIncidentCustomerIds" value="{{ $customerRow['id'] }}" aria-label="Sélectionner {{ $customerRow['fullName'] }}" />
                                        </flux:table.cell>
                                        <flux:table.cell variant="strong">
                                            <div>{{ $customerRow['fullName'] }}</div>
                                            <div class="text-xs font-normal text-zinc-500">
                                                @if ($customerRow['seatNumber']) siège {{ $customerRow['seatNumber'] }} @endif
                                                @if ($customerRow['busName']) · {{ $customerRow['busName'] }} @endif
                                            </div>
                                            @foreach ($customerRow['discounts'] as $customerRowDiscount)
                                                <div class="text-xs font-normal text-green-700 dark:text-green-400">
                                                    Réduction {{ number_format($customerRowDiscount['amount'], 0, ',', ' ') }} F · {{ $customerRowDiscount['isUsed'] ? 'utilisée' : 'à utiliser' }}{{ $customerRowDiscount['wasNotified'] ? ' · client prévenu' : ' · client non prévenu' }}
                                                </div>
                                            @endforeach
                                            @if ($customerRow['otherDepartLabel'])
                                                <div class="text-xs font-normal text-indigo-600 dark:text-indigo-400">départ : {{ $customerRow['otherDepartLabel'] }}</div>
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell class="whitespace-nowrap">
                                            <div class="font-medium">{{ $customerRow['phoneNumber'] }}</div>
                                            <div class="mt-1 flex gap-2">
                                                <flux:button size="xs" icon="phone" href="tel:{{ $customerRow['phoneNumber'] }}">Appeler</flux:button>
                                                <flux:button size="xs" icon="chat-bubble-left-ellipsis" wire:click="openSmsModal({{ $customerRow['id'] }})">SMS</flux:button>
                                            </div>
                                        </flux:table.cell>
                                        <flux:table.cell>
                                            <flux:select
                                                size="sm"
                                                aria-label="Suivi de {{ $customerRow['fullName'] }}"
                                                wire:change="setFollowUpStatus({{ $customerRow['id'] }}, $event.target.value)"
                                            >
                                                @foreach (\App\Enums\IncidentFollowUpStatus::cases() as $followUpStatus)
                                                    <flux:select.option value="{{ $followUpStatus->value }}" :selected="$customerRow['followUpStatus'] === $followUpStatus">{{ $followUpStatus->label() }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                            @if ($customerRow['statusUpdatedAtLabel'])
                                                <div class="mt-1 text-xs text-zinc-500">mis à jour le {{ $customerRow['statusUpdatedAtLabel'] }}</div>
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell>
                                            <flux:textarea
                                                rows="2"
                                                aria-label="Notes sur {{ $customerRow['fullName'] }}"
                                                placeholder="Ex. a demandé un remboursement"
                                                wire:change="saveCustomerNotes({{ $customerRow['id'] }}, $event.target.value)"
                                            >{{ $customerRow['notes'] }}</flux:textarea>
                                        </flux:table.cell>
                                        <flux:table.cell>
                                            <flux:textarea
                                                rows="2"
                                                aria-label="Compensation pour {{ $customerRow['fullName'] }}"
                                                placeholder="Ex. billet gratuit, -20 %"
                                                wire:change="saveCompensationDecision({{ $customerRow['id'] }}, $event.target.value)"
                                            >{{ $customerRow['compensationDecision'] }}</flux:textarea>
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    </div>

                    <flux:text class="text-xs">La compensation est seulement notée ici : aucun remboursement ni billet n'est émis automatiquement.</flux:text>

                    <div class="flex justify-end">
                        <flux:button variant="ghost" wire:click="closeCustomersModal">Fermer</flux:button>
                    </div>
                </div>
            @endif
        @endif
    </flux:modal>

    {{-- Envoyer un SMS à un client touché --}}
    <flux:modal wire:model.self="showSmsModal" wire:key="incident-sms-modal" class="w-full max-w-lg">
        @if ($showSmsModal && count($this->smsRecipients) > 0)
            <form wire:submit="sendSmsToRecipients" class="space-y-4" x-data="{
                insertPlaceholder(placeholder) {
                    const field = this.$refs.smsMessageField;
                    const start = field.selectionStart ?? field.value.length;
                    const end = field.selectionEnd ?? field.value.length;
                    field.value = field.value.slice(0, start) + placeholder + field.value.slice(end);
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                    field.focus();
                    field.setSelectionRange(start + placeholder.length, start + placeholder.length);
                }
            }">
                <div>
                    <flux:heading size="lg">Envoyer un SMS</flux:heading>
                    @if (count($this->smsRecipients) === 1)
                        <flux:text class="mt-1">À {{ $this->smsRecipients[0]['fullName'] }} · {{ $this->smsRecipients[0]['phoneNumber'] }}</flux:text>
                    @else
                        <flux:text class="mt-1">À {{ count($this->smsRecipients) }} clients : {{ collect($this->smsRecipients)->pluck('fullName')->join(', ') }}</flux:text>
                    @endif
                </div>

                <flux:field>
                    <flux:label>Message</flux:label>
                    <flux:textarea wire:model.live.debounce.300ms="smsMessage" x-ref="smsMessageField" rows="5" />
                    <flux:error name="smsMessage" />
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <flux:text class="text-xs">Insérer :</flux:text>
                        @foreach (\App\Livewire\BackOffice\IncidentList::SMS_PLACEHOLDERS as $smsPlaceholder)
                            <flux:button type="button" size="xs" x-on:click="insertPlaceholder('{{ $smsPlaceholder }}')">{{ $smsPlaceholder }}</flux:button>
                        @endforeach
                    </div>
                </flux:field>

                <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800">
                    <flux:text class="text-xs font-medium uppercase">{{ count($this->smsRecipients) > 1 ? 'Aperçu pour '.$this->smsRecipients[0]['fullName'] : 'Aperçu du SMS envoyé' }}</flux:text>
                    <flux:text class="mt-1 whitespace-pre-line">{{ $this->smsPreview }}</flux:text>
                    <flux:text class="mt-2 text-xs">{{ mb_strlen($this->smsPreview) }} / {{ \App\Livewire\BackOffice\IncidentList::SMS_MAX_LENGTH }} caractères</flux:text>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:button type="button" variant="ghost" wire:click="closeSmsModal">Annuler</flux:button>
                    <flux:button type="submit" variant="primary" icon="paper-airplane" wire:loading.attr="disabled" wire:target="sendSmsToRecipients">{{ count($this->smsRecipients) > 1 ? 'Envoyer à '.count($this->smsRecipients).' clients' : 'Envoyer le SMS' }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Accorder une réduction de ticket aux clients cochés --}}
    <flux:modal wire:model.self="showDiscountModal" wire:key="incident-discount-modal" class="w-full max-w-lg">
        @if ($showDiscountModal && count($this->discountRecipients) > 0)
            @php($discountRecipients = $this->discountRecipients)
            <form wire:submit="submitDiscountForm" class="space-y-4">
                <div>
                    <flux:heading size="lg">Accorder une réduction de ticket</flux:heading>
                    <flux:text class="mt-1">
                        {{ count($discountRecipients) === 1 ? $discountRecipients[0]['fullName'] : count($discountRecipients).' clients : '.collect($discountRecipients)->pluck('fullName')->join(', ') }}
                    </flux:text>
                </div>

                @if (collect($discountRecipients)->contains('hasDiscountAlready', true))
                    <flux:callout variant="warning" icon="exclamation-triangle">
                        <flux:callout.text>{{ collect($discountRecipients)->where('hasDiscountAlready', true)->pluck('fullName')->join(', ') }} : réduction déjà accordée pour cet incident, ces clients seront ignorés.</flux:callout.text>
                    </flux:callout>
                @endif

                @if (! $isConfirmingDiscount)
                    <flux:text class="text-sm">La réduction est déduite automatiquement du prochain ticket payé par chaque client.</flux:text>

                    <flux:field>
                        <flux:label>Montant de la réduction (F) par client</flux:label>
                        <x-back-office.money-input property="discountAmount" :value="$discountAmount === null ? '' : number_format($discountAmount, 0, ',', ' ')" />
                        <flux:error name="discountAmount" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Motif (visible par le client)</flux:label>
                        <flux:input wire:model.live.debounce.300ms="discountReason" maxlength="255" placeholder="Ex : Bus tombé en panne" />
                        <flux:error name="discountReason" />
                    </flux:field>

                    <flux:field variant="inline">
                        <flux:checkbox wire:model.live="notifyCustomersOfDiscount" />
                        <flux:label>Envoyer une notification (SMS) aux clients</flux:label>
                    </flux:field>

                    @if ($notifyCustomersOfDiscount)
                        <flux:callout variant="danger" icon="exclamation-triangle">
                            <flux:callout.heading>Attention : un SMS ne peut pas être rattrapé</flux:callout.heading>
                            <flux:callout.text>Si le montant est faux, les clients auront déjà reçu le SMS et il faudra corriger auprès d'eux. Retapez le montant pour vérifier.</flux:callout.text>
                        </flux:callout>

                        <flux:field>
                            <flux:label>Retapez le montant de la réduction (F)</flux:label>
                            <x-back-office.money-input property="discountAmountRepeated" :value="$discountAmountRepeated === null ? '' : number_format($discountAmountRepeated, 0, ',', ' ')" />
                            <flux:error name="discountAmountRepeated" />
                        </flux:field>
                    @endif

                    <div class="flex justify-end gap-2">
                        <flux:button type="button" variant="ghost" wire:click="closeDiscountModal">Annuler</flux:button>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="submitDiscountForm">{{ $notifyCustomersOfDiscount ? 'Continuer' : 'Accorder la réduction' }}</flux:button>
                    </div>
                @else
                    <flux:callout variant="danger" icon="exclamation-triangle">
                        <flux:callout.heading>Confirmez avant l'envoi</flux:callout.heading>
                        <flux:callout.text>
                            {{ count($discountRecipients) }} client{{ count($discountRecipients) > 1 ? 's' : '' }} recevr{{ count($discountRecipients) > 1 ? 'ont' : 'a' }} immédiatement ce SMS. Cette action est définitive : relisez le montant et le motif.
                        </flux:callout.text>
                    </flux:callout>

                    <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800">
                        <flux:text class="whitespace-pre-line">Une réduction de {{ number_format((int) $discountAmount, 0, ',', ' ') }} F est accordée à {{ count($discountRecipients) === 1 ? 'ce client' : 'ces '.count($discountRecipients).' clients' }} sur le prochain ticket, pour motif : {{ $discountReason }}</flux:text>
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:button type="button" variant="ghost" wire:click="backToDiscountForm">Retour</flux:button>
                        <flux:button type="submit" variant="danger" icon="paper-airplane" wire:loading.attr="disabled" wire:target="submitDiscountForm">Confirmer : accorder et envoyer le SMS</flux:button>
                    </div>
                @endif
            </form>
        @endif
    </flux:modal>

    {{-- Types d'incident --}}
    <flux:modal wire:model.self="showTypesModal" wire:key="incident-types-modal" class="w-full max-w-lg">
        @if ($showTypesModal)
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">Types d'incident</flux:heading>
                    <flux:text class="mt-1">Ajoutez, renommez ou supprimez les types proposés quand vous rapportez un incident.</flux:text>
                </div>

                <form wire:submit="saveType" class="flex items-start gap-2">
                    <div class="flex-1">
                        <flux:input wire:model="typeName" placeholder="{{ $editingTypeId ? 'Nouveau nom du type' : 'Nom du nouveau type' }}" aria-label="Nom du type" />
                        <flux:error name="typeName" />
                    </div>
                    <flux:button type="submit" variant="primary">{{ $editingTypeId ? 'Enregistrer' : 'Ajouter' }}</flux:button>
                    @if ($editingTypeId)
                        <flux:button variant="ghost" wire:click="cancelTypeEdit">Annuler</flux:button>
                    @endif
                </form>

                <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($this->incidentTypeRows as $typeRow)
                        <li class="flex items-center justify-between gap-3 py-2" wire:key="incident-type-{{ $typeRow['id'] }}">
                            <div>
                                <span class="font-medium">{{ $typeRow['name'] }}</span>
                                <span class="ml-2 text-xs text-zinc-500">{{ $typeRow['incidentsCount'] }} incident(s)</span>
                            </div>
                            <div class="flex items-center gap-2">
                                <x-back-office.edit-button wire:click="editType({{ $typeRow['id'] }})" label="Renommer le type" />
                                <x-back-office.delete-button
                                    wire:click="deleteType({{ $typeRow['id'] }})"
                                    wire:confirm="Supprimer le type « {{ $typeRow['name'] }} » ?"
                                    label="Supprimer le type"
                                />
                            </div>
                        </li>
                    @endforeach
                </ul>

                <div class="flex justify-end">
                    <flux:button variant="ghost" wire:click="closeTypesModal">Fermer</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
