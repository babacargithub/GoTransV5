<div class="mx-auto w-full max-w-3xl lg:max-w-6xl">
    <flux:heading size="xl" level="1">Paiements Wave</flux:heading>
    <flux:text class="mt-1">Solde et transactions Wave du compte marchand</flux:text>

    <flux:separator class="my-6" variant="subtle" />

    <flux:card class="space-y-1">
        <flux:text size="sm">Solde Wave</flux:text>
        @if ($this->waveBalance !== null)
            <flux:heading size="xl">{{ number_format($this->waveBalance, 0, ',', ' ') }} FCFA</flux:heading>
        @else
            <flux:badge color="zinc" icon="exclamation-triangle">Indisponible — l'API Wave est injoignable</flux:badge>
        @endif
    </flux:card>

    <flux:heading size="lg" class="mt-8">Transactions récentes</flux:heading>
    <flux:text size="sm" class="mt-1">
        Cliquez sur un numéro de groupe ou un téléphone pour lancer la recherche, sur un départ pour voir ses détails.
    </flux:text>

    <div class="mt-4 flex flex-wrap items-center gap-3">
        <div class="w-full max-w-md">
            <flux:input wire:model.live.debounce.300ms="transactionSearch" icon="magnifying-glass" clearable
                        placeholder="Téléphone, nom, ID de transaction, groupe ou départ" />
        </div>

        <div class="w-40">
            <flux:input wire:model.live.debounce.300ms="transactionAmount" icon="banknotes" clearable inputmode="numeric"
                        placeholder="Montant exact" aria-label="Montant exact" />
        </div>

        <flux:radio.group wire:model.live="transactionDirection" variant="segmented" aria-label="Sens de la transaction">
            <flux:radio value="all" label="Toutes" />
            <flux:radio value="incoming" label="Entrantes" icon="arrow-down-left" />
            <flux:radio value="outgoing" label="Sortantes" icon="arrow-up-right" />
        </flux:radio.group>
    </div>

    @php($waveTransactions = $this->filteredWaveTransactions)

    @if ($waveTransactions === null)
        <flux:callout class="mt-4" variant="warning" icon="exclamation-triangle">
            <flux:callout.text>Les transactions Wave sont indisponibles pour le moment.</flux:callout.text>
        </flux:callout>
    @elseif (count($waveTransactions) === 0)
        <flux:callout class="mt-4" icon="information-circle">
            <flux:callout.text>{{ trim($transactionSearch) === '' && trim($transactionAmount) === '' && $transactionDirection === 'all' ? 'Aucune transaction récente.' : 'Aucune transaction ne correspond à votre recherche.' }}</flux:callout.text>
        </flux:callout>
    @else
        <div class="mt-4 overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Date</flux:table.column>
                    <flux:table.column>Transaction</flux:table.column>
                    <flux:table.column>Client</flux:table.column>
                    <flux:table.column align="end">Montant</flux:table.column>
                    <flux:table.column align="end">Frais</flux:table.column>
                    <flux:table.column>Référence client</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($waveTransactions as $transactionRow)
                        <flux:table.row wire:key="wave-transaction-{{ $transactionRow['transactionId'] }}-{{ $loop->index }}">
                            <flux:table.cell class="whitespace-nowrap">{{ $transactionRow['occurredAt'] !== '' ? $transactionRow['occurredAt'] : '—' }}</flux:table.cell>
                            <flux:table.cell variant="strong">{{ $transactionRow['transactionId'] }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($transactionRow['customerName'] !== '')
                                    <div>{{ $transactionRow['customerName'] }}</div>
                                @endif
                                @if ($transactionRow['searchablePhoneNumber'] !== '')
                                    <button type="button" class="text-indigo-600 underline decoration-dotted hover:text-indigo-800"
                                            title="Rechercher ce client"
                                            x-on:click="$dispatch('global-search-requested', { searchQuery: '{{ $transactionRow['searchablePhoneNumber'] }}' })">
                                        {{ $transactionRow['customerPhoneNumber'] }}
                                    </button>
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end" class="{{ ($transactionRow['amount'] ?? 0) < 0 ? 'text-red-600' : '' }}">
                                {{ $transactionRow['amount'] !== null ? number_format($transactionRow['amount'], 0, ',', ' ').' FCFA' : '—' }}
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                {{ $transactionRow['fee'] !== null ? number_format($transactionRow['fee'], 0, ',', ' ') : '—' }}
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($transactionRow['groupId'] !== null || $transactionRow['departId'] !== null)
                                    <div class="space-y-1 text-sm">
                                        @if ($transactionRow['clientReferenceType'])
                                            <flux:badge size="sm" color="zinc">{{ $transactionRow['clientReferenceType'] }}</flux:badge>
                                        @endif
                                        @if ($transactionRow['groupId'] !== null)
                                            <div>
                                                group_id :
                                                <button type="button" class="font-mono text-indigo-600 underline decoration-dotted hover:text-indigo-800"
                                                        title="Rechercher ce groupe de réservations"
                                                        x-on:click="$dispatch('global-search-requested', { searchQuery: '{{ $transactionRow['groupId'] }}' })">
                                                    {{ $transactionRow['groupId'] }}
                                                </button>
                                            </div>
                                        @endif
                                        @if ($transactionRow['departId'] !== null)
                                            <div>
                                                depart_id :
                                                <button type="button" class="font-mono text-indigo-600 underline decoration-dotted hover:text-indigo-800"
                                                        title="Voir les détails du départ"
                                                        wire:click="openDepartDialog({{ $transactionRow['departId'] }})">
                                                    {{ $transactionRow['departId'] }}
                                                </button>
                                            </div>
                                        @endif
                                    </div>
                                @else
                                    <span class="font-mono text-xs text-zinc-500">{{ $transactionRow['rawClientReference'] !== '' ? $transactionRow['rawClientReference'] : '—' }}</span>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    {{-- Détails du départ --}}
    <flux:modal wire:model.self="showDepartDialog" wire:key="wave-depart-modal" class="w-full max-w-lg">
        @if ($showDepartDialog)
            @php($departDetails = $this->inspectedDepart)
            @if ($departDetails === null)
                <flux:heading size="lg">Départ introuvable</flux:heading>
                <flux:text class="mt-2">Ce départ n'existe plus.</flux:text>
            @else
                <div class="space-y-4">
                    <div>
                        <flux:heading size="lg">{{ $departDetails['name'] }}</flux:heading>
                        <flux:text class="mt-1">{{ $departDetails['trajetName'] }}</flux:text>
                    </div>

                    <div class="space-y-1 text-sm">
                        <div>{{ $departDetails['dateLabel'] }}</div>
                        <div class="flex flex-wrap gap-1">
                            @foreach ($departDetails['statusLabels'] as $statusLabel)
                                <flux:badge size="sm" color="{{ $statusLabel === 'Annulé' ? 'red' : 'zinc' }}">{{ $statusLabel }}</flux:badge>
                            @endforeach
                        </div>
                        <div>Réservations : <span class="font-semibold">{{ $departDetails['bookingsCount'] }}</span>
                            (dont {{ $departDetails['paidBookingsCount'] }} payée(s))</div>
                    </div>

                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>Bus</flux:table.column>
                            <flux:table.column align="end">Prix</flux:table.column>
                            <flux:table.column align="end">Réservés</flux:table.column>
                            <flux:table.column align="end">Places restantes</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($departDetails['buses'] as $busDetails)
                                <flux:table.row wire:key="wave-depart-bus-{{ $loop->index }}">
                                    <flux:table.cell variant="strong">
                                        {{ $busDetails['name'] }}
                                        @if ($busDetails['isClosed'])
                                            <flux:badge size="sm" color="zinc">Clôturé</flux:badge>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell align="end">{{ $busDetails['ticketPrice'] !== null ? number_format($busDetails['ticketPrice'], 0, ',', ' ') : '—' }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ $busDetails['bookingsCount'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ $busDetails['seatsLeft'] }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>

                    <div class="flex justify-end">
                        <flux:button variant="ghost" wire:click="closeDepartDialog">Fermer</flux:button>
                    </div>
                </div>
            @endif
        @endif
    </flux:modal>
</div>
