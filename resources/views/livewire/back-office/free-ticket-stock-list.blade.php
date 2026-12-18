<div class="mx-auto w-full max-w-5xl">
    <flux:heading size="xl" level="1">Billets gratuits</flux:heading>
    <flux:text class="mt-1">Stock de chaque agent et historique des billets offerts.</flux:text>

    <x-flash-toasts :status="$flashStatusMessage" :error="null" />

    <div class="mt-6 overflow-x-auto">
        <flux:table>
            <flux:table.columns>
                <flux:table.column>Agent</flux:table.column>
                <flux:table.column>Stock restant</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($this->agentRows as $agentRow)
                    <flux:table.row wire:key="agent-{{ $agentRow['id'] }}">
                        <flux:table.cell variant="strong">{{ $agentRow['name'] }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$agentRow['remainingStock'] > 0 ? 'green' : 'red'">{{ $agentRow['remainingStock'] }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:button size="xs" icon="plus" wire:click="askToRefill({{ $agentRow['id'] }})">Recharger</flux:button>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="3">Aucun agent : donnez la permission « Offrir un billet gratuit » à un utilisateur.</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    <flux:heading size="lg" class="mt-10">Billets offerts</flux:heading>
    <div class="mt-3 overflow-x-auto">
        <flux:table :paginate="$this->offeredTickets">
            <flux:table.columns>
                <flux:table.column>Date</flux:table.column>
                <flux:table.column>Agent</flux:table.column>
                <flux:table.column>Client</flux:table.column>
                <flux:table.column>Départ</flux:table.column>
                <flux:table.column>Motif</flux:table.column>
                <flux:table.column>État</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($this->offeredTickets as $freeTicket)
                    <flux:table.row wire:key="free-ticket-{{ $freeTicket->id }}">
                        <flux:table.cell class="whitespace-nowrap">{{ $freeTicket->created_at->format('d/m/Y H:i') }}</flux:table.cell>
                        <flux:table.cell>{{ $freeTicket->offeredBy?->name }}</flux:table.cell>
                        <flux:table.cell>{{ $freeTicket->booking?->customer?->full_name }} {{ $freeTicket->booking?->customer?->phone_number }}</flux:table.cell>
                        <flux:table.cell>{{ $freeTicket->booking?->depart?->name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $freeTicket->reason }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($freeTicket->returned_to_stock_at)
                                <flux:badge size="sm" color="zinc">Rendu au stock</flux:badge>
                            @else
                                <flux:badge size="sm" color="amber">Utilisé</flux:badge>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6">Aucun billet offert.</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    <flux:heading size="lg" class="mt-10">Dernières recharges</flux:heading>
    <ul class="mt-3 space-y-1">
        @forelse ($this->latestBatches as $batch)
            <li wire:key="batch-{{ $batch->id }}">
                <flux:text>{{ $batch->created_at->format('d/m/Y H:i') }} : {{ $batch->quantity }} billet(s) pour {{ $batch->agent?->name }}, par {{ $batch->grantedBy?->name }}</flux:text>
            </li>
        @empty
            <li><flux:text>Aucune recharge.</flux:text></li>
        @endforelse
    </ul>

    <flux:modal wire:model.self="showRefillModal" class="w-full max-w-sm">
        <form wire:submit="refill" class="space-y-6">
            <flux:heading size="lg">Recharger le stock</flux:heading>
            <flux:input type="number" min="1" max="50" wire:model="refillQuantity" label="Nombre de billets à ajouter" />
            <div class="flex justify-end gap-2">
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="refill">Ajouter</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
