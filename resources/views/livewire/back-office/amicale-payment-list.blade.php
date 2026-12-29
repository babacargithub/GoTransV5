<div class="mx-auto w-full max-w-6xl">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Paiements amicales</flux:heading>
            <flux:text class="mt-1">Les commissions gagnées par chaque amicale, ce qui est à payer et ce qui a déjà été versé</flux:text>
        </div>

        <flux:button icon="arrow-left" :href="route('back-office.amicales.index')" wire:navigate>Amicales</flux:button>
    </div>

    <x-flash-toasts />

    <flux:separator class="my-6" variant="subtle" />

    <div class="mb-6 grid gap-4 sm:grid-cols-2">
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text>À payer maintenant (approuvé)</flux:text>
            <div class="mt-1 text-3xl font-bold">{{ number_format($this->totalAvailableToPay, 0, ',', ' ') }} <span class="text-lg font-medium">FCFA</span></div>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text>En attente (le départ n'est pas encore terminé depuis 24 h)</flux:text>
            <div class="mt-1 text-3xl font-bold">{{ number_format($this->totalPending, 0, ',', ' ') }} <span class="text-lg font-medium">FCFA</span></div>
        </div>
    </div>

    @if ($this->amicaleBalances->isEmpty())
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucune amicale concernée</flux:callout.heading>
            <flux:callout.text>Aucune amicale ne travaille à la commission par billet.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Amicale</flux:table.column>
                    <flux:table.column align="end">En attente</flux:table.column>
                    <flux:table.column align="end">À payer</flux:table.column>
                    <flux:table.column align="end">Déjà versé</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->amicaleBalances as $row)
                        <flux:table.row wire:key="amicale-balance-{{ $row['amicale']->id }}">
                            <flux:table.cell variant="strong">
                                {{ $row['amicale']->name }}
                                @unless ($row['amicale']->is_active)
                                    <flux:badge size="sm" color="zinc">Désactivée</flux:badge>
                                @endunless
                            </flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($row['balance']->pendingBalance, 0, ',', ' ') }} FCFA</flux:table.cell>
                            <flux:table.cell align="end" variant="strong">{{ number_format($row['balance']->availableBalance, 0, ',', ' ') }} FCFA</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($row['balance']->paidBalance, 0, ',', ' ') }} FCFA</flux:table.cell>
                            <flux:table.cell>
                                <div class="flex justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" wire:click="openHistory({{ $row['amicale']->id }})">Historique</flux:button>
                                    @if ($row['balance']->availableBalance > 0)
                                        <flux:button size="sm" variant="primary" icon="banknotes" wire:click="openPaymentModal({{ $row['amicale']->id }})">Enregistrer un paiement</flux:button>
                                    @endif
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    <flux:modal wire:model.self="showPaymentModal" wire:key="amicale-payment-modal" class="w-full max-w-lg">
        @if ($this->payingAmicaleRow)
            <form wire:submit="recordPayment" class="space-y-6" wire:key="amicale-payment-form-{{ $payingAmicaleId }}">
                <div>
                    <flux:heading size="lg">Enregistrer un paiement</flux:heading>
                    <flux:text class="mt-1">
                        {{ $this->payingAmicaleRow['amicale']->name }} — montant payé :
                        <strong>{{ number_format($this->payingAmicaleRow['balance']->availableBalance, 0, ',', ' ') }} FCFA</strong>
                    </flux:text>
                </div>

                <flux:callout icon="information-circle">
                    <flux:callout.text>Tout ce qui est approuvé pour cette amicale est payé d'un coup. Cet écran enregistre un paiement déjà effectué : il n'envoie pas d'argent, il sort le montant de la caisse et du compte choisis. Un paiement enregistré ne peut ni être modifié ni supprimé.</flux:callout.text>
                </flux:callout>

                <flux:error name="payment" />

                @include('livewire.back-office.partials.payout-source-fields', ['caisseModel' => 'paymentCaisseId', 'accountModel' => 'paymentAccountId'])

                <flux:field>
                    <flux:label>Date du paiement</flux:label>
                    <flux:input type="date" wire:model="paidOn" max="{{ now()->toDateString() }}" />
                    <flux:error name="paidOn" />
                </flux:field>

                <flux:field>
                    <flux:label>Référence</flux:label>
                    <flux:input wire:model="paymentReference" placeholder="Facultatif : identifiant de transaction Wave / Orange Money" />
                    <flux:error name="paymentReference" />
                </flux:field>

                <flux:field>
                    <flux:label>Note</flux:label>
                    <flux:input wire:model="paymentNote" placeholder="Facultatif" />
                    <flux:error name="paymentNote" />
                </flux:field>

                <div class="flex justify-end gap-2">
                    <flux:button type="button" wire:click="closePaymentModal">Annuler</flux:button>
                    <flux:button type="submit" variant="primary">Enregistrer</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal wire:model.self="showHistoryModal" wire:key="amicale-payment-history-modal" class="w-full max-w-2xl">
        @if ($this->historyAmicale)
            <div class="space-y-4">
                <flux:heading size="lg">Paiements — {{ $this->historyAmicale->name }}</flux:heading>

                @if ($this->historyPayouts->isEmpty())
                    <flux:text>Aucun paiement enregistré pour cette amicale.</flux:text>
                @else
                    <div class="overflow-x-auto">
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>Date</flux:table.column>
                                <flux:table.column align="end">Montant</flux:table.column>
                                <flux:table.column>Caisse / compte</flux:table.column>
                                <flux:table.column>Référence</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @foreach ($this->historyPayouts as $payout)
                                    <flux:table.row wire:key="amicale-payout-{{ $payout->id }}">
                                        <flux:table.cell>{{ $payout->paid_at?->format('d/m/Y') }}</flux:table.cell>
                                        <flux:table.cell align="end" variant="strong">{{ number_format($payout->amount, 0, ',', ' ') }} FCFA</flux:table.cell>
                                        <flux:table.cell class="text-xs">{{ $payout->caisse?->name }}<div class="text-zinc-500">{{ $payout->debitedAccount?->name }}</div></flux:table.cell>
                                        <flux:table.cell class="text-xs">
                                            {{ $payout->payment_reference ?? '—' }}
                                            @if ($payout->payment_note)
                                                <div class="text-zinc-500">{{ $payout->payment_note }}</div>
                                            @endif
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    </div>
                @endif
            </div>
        @endif
    </flux:modal>
</div>
