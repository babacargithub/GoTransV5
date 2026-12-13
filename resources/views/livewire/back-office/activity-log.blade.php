<div class="mx-auto w-full max-w-6xl">
    <div>
        <flux:heading size="xl" level="1">Activités</flux:heading>
        <flux:text class="mt-1">Annulations, remboursements, transferts et messages envoyés aux clients</flux:text>
    </div>

    <div class="mt-6 max-w-md">
        <flux:input
            wire:model.live.debounce.400ms="phoneNumberSearch"
            icon="magnifying-glass"
            clearable
            placeholder="Rechercher par numéro de téléphone"
            aria-label="Rechercher par numéro de téléphone"
        />
    </div>

    @php($activityTabs = ['cancellations' => 'Annulations et remboursements', 'transfers' => 'Transferts de réservations', 'notifications' => 'Messages de notification'])

    <div class="mt-6 flex flex-wrap gap-1 border-b border-zinc-200 dark:border-zinc-700">
        @foreach ($activityTabs as $tabKey => $tabLabel)
            <button
                type="button"
                wire:click="showTab('{{ $tabKey }}')"
                @class([
                    '-mb-px border-b-2 px-3 py-2 text-sm font-medium transition',
                    'border-indigo-600 text-indigo-600 dark:border-indigo-400 dark:text-indigo-400' => $activeTab === $tabKey,
                    'border-transparent text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200' => $activeTab !== $tabKey,
                ])
            >
                {{ $tabLabel }}
            </button>
        @endforeach
    </div>

    <div class="mt-6">
        @if ($activeTab === 'transfers')
            @php($transfers = $this->transferRows)

            @if ($transfers->isEmpty())
                <flux:callout icon="information-circle">
                    <flux:callout.text>Aucun transfert{{ trim($phoneNumberSearch) !== '' ? ' pour ce numéro' : '' }}.</flux:callout.text>
                </flux:callout>
            @else
                <div class="overflow-x-auto">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>Date</flux:table.column>
                            <flux:table.column>Client</flux:table.column>
                            <flux:table.column>De</flux:table.column>
                            <flux:table.column>Vers</flux:table.column>
                            <flux:table.column>Type</flux:table.column>
                            <flux:table.column>Par</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($transfers as $transfer)
                                <flux:table.row wire:key="transfer-{{ $transfer['id'] }}">
                                    <flux:table.cell class="whitespace-nowrap">{{ $transfer['transferredAt']?->locale('fr')->translatedFormat('j M Y H\hi') }}</flux:table.cell>
                                    <flux:table.cell class="whitespace-nowrap">
                                        <div class="font-medium">{{ $transfer['customerName'] }}</div>
                                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $transfer['customerPhoneNumber'] }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $transfer['source'] }}</flux:table.cell>
                                    <flux:table.cell>{{ $transfer['target'] }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$transfer['isBulk'] ? 'violet' : 'zinc'">{{ $transfer['isBulk'] ? 'En lot' : 'Individuel' }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $transfer['doneBy'] ?? '—' }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>

                <flux:pagination :paginator="$transfers" class="mt-4" />
            @endif
        @elseif ($activeTab === 'notifications')
            @php($notifications = $this->notificationRows)

            @if ($notifications->isEmpty())
                <flux:callout icon="information-circle">
                    <flux:callout.text>Aucun message{{ trim($phoneNumberSearch) !== '' ? ' pour ce numéro' : '' }}.</flux:callout.text>
                </flux:callout>
            @else
                <div class="overflow-x-auto">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>Date</flux:table.column>
                            <flux:table.column>Destinataire</flux:table.column>
                            <flux:table.column>Message</flux:table.column>
                            <flux:table.column>Statut</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($notifications as $notification)
                                <flux:table.row wire:key="notification-{{ $notification->id }}">
                                    <flux:table.cell class="whitespace-nowrap">{{ $notification->created_at?->locale('fr')->translatedFormat('j M Y H\hi') }}</flux:table.cell>
                                    <flux:table.cell class="whitespace-nowrap">{{ $notification->recipient_phone_number }}</flux:table.cell>
                                    <flux:table.cell class="max-w-md whitespace-pre-line">{{ $notification->content }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="match ($notification->status->value) { 'SENT' => 'green', 'FAILED' => 'red', 'PENDING' => 'amber', default => 'zinc' }">{{ $notification->status->label() }}</flux:badge>
                                        @if ($notification->failure_reason)
                                            <div class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $notification->failure_reason }}</div>
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>

                <flux:pagination :paginator="$notifications" class="mt-4" />
            @endif
        @else
            @php($cancellations = $this->cancellationRows)

            @if ($cancellations->isEmpty())
                <flux:callout icon="information-circle">
                    <flux:callout.text>Aucune annulation{{ trim($phoneNumberSearch) !== '' ? ' pour ce numéro' : '' }}.</flux:callout.text>
                </flux:callout>
            @else
                <div class="overflow-x-auto">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>Annulée le</flux:table.column>
                            <flux:table.column>Client</flux:table.column>
                            <flux:table.column>Départ</flux:table.column>
                            <flux:table.column>Paiement</flux:table.column>
                            <flux:table.column>Remboursement</flux:table.column>
                            <flux:table.column>Par</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($cancellations as $cancellation)
                                <flux:table.row wire:key="cancellation-{{ $cancellation['id'] }}">
                                    <flux:table.cell class="whitespace-nowrap">{{ $cancellation['cancelledAt']?->locale('fr')->translatedFormat('j M Y H\hi') }}</flux:table.cell>
                                    <flux:table.cell class="whitespace-nowrap">
                                        <div class="font-medium">{{ $cancellation['customerName'] }}</div>
                                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $cancellation['customerPhoneNumber'] }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        {{ $cancellation['departLabel'] ?? '—' }}
                                        @if ($cancellation['busName'])
                                            <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $cancellation['busName'] }}</div>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($cancellation['wasPaid'])
                                            <flux:badge size="sm" color="blue">{{ $cancellation['paymentMethod'] ?? 'Payé' }}</flux:badge>
                                        @else
                                            <flux:badge size="sm" color="amber">Non payé</flux:badge>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($cancellation['refund'])
                                            <flux:badge size="sm" :color="$cancellation['refund']['color']">{{ $cancellation['refund']['label'] }}</flux:badge>
                                        @else
                                            <flux:text class="text-zinc-400 dark:text-zinc-500">—</flux:text>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $cancellation['cancelledBy'] ?? '—' }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>

                <flux:pagination :paginator="$cancellations" class="mt-4" />
            @endif
        @endif
    </div>
</div>
