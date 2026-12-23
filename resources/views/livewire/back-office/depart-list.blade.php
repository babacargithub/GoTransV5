<div class="mx-auto w-full max-w-5xl">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Liste des départs</flux:heading>
            <flux:text class="mt-1">{{ $showPastDeparts ? 'Départs passés' : 'Départs à venir' }}</flux:text>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2">
            <flux:button
                :href="route('back-office.point-deps.create')"
                variant="filled"
                icon="map-pin"
            >
                Nouveau point de départ
            </flux:button>

            <flux:button
                :href="route('back-office.departs.create')"
                variant="primary"
                icon="plus"
            >
                Nouveau départ
            </flux:button>
        </div>
    </div>

    <x-flash-toasts />

    <div class="mt-6 flex flex-wrap items-end justify-between gap-4">
        <flux:select wire:model.live="trajetFilter" class="max-w-xs" aria-label="Filtrer par trajet">
            <flux:select.option value="">Tous les trajets</flux:select.option>
            @foreach ($this->trajetFilterOptions as $trajetOption)
                <flux:select.option :value="$trajetOption['id']" wire:key="trajet-filter-{{ $trajetOption['id'] }}">{{ $trajetOption['name'] }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:switch wire:model.live="showPastDeparts" label="Départs passés" />
    </div>

    <flux:separator class="my-6" variant="subtle" />

    <div class="space-y-4">
        @forelse ($this->departRows as $depart)
            <flux:card class="space-y-4" wire:key="depart-{{ $depart['id'] }}">
                <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                    <div class="min-w-0">
                        <flux:heading size="lg">{{ $depart['name'] }}</flux:heading>
                        <flux:text class="mt-1 text-sm">
                            {{ \Illuminate\Support\Carbon::parse($depart['date'])->isoFormat('dddd D MMMM YYYY [à] HH[h]mm') }}
                        </flux:text>
                    </div>

                    <div class="ms-auto flex flex-wrap items-center justify-end gap-2">
                        <flux:tooltip content="Ajouter un bus">
                            <flux:button
                                :href="route('back-office.departs.add-bus', $depart['id'])"
                                size="sm"
                                icon="bus"
                                variant="primary"
                                aria-label="Ajouter un bus"
                            />
                        </flux:tooltip>

                        <flux:tooltip content="Ventes de billets">
                            <flux:button
                                size="sm"
                                icon="banknotes"
                                variant="filled"
                                aria-label="Ventes de billets"
                                wire:click="openTicketSales({{ $depart['id'] }})"
                            />
                        </flux:tooltip>

                        <flux:tooltip content="Modifier le départ">
                            <flux:button
                                :href="route('back-office.departs.edit', $depart['id'])"
                                wire:navigate
                                size="sm"
                                icon="pencil-square"
                                variant="filled"
                                aria-label="Modifier le départ"
                            />
                        </flux:tooltip>

                        <flux:dropdown position="bottom" align="end">
                            <flux:button size="sm" icon="ellipsis-vertical" variant="subtle" inset="right" aria-label="Plus d'actions" />

                            <flux:menu class="space-y-1">
                                <flux:menu.item
                                    icon="document-chart-bar"
                                    class="py-2 [&_[data-flux-menu-item-icon]]:!text-sky-500"
                                    :href="route('back-office.departs.cost-report', $depart['id'])"
                                    wire:navigate
                                >
                                    {{ in_array((int) $depart['id'], $this->departIdsWithCostReport, true) ? 'Voir le bilan' : 'Enregistrer le bilan' }}
                                </flux:menu.item>
                                <flux:menu.item
                                    icon="chart-pie"
                                    class="py-2 [&_[data-flux-menu-item-icon]]:!text-violet-500"
                                    wire:click="openBookingsRepartition({{ $depart['id'] }})"
                                >
                                    Répartition des clients
                                </flux:menu.item>
                                <flux:menu.item
                                    icon="queue-list"
                                    class="py-2 [&_[data-flux-menu-item-icon]]:!text-rose-500"
                                    wire:click="openWaitingCustomers({{ $depart['id'] }})"
                                >
                                    Listes d'attente
                                </flux:menu.item>
                                <flux:menu.item
                                    icon="clock"
                                    class="py-2 [&_[data-flux-menu-item-icon]]:!text-amber-500"
                                    wire:click="openScheduleManagement({{ $depart['id'] }})"
                                >
                                    Gestion des rendez-vous
                                </flux:menu.item>
                                <flux:menu.item
                                    icon="paper-airplane"
                                    class="py-2 [&_[data-flux-menu-item-icon]]:!text-emerald-500"
                                    :href="route('back-office.departs.schedule-notifications', $depart['id'])"
                                    wire:navigate
                                >
                                    Envoi des rendez-vous
                                </flux:menu.item>
                                @if (! in_array((int) $depart['id'], $this->arrivedDepartIds, true) && \App\Enums\PermissionName::MarkDepartArrived->allowedForCurrentUser())
                                    <flux:menu.item
                                        icon="flag"
                                        class="py-2 [&_[data-flux-menu-item-icon]]:!text-teal-500"
                                        wire:click="askToMarkDepartArrived({{ $depart['id'] }})"
                                    >
                                        Marquer comme arrivé
                                    </flux:menu.item>
                                @endif
                                @if (in_array((int) $depart['id'], $this->arrivedDepartIds, true))
                                    @if (\App\Enums\PermissionName::ConductDepartFeedbackCalls->allowedForCurrentUser())
                                        <flux:menu.item
                                            icon="phone"
                                            class="py-2 [&_[data-flux-menu-item-icon]]:!text-teal-500"
                                            :href="route('back-office.depart-feedbacks.calls', ['depart' => $depart['id']])"
                                            wire:navigate
                                        >
                                            Appels d'avis clients
                                        </flux:menu.item>
                                    @endif
                                    @if (\App\Enums\PermissionName::ViewDepartFeedback->allowedForCurrentUser())
                                        <flux:menu.item
                                            icon="chart-bar"
                                            class="py-2 [&_[data-flux-menu-item-icon]]:!text-teal-500"
                                            :href="route('back-office.depart-feedbacks.report', ['depart' => $depart['id']])"
                                            wire:navigate
                                        >
                                            Résultats des avis
                                        </flux:menu.item>
                                    @endif
                                @endif
                                <flux:menu.separator />
                                <flux:menu.group heading="Exporter les réservations">
                                    <flux:menu.item
                                        icon="clipboard-document"
                                        class="py-2 [&_[data-flux-menu-item-icon]]:!text-sky-500"
                                        wire:click="openContactExport({{ $depart['id'] }})"
                                    >
                                        Format de contact
                                    </flux:menu.item>
                                    <flux:menu.item
                                        icon="document-text"
                                        class="py-2 [&_[data-flux-menu-item-icon]]:!text-emerald-600"
                                        :href="route('back-office.departs.bookings-export', ['depart' => $depart['id'], 'paye' => 1, 'format' => 'pdf'])"
                                        target="_blank"
                                    >
                                        Payés (PDF)
                                    </flux:menu.item>
                                    <flux:menu.item
                                        icon="document-text"
                                        class="py-2 [&_[data-flux-menu-item-icon]]:!text-emerald-600"
                                        :href="route('back-office.departs.bookings-export', ['depart' => $depart['id'], 'paye' => 0, 'format' => 'pdf'])"
                                        target="_blank"
                                    >
                                        Non payés (PDF)
                                    </flux:menu.item>
                                    <flux:menu.item
                                        icon="document"
                                        class="py-2 [&_[data-flux-menu-item-icon]]:!text-indigo-500"
                                        :href="route('back-office.departs.bookings-export', ['depart' => $depart['id'], 'paye' => 1, 'format' => 'text'])"
                                    >
                                        Payés (texte)
                                    </flux:menu.item>
                                    <flux:menu.item
                                        icon="document"
                                        class="py-2 [&_[data-flux-menu-item-icon]]:!text-indigo-500"
                                        :href="route('back-office.departs.bookings-export', ['depart' => $depart['id'], 'paye' => 0, 'format' => 'text'])"
                                    >
                                        Non payés (texte)
                                    </flux:menu.item>
                                    <flux:menu.item
                                        icon="arrow-down-tray"
                                        class="py-2 [&_[data-flux-menu-item-icon]]:!text-zinc-500"
                                        :href="route('back-office.departs.bookings-export', $depart['id'])"
                                        target="_blank"
                                    >
                                        Toutes (PDF)
                                    </flux:menu.item>
                                </flux:menu.group>
                                <flux:menu.separator />
                                <flux:menu.item
                                    icon="x-circle"
                                    variant="danger"
                                    class="py-2"
                                    wire:click="askToCancelDepart({{ $depart['id'] }})"
                                >
                                    Annuler ce départ
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                </div>

                <flux:separator variant="subtle" />

                <div class="space-y-2">
                    @forelse ($depart['buses'] as $bus)
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700" wire:key="bus-{{ $bus['id'] }}">
                            <div class="flex items-center gap-1.5">
                                <flux:text class="font-medium">{{ $bus['name'] }}</flux:text>

                                @if ($bus['closed'])
                                    <flux:tooltip content="Fermé">
                                        <flux:icon.lock-closed variant="micro" class="text-zinc-400 dark:text-zinc-500" />
                                    </flux:tooltip>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-1.5">
                                <flux:tooltip content="Réservations">
                                    <flux:badge size="sm" color="blue" icon="user-group">
                                        {{ $bus['numberOfBookings'] }}
                                    </flux:badge>
                                </flux:tooltip>

                                <flux:tooltip content="Billets payés">
                                    <flux:badge size="sm" color="green" icon="ticket">
                                        {{ $bus['numberOfTicketSold'] }}
                                    </flux:badge>
                                </flux:tooltip>

                                <flux:tooltip content="Places réservées">
                                    <flux:badge size="sm" color="amber" icon="check-circle">
                                        {{ $bus['numberOfBookedSeats'] }}
                                    </flux:badge>
                                </flux:tooltip>

                                <flux:tooltip content="Voir les réservations">
                                    <flux:button
                                        :href="route('back-office.buses.bookings', $bus['id'])"
                                        size="xs"
                                        variant="primary"
                                        icon="eye"
                                        aria-label="Voir les réservations"
                                        class="[--color-accent:var(--color-indigo-700)] [--color-accent-foreground:var(--color-white)] dark:[--color-accent:var(--color-indigo-600)]"
                                    />
                                </flux:tooltip>

                                @include('livewire.back-office.partials.bus-actions-menu', ['bus' => $bus, 'depart' => $depart])
                            </div>
                        </div>
                    @empty
                        <flux:text class="text-sm text-zinc-500 dark:text-zinc-400">
                            Aucun bus pour ce départ.
                        </flux:text>
                    @endforelse
                </div>
            </flux:card>
        @empty
            <flux:callout icon="information-circle">
                <flux:callout.heading>{{ $showPastDeparts ? 'Aucun départ passé' : 'Aucun départ à venir' }}</flux:callout.heading>
                <flux:callout.text>
                    {{ $trajetFilter !== '' ? 'Aucun départ ne correspond à ce trajet.' : 'Les nouveaux départs apparaîtront ici une fois créés.' }}
                </flux:callout.text>
            </flux:callout>
        @endforelse
    </div>

    @if ($this->departsPage->hasPages())
        <div class="mt-6">
            <flux:pagination :paginator="$this->departsPage" />
        </div>
    @endif

    {{-- Ventes de billets --}}
    <flux:modal wire:model.self="showTicketSalesModal" wire:key="ticket-sales-modal" class="w-full max-w-lg">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Ventes de billets</flux:heading>
                <flux:text class="mt-1">{{ $this->ticketSalesDepartLabel() }}</flux:text>
            </div>

            @php($ticketSalesRows = $this->ticketSalesRows)

            @if (count($ticketSalesRows) === 0)
                <flux:callout icon="information-circle">
                    <flux:callout.text>Aucun billet vendu pour cette sélection.</flux:callout.text>
                </flux:callout>
            @else
                <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800">
                    <flux:text size="sm">Total encaissé</flux:text>
                    <flux:heading size="xl">{{ number_format($this->ticketSalesTotal(), 0, ',', ' ') }} FCFA</flux:heading>
                </div>

                <div class="overflow-x-auto">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>Vendu par</flux:table.column>
                            <flux:table.column align="end">Total</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($ticketSalesRows as $ticketSaleRow)
                                <flux:table.row wire:key="ticket-sale-{{ $loop->index }}">
                                    <flux:table.cell variant="strong">{{ $ticketSaleRow['soldBy'] ?? 'Non renseigné' }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ number_format($ticketSaleRow['total'], 0, ',', ' ') }} FCFA</flux:table.cell>
                                </flux:table.row>
                            @endforeach

                            <flux:table.row wire:key="ticket-sale-total">
                                <flux:table.cell variant="strong">Total</flux:table.cell>
                                <flux:table.cell align="end" variant="strong">
                                    {{ number_format($this->ticketSalesTotal(), 0, ',', ' ') }} FCFA
                                </flux:table.cell>
                            </flux:table.row>
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif

            <div class="flex justify-end">
                <flux:button variant="ghost" wire:click="closeTicketSales">Fermer</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Gestion des sièges --}}
    <flux:modal wire:model.self="showBusSeatsModal" wire:key="bus-seats-modal" class="w-full max-w-2xl">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Gestion des sièges</flux:heading>
                <flux:text class="mt-1">{{ $this->busSeatsBusLabel() }}</flux:text>
            </div>

            @php($busSeatStatistics = $this->busSeatStatistics())

            <div class="flex flex-wrap gap-2">
                <flux:badge color="green" icon="check-circle">Libre : {{ $busSeatStatistics['free'] }}</flux:badge>
                <flux:badge color="amber" icon="user">Réservé : {{ $busSeatStatistics['booked'] }}</flux:badge>
                <flux:badge color="red" icon="lock-closed">Verrouillé : {{ $busSeatStatistics['locked'] }}</flux:badge>
                <flux:badge color="zinc">Total : {{ $busSeatStatistics['total'] }}</flux:badge>
            </div>

            @if ($busSeatsFlashMessage)
                <flux:callout variant="success" icon="check-circle">
                    <flux:callout.text>{{ $busSeatsFlashMessage }}</flux:callout.text>
                </flux:callout>
            @endif

            <div class="flex flex-wrap items-center gap-2">
                <flux:button
                    size="sm"
                    variant="filled"
                    icon="lock-open"
                    wire:click="freeStuckBusSeats"
                    wire:loading.attr="disabled"
                    wire:target="freeStuckBusSeats"
                >
                    Libérer les sièges bloqués
                </flux:button>

                @if (count($selectedBusSeatIds) > 0)
                    <flux:badge color="blue">{{ count($selectedBusSeatIds) }} sélectionné(s)</flux:badge>
                    <flux:button size="sm" variant="primary" wire:click="performBusSeatsBulkAction('book')">Réserver</flux:button>
                    <flux:button size="sm" variant="filled" wire:click="performBusSeatsBulkAction('unbook')">Libérer</flux:button>
                    <flux:button size="sm" variant="danger" wire:click="performBusSeatsBulkAction('lock')">Verrouiller</flux:button>
                    <flux:button size="sm" variant="filled" wire:click="performBusSeatsBulkAction('unlock')">Déverrouiller</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="clearBusSeatSelection">Effacer</flux:button>
                @endif
            </div>

            @php($busSeatRows = $this->busSeatRows)

            @if (count($busSeatRows) === 0)
                <flux:callout icon="information-circle">
                    <flux:callout.text>Aucun siège pour ce bus.</flux:callout.text>
                </flux:callout>
            @else
                <div class="grid grid-cols-[repeat(auto-fill,minmax(3.5rem,1fr))] gap-2">
                    @foreach ($busSeatRows as $busSeatRow)
                        @php($isSelected = in_array($busSeatRow['id'], $selectedBusSeatIds, true))
                        <button
                            type="button"
                            wire:key="bus-seat-{{ $busSeatRow['id'] }}"
                            wire:click="toggleBusSeatSelection({{ $busSeatRow['id'] }})"
                            @class([
                                'flex flex-col items-center justify-center rounded-lg border-2 px-1 py-2 text-xs font-semibold transition',
                                'border-blue-500 ring-2 ring-blue-500/40' => $isSelected,
                                'border-red-400 bg-red-50 text-red-700 dark:border-red-500 dark:bg-red-500/10 dark:text-red-300' => ! $isSelected && $busSeatRow['locked'],
                                'border-amber-400 bg-amber-50 text-amber-700 dark:border-amber-500 dark:bg-amber-500/10 dark:text-amber-300' => ! $isSelected && ! $busSeatRow['locked'] && $busSeatRow['booked'],
                                'border-emerald-400 bg-emerald-50 text-emerald-700 dark:border-emerald-500 dark:bg-emerald-500/10 dark:text-emerald-300' => ! $isSelected && ! $busSeatRow['locked'] && ! $busSeatRow['booked'],
                            ])
                        >
                            <flux:icon :icon="$busSeatRow['locked'] ? 'lock-closed' : ($busSeatRow['booked'] ? 'user' : 'check-circle')" variant="mini" />
                            {{ $busSeatRow['name'] }}
                        </button>
                    @endforeach
                </div>
            @endif

            <div class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                <flux:button size="sm" variant="filled" icon="arrows-up-down" wire:click="toggleBusSeatCountForm">
                    Ajouter/Enlever des sièges
                </flux:button>

                @if ($showBusSeatCountForm)
                    <form wire:submit="applyBusSeatCountChange" class="space-y-3">
                        <flux:radio.group wire:model="busSeatCountChangeType" variant="segmented" size="sm">
                            <flux:radio value="add" label="Ajouter" />
                            <flux:radio value="remove" label="Enlever" />
                        </flux:radio.group>

                        <flux:input
                            type="number"
                            min="1"
                            max="100"
                            wire:model="busSeatCountChangeAmount"
                            label="Nombre de sièges"
                            placeholder="Ex : 2"
                        />

                        @if ($busSeatCountErrorMessage)
                            <flux:callout variant="danger" icon="exclamation-triangle">
                                <flux:callout.text>{{ $busSeatCountErrorMessage }}</flux:callout.text>
                            </flux:callout>
                        @endif

                        <flux:button type="submit" size="sm" variant="primary" wire:loading.attr="disabled" wire:target="applyBusSeatCountChange">
                            Valider
                        </flux:button>
                    </form>
                @endif
            </div>

            <div class="flex justify-end">
                <flux:button variant="ghost" wire:click="closeBusSeats">Fermer</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Listes d'attente --}}
    <flux:modal wire:model.self="showWaitingCustomersModal" wire:key="waiting-customers-modal" class="w-full max-w-3xl">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Liste d'attente</flux:heading>
                <flux:text class="mt-1">{{ $this->waitingCustomersDepartLabel() }}</flux:text>
            </div>

            @php($waitingCustomerRows = $this->waitingCustomerRows)

            @if (count($waitingCustomerRows) === 0)
                <flux:callout icon="information-circle">
                    <flux:callout.text>Aucun client en liste d'attente pour ce départ.</flux:callout.text>
                </flux:callout>
            @else
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <flux:badge color="amber">
                        {{ count($waitingCustomerRows) }} {{ count($waitingCustomerRows) > 1 ? 'clients en attente' : 'client en attente' }}
                    </flux:badge>

                    <div class="flex flex-wrap gap-2">
                        <flux:button size="sm" icon="document-arrow-down" target="_blank"
                                     :href="route('back-office.departs.waiting-customers-export', ['depart' => $waitingCustomersDepartId, 'format' => 'pdf'])">
                            Exporter en PDF
                        </flux:button>
                        <flux:button size="sm" icon="document-text"
                                     :href="route('back-office.departs.waiting-customers-export', ['depart' => $waitingCustomersDepartId, 'format' => 'text'])">
                            Exporter en texte
                        </flux:button>
                        <flux:button size="sm" icon="clipboard-document" wire:click="toggleWaitingCustomersContactFormat">
                            Format de contact
                        </flux:button>
                    </div>
                </div>

                @if ($showWaitingCustomersContactFormat)
                    <div x-data="{ copied: false }" class="space-y-3">
                        <flux:field>
                            <flux:label>{{ count($this->waitingCustomerContactNumbers) }} numéro(s)</flux:label>
                            <flux:textarea readonly rows="3" class="font-mono text-xs" x-ref="waitingContactNumbers">{{ implode(',', $this->waitingCustomerContactNumbers) }}</flux:textarea>
                        </flux:field>
                        <flux:button
                            icon="clipboard-document"
                            variant="primary"
                            size="sm"
                            x-on:click="navigator.clipboard.writeText($refs.waitingContactNumbers.value).then(() => { copied = true; setTimeout(() => copied = false, 2000); })"
                        >
                            <span x-text="copied ? 'Copié !' : 'Copier les numéros'"></span>
                        </flux:button>
                    </div>
                @endif

                <div class="overflow-x-auto">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>Client</flux:table.column>
                            <flux:table.column>Téléphone</flux:table.column>
                            <flux:table.column>Bus</flux:table.column>
                            <flux:table.column>Motif</flux:table.column>
                            <flux:table.column>Inscrit le</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($waitingCustomerRows as $waitingCustomerRow)
                                <flux:table.row wire:key="waiting-customer-{{ $waitingCustomerRow['id'] }}">
                                    <flux:table.cell variant="strong">{{ $waitingCustomerRow['fullName'] }}</flux:table.cell>
                                    <flux:table.cell>{{ $waitingCustomerRow['phoneNumber'] ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>{{ $waitingCustomerRow['busName'] ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>{{ $waitingCustomerRow['reasonLabel'] ?? '—' }}</flux:table.cell>
                                    <flux:table.cell class="whitespace-nowrap">{{ $waitingCustomerRow['bookedAt'] }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif

            <div class="flex justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeWaitingCustomers">Fermer</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Répartition des clients --}}
    <flux:modal wire:model.self="showBookingsRepartitionModal" wire:key="bookings-repartition-modal" class="w-full max-w-lg">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Répartition des clients</flux:heading>
                <flux:text class="mt-1">
                    {{ $this->bookingsRepartitionDepartLabel() }} — nombre de billets payés par point de départ
                </flux:text>
            </div>

            @php($bookingsRepartitionRows = $this->bookingsRepartitionRows)

            @if (count($bookingsRepartitionRows) === 0)
                <flux:callout icon="information-circle">
                    <flux:callout.text>Aucun billet payé pour cette sélection.</flux:callout.text>
                </flux:callout>
            @else
                <div class="overflow-x-auto">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>Point de départ</flux:table.column>
                            <flux:table.column align="end">Billets</flux:table.column>
                            <flux:table.column align="end">Cumul</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($bookingsRepartitionRows as $bookingsRepartitionRow)
                                <flux:table.row wire:key="repartition-{{ $loop->index }}">
                                    <flux:table.cell variant="strong">{{ $bookingsRepartitionRow['name'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ $bookingsRepartitionRow['bookingsCount'] }}</flux:table.cell>
                                    <flux:table.cell align="end" class="text-zinc-500 dark:text-zinc-400">{{ $bookingsRepartitionRow['cumulativeCount'] }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach

                            <flux:table.row wire:key="repartition-total">
                                <flux:table.cell variant="strong">Total</flux:table.cell>
                                <flux:table.cell align="end" variant="strong">{{ $this->bookingsRepartitionTotal() }}</flux:table.cell>
                                <flux:table.cell align="end" />
                            </flux:table.row>
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif

            <div class="flex justify-end">
                <flux:button variant="ghost" wire:click="closeBookingsRepartition">Fermer</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Gestion des rendez-vous --}}
    <flux:modal wire:model.self="showScheduleManagementModal" wire:key="schedule-management-modal" class="w-full max-w-2xl">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Gestion des rendez-vous</flux:heading>
                <flux:text class="mt-1">{{ $this->scheduleManagementDepartLabel() }}</flux:text>
            </div>

            <flux:field>
                <flux:label>Rendez-vous à gérer</flux:label>
                <flux:select wire:model.live="scheduleManagementScope">
                    <flux:select.option value="depart">Départ (tous les bus)</flux:select.option>
                    @foreach ($this->scheduleManagementBuses as $scheduleManagementBus)
                        <flux:select.option value="bus:{{ $scheduleManagementBus['id'] }}">
                            {{ $scheduleManagementBus['name'] }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </flux:field>

            @include('livewire.back-office.partials.schedule-management-widget', ['canAddAllStops' => $this->scheduleManagementScopeIsBus()])
        </div>
    </flux:modal>

    {{-- Marquer comme arrivé --}}
    <flux:modal wire:model.self="showMarkDepartArrivedModal" wire:key="mark-depart-arrived-modal" class="min-w-[22rem] max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Marquer ce départ comme arrivé ?</flux:heading>
                <flux:text class="mt-2">
                    Le départ {{ $this->markDepartArrivedLabel() }} sera marqué comme arrivé et ses clients seront ajoutés à la liste des appels d'avis.
                </flux:text>
            </div>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeMarkDepartArrivedModal">Retour</flux:button>
                <flux:button
                    variant="primary"
                    wire:click="confirmMarkDepartArrived"
                    wire:loading.attr="disabled"
                    wire:target="confirmMarkDepartArrived"
                >
                    Marquer comme arrivé
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Annuler ce départ --}}
    <flux:modal wire:model.self="showCancelDepartModal" wire:key="cancel-depart-modal" class="min-w-[22rem] max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Annuler ce départ ?</flux:heading>
                <flux:text class="mt-2">
                    Voulez-vous vraiment annuler le départ {{ $this->cancelDepartLabel() }} ? Cette action est irréversible.
                </flux:text>
            </div>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeCancelDepartModal">Retour</flux:button>
                <flux:button
                    variant="danger"
                    wire:click="confirmCancelDepart"
                    wire:loading.attr="disabled"
                    wire:target="confirmCancelDepart"
                >
                    Annuler le départ
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Transférer les réservations du bus --}}
    <flux:modal wire:model.self="showBusTransferModal" wire:key="bus-transfer-modal" class="w-full max-w-lg">
        <form wire:submit="confirmBusBookingsTransfer" class="space-y-6">
            <div>
                <flux:heading size="lg">Transférer les réservations</flux:heading>
                <flux:text class="mt-1">Bus source : {{ $this->transferSourceBusLabel() }}</flux:text>
            </div>

            @if ($busTransferErrorMessage)
                <flux:callout variant="danger" icon="exclamation-triangle">
                    <flux:callout.text>{{ $busTransferErrorMessage }}</flux:callout.text>
                </flux:callout>
            @endif

            <flux:field>
                <flux:label>Bus de destination</flux:label>
                <flux:select wire:model="transferTargetBusId" placeholder="Choisir un bus">
                    @foreach ($this->busTransferTargetOptions as $transferDepartOption)
                        <flux:select.option disabled>— {{ $transferDepartOption['label'] }} —</flux:select.option>
                        @foreach ($transferDepartOption['buses'] as $transferBusOption)
                            <flux:select.option :value="$transferBusOption['id']">
                                {{ $transferBusOption['name'] }} ({{ $transferBusOption['seatsLeft'] }} places libres)
                            </flux:select.option>
                        @endforeach
                    @endforeach
                </flux:select>
                <flux:error name="transferTargetBusId" />
            </flux:field>

            <flux:radio.group wire:model.live="transferType" label="Type de réservations à transférer">
                <flux:radio :value="1" label="Réservations non payées" />
                <flux:radio :value="2" label="Réservations payées" />
                <flux:radio :value="3" label="Toutes les réservations (payées & non)" />
            </flux:radio.group>

            @if ($transferType !== 3)
                <flux:field>
                    <flux:label>Nombre à transférer</flux:label>
                    <flux:input type="number" wire:model="transferCount" min="-1" />
                    <flux:description>-1 signifie que toutes les réservations du type choisi seront transférées.</flux:description>
                    <flux:error name="transferCount" />
                </flux:field>
            @endif

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeBusBookingsTransfer">Annuler</flux:button>
                <flux:button
                    type="submit"
                    variant="primary"
                    wire:loading.attr="disabled"
                    wire:target="confirmBusBookingsTransfer"
                >
                    Transférer
                </flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Supprimer le bus --}}
    <flux:modal wire:model.self="showDeleteBusModal" wire:key="delete-bus-modal" class="min-w-[22rem] max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Supprimer ce bus ?</flux:heading>
                <flux:text class="mt-2">
                    Voulez-vous vraiment supprimer le bus {{ $this->deleteBusLabel() }} ? Un bus avec des réservations
                    ne peut pas être supprimé : transférez d'abord ses réservations.
                </flux:text>
            </div>

            <div class="flex items-center justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeDeleteBusModal">Retour</flux:button>
                <flux:button
                    variant="danger"
                    wire:click="confirmDeleteBus"
                    wire:loading.attr="disabled"
                    wire:target="confirmDeleteBus"
                >
                    Supprimer le bus
                </flux:button>
            </div>
        </div>
    </flux:modal>

    @include('livewire.back-office.partials.contact-export-modal')
</div>
