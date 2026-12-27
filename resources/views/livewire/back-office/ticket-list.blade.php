@php
    $formatFcfa = fn (int $amount): string => number_format($amount, 0, ',', ' ').' FCFA';
    $totals = $this->totals;
@endphp

<div class="mx-auto w-full max-w-6xl">
    <div>
        <flux:heading size="xl" level="1">Tickets</flux:heading>
        <flux:text class="mt-1">Derniers billets vendus, du plus récent au plus ancien</flux:text>
    </div>

    <flux:card class="mt-6">
        <div class="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1.2fr_auto]">
            <flux:field>
                <flux:label>Moyen de paiement</flux:label>
                <flux:select wire:model.live="paymentMethod">
                    <flux:select.option value="">Tous</flux:select.option>
                    @foreach (\App\Livewire\BackOffice\TicketList::PAYMENT_METHOD_LABELS as $paymentMethodValue => $paymentMethodLabel)
                        <flux:select.option :value="$paymentMethodValue">{{ $paymentMethodLabel }}</flux:select.option>
                    @endforeach
                </flux:select>
            </flux:field>

            <flux:field>
                <flux:label>Vendu par</flux:label>
                <flux:select wire:model.live="soldBy">
                    <flux:select.option value="">Tous</flux:select.option>
                    @foreach ($this->sellerNames as $sellerName)
                        <flux:select.option :value="$sellerName">{{ $sellerName }}</flux:select.option>
                    @endforeach
                </flux:select>
            </flux:field>

            <flux:field>
                <flux:label>Numéro du billet</flux:label>
                <flux:input wire:model.live.debounce.400ms="ticketNumberSearch" icon="magnifying-glass" placeholder="Rechercher un numéro" clearable />
            </flux:field>

            <flux:button wire:click="resetFilters" variant="ghost" :disabled="! $this->hasActiveFilters()">Réinitialiser</flux:button>
        </div>
    </flux:card>

    <div class="mt-4 grid gap-4 sm:grid-cols-3">
        <flux:card class="space-y-1">
            <flux:text class="text-sm">Billets</flux:text>
            <flux:heading size="lg">{{ number_format($totals['ticketsCount'], 0, ',', ' ') }}</flux:heading>
        </flux:card>
        <flux:card class="space-y-1">
            <flux:text class="text-sm">Montant payé par les clients</flux:text>
            <flux:heading size="lg">{{ $formatFcfa($totals['amountPaid']) }}</flux:heading>
        </flux:card>
        <flux:card class="space-y-1">
            <flux:text class="text-sm">Montant reçu (après frais)</flux:text>
            <flux:heading size="lg">{{ $formatFcfa($totals['amountReceived']) }}</flux:heading>
        </flux:card>
    </div>

    <div class="mt-6">
        @if (count($this->ticketRows) === 0)
            <flux:callout icon="information-circle">
                <flux:callout.heading>Aucun billet</flux:callout.heading>
                <flux:callout.text>Aucun billet ne correspond à ces filtres.</flux:callout.text>
            </flux:callout>
        @else
            <div class="overflow-x-auto">
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>Billet</flux:table.column>
                        <flux:table.column>Départ</flux:table.column>
                        <flux:table.column>Bus</flux:table.column>
                        <flux:table.column>Client</flux:table.column>
                        <flux:table.column>Paiement</flux:table.column>
                        <flux:table.column align="end">Payé</flux:table.column>
                        <flux:table.column align="end">Reçu</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->ticketRows as $ticketRow)
                            <flux:table.row wire:key="ticket-{{ $ticketRow['ticketId'] }}">
                                <flux:table.cell>
                                    <div class="font-medium">#{{ $ticketRow['number'] }}</div>
                                    <div class="text-xs text-zinc-500">{{ $ticketRow['soldAt'] }} · {{ $ticketRow['soldBy'] }}</div>
                                </flux:table.cell>
                                <flux:table.cell>{{ $ticketRow['departName'] }}</flux:table.cell>
                                <flux:table.cell>{{ $ticketRow['busName'] }}</flux:table.cell>
                                <flux:table.cell>{{ $ticketRow['customerFullName'] }}</flux:table.cell>
                                <flux:table.cell>
                                    {{ $ticketRow['paymentMethodLabel'] }}
                                    @if ($ticketRow['isRefunded'])
                                        <flux:badge size="sm" color="red" class="ml-1">Remboursé</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">{{ $formatFcfa($ticketRow['price']) }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $formatFcfa($ticketRow['receivedAmount']) }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>

            <div class="mt-4">
                <flux:pagination :paginator="$this->ticketsPage" />
            </div>
        @endif
    </div>
</div>
