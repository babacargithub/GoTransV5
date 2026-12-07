<div class="mx-auto w-full max-w-5xl">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Réserves</flux:heading>
            <flux:text class="mt-1">Le bénéfice sorti des caisses et mis de côté, mois par mois</flux:text>
        </div>

        <flux:button variant="primary" icon="lock-closed" wire:click="openSetAside">Mettre en réserve</flux:button>
    </div>

    @if ($flashStatusMessage)
        <flux:callout class="mt-4" variant="success" icon="check-circle" :heading="$flashStatusMessage" />
    @endif

    @if ($flashErrorMessage)
        <flux:callout class="mt-4" variant="danger" icon="exclamation-triangle" :heading="$flashErrorMessage" />
    @endif

    <div class="mt-6 grid gap-4 sm:grid-cols-2">
        <flux:card>
            <flux:text>Total en réserve</flux:text>
            <flux:heading size="xl">{{ $this->formatFcfa($this->totalInReserve) }}</flux:heading>
        </flux:card>
        <flux:card>
            <flux:text>Bénéfices encore en caisse</flux:text>
            <flux:heading size="xl">{{ $this->formatFcfa($this->benefitsBalance) }}</flux:heading>
        </flux:card>
    </div>

    @forelse ($this->reserveMonths as $monthKey => $reserveMonth)
        <flux:card class="mt-4" wire:key="reserve-month-{{ $monthKey }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <flux:heading size="lg">{{ $reserveMonth['label'] }}</flux:heading>
                <flux:heading size="lg">{{ $this->formatFcfa($reserveMonth['kept']) }}</flux:heading>
            </div>

            @if ($reserveMonth['returned'] > 0)
                <flux:text class="text-end">
                    Mis de côté : {{ $this->formatFcfa($reserveMonth['setAside']) }} — retourné : {{ $this->formatFcfa($reserveMonth['returned']) }}
                </flux:text>
            @endif

            <div class="mt-3 divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($reserveMonth['movements'] as $movement)
                    @php($isSetAside = $movement->movement_type === \App\Enums\ReserveMovementType::SetAside)
                    <div class="flex flex-wrap items-center justify-between gap-2 py-3" wire:key="reserve-movement-{{ $movement->id }}">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <flux:badge size="sm" :color="$isSetAside ? 'green' : 'orange'">{{ $movement->movement_type->label() }}</flux:badge>
                                <span class="font-medium">{{ $movement->location }}</span>
                            </div>
                            <flux:text size="sm" class="mt-1">
                                {{ $movement->created_at->format('d/m/Y H:i') }} · {{ $movement->user?->name ?? '—' }}
                                · {{ collect($movement->caisse_breakdown)->map(fn (array $line) => $line['caisseName'].' : '.$this->formatFcfa($line['amount']))->implode(', ') }}
                            </flux:text>
                            @if ($movement->reason)
                                <flux:text size="sm">Motif : {{ $movement->reason }}</flux:text>
                            @endif
                        </div>

                        <div class="flex items-center gap-3">
                            <span class="font-semibold tabular-nums">{{ $isSetAside ? '+' : '−' }} {{ $this->formatFcfa($movement->amount) }}</span>
                            @if ($isSetAside && $movement->remainingAmount() > 0)
                                <flux:button size="sm" variant="ghost" icon="arrow-uturn-left" wire:click="openReturn({{ $movement->id }})">Retour en caisse</flux:button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </flux:card>
    @empty
        <flux:card class="mt-4">
            <flux:text>Aucun bénéfice mis en réserve pour le moment.</flux:text>
        </flux:card>
    @endforelse

    <flux:modal wire:model.self="showSetAsideModal" class="w-full max-w-lg">
        @if ($showSetAsideModal)
            <form wire:submit="saveSetAside" class="space-y-6">
                <flux:heading size="lg">Mettre en réserve</flux:heading>

                <flux:field>
                    <flux:label>Bénéfice du mois de</flux:label>
                    <flux:select wire:model.live="setAsideMonth">
                        @foreach ($this->monthOptions as $monthKey => $monthLabel)
                            <flux:select.option value="{{ $monthKey }}">{{ $monthLabel }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="setAsideMonth" />
                </flux:field>

                <flux:text>
                    Résultat calculé du mois : <strong>{{ $this->selectedMonthProfit === null ? '—' : $this->formatFcfa($this->selectedMonthProfit) }}</strong><br>
                    Maximum (compte Bénéfices) : <strong>{{ $this->formatFcfa($this->benefitsBalance) }}</strong>
                </flux:text>

                <flux:field>
                    <flux:label>Où l'argent est conservé</flux:label>
                    <flux:input wire:model="setAsideLocation" list="reserve-locations" placeholder="Ex : Compte épargne, coffre..." />
                    <datalist id="reserve-locations">
                        @foreach ($this->knownLocations as $knownLocation)
                            <option value="{{ $knownLocation }}"></option>
                        @endforeach
                    </datalist>
                    <flux:error name="setAsideLocation" />
                </flux:field>

                <div class="space-y-3">
                    @foreach ($this->availableCaisses as $caisse)
                        <flux:field wire:key="set-aside-caisse-{{ $caisse->id }}">
                            <flux:label>{{ $caisse->name }} (solde : {{ $this->formatFcfa($caisse->balance) }})</flux:label>
                            <x-back-office.money-input property="setAsideAmounts.{{ $caisse->id }}" />
                            <flux:error name="setAsideAmounts.{{ $caisse->id }}" />
                        </flux:field>
                    @endforeach
                    <flux:error name="setAsideAmounts" />
                </div>

                <flux:heading>Total à mettre en réserve : {{ $this->formatFcfa($this->setAsideTotal()) }}</flux:heading>

                <div class="flex justify-end gap-2">
                    <flux:button variant="ghost" wire:click="$set('showSetAsideModal', false)">Annuler</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveSetAside">Confirmer</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal wire:model.self="showReturnModal" class="w-full max-w-lg">
        @if ($showReturnModal)
            <form wire:submit="saveReturn" class="space-y-6">
                <flux:heading size="lg">Retour en caisse</flux:heading>

                <flux:field>
                    <flux:label>Caisse qui reçoit l'argent</flux:label>
                    <flux:select wire:model="returnCaisseId" placeholder="Choisir une caisse">
                        @foreach ($this->availableCaisses as $caisse)
                            <flux:select.option value="{{ $caisse->id }}">{{ $caisse->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="returnCaisseId" />
                </flux:field>

                <flux:field>
                    <flux:label>Montant (FCFA)</flux:label>
                    <x-back-office.money-input property="returnAmount" />
                    <flux:error name="returnAmount" />
                </flux:field>

                <flux:field>
                    <flux:label>Motif</flux:label>
                    <flux:input wire:model="returnReason" />
                    <flux:error name="returnReason" />
                </flux:field>

                <div class="flex justify-end gap-2">
                    <flux:button variant="ghost" wire:click="$set('showReturnModal', false)">Annuler</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveReturn">Confirmer</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
