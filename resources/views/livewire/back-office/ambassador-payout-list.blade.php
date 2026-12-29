<div class="mx-auto w-full max-w-6xl">
    <div>
        <flux:heading size="xl" level="1">Commissions ambassadeurs</flux:heading>
        <flux:text class="mt-1">Les sommes à verser, les paiements Wave et leur statut</flux:text>
    </div>

    <x-flash-toasts />

    <flux:separator class="my-6" variant="subtle" />

    <flux:heading size="lg" level="2">À valider</flux:heading>
    <flux:text class="mt-1 mb-3 text-sm">Commissions en attente de la fin de leur délai : les valider les rend payables tout de suite.</flux:text>

    @if ($this->ambassadorsWithPendingEarnings->isEmpty() && $this->amicalesWithPendingEarnings->isEmpty())
        <flux:callout icon="information-circle">
            <flux:callout.heading>Rien à valider</flux:callout.heading>
            <flux:callout.text>Aucun ambassadeur ni aucune amicale n'a de commission en attente.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Bénéficiaire</flux:table.column>
                    <flux:table.column align="end">Commissions en attente</flux:table.column>
                    <flux:table.column align="end">Montant</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->ambassadorsWithPendingEarnings as $ambassadorWithPendingEarnings)
                        <flux:table.row wire:key="pending-ambassador-{{ $ambassadorWithPendingEarnings->id }}">
                            <flux:table.cell variant="strong">{{ $ambassadorWithPendingEarnings->full_name }}</flux:table.cell>
                            <flux:table.cell align="end">{{ $ambassadorWithPendingEarnings->pending_earnings_count }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format((int) $ambassadorWithPendingEarnings->pending_earnings_total, 0, ',', ' ') }} FCFA</flux:table.cell>
                            <flux:table.cell>
                                @if ($this->abilities['approve'])
                                    <div class="flex justify-end">
                                        <flux:button size="sm" variant="primary" icon="check" wire:click="openValidation({{ $ambassadorWithPendingEarnings->id }})">Valider</flux:button>
                                    </div>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach

                    @foreach ($this->amicalesWithPendingEarnings as $amicaleWithPendingEarnings)
                        <flux:table.row wire:key="pending-amicale-{{ $amicaleWithPendingEarnings->id }}">
                            <flux:table.cell variant="strong">{{ $amicaleWithPendingEarnings->name }} <flux:badge size="sm" color="cyan">Amicale</flux:badge></flux:table.cell>
                            <flux:table.cell align="end">{{ $amicaleWithPendingEarnings->pending_earnings_count }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format((int) $amicaleWithPendingEarnings->pending_earnings_total, 0, ',', ' ') }} FCFA</flux:table.cell>
                            <flux:table.cell>
                                @if ($this->abilities['approve'])
                                    <div class="flex justify-end">
                                        <flux:button size="sm" variant="primary" icon="check" wire:click="openAmicaleValidation({{ $amicaleWithPendingEarnings->id }})">Valider</flux:button>
                                    </div>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    <flux:separator class="my-8" variant="subtle" />

    <flux:heading size="lg" level="2">À payer</flux:heading>
    <flux:text class="mt-1 mb-3 text-sm">Montant minimum par paiement : {{ number_format($this->minimumPayoutAmount, 0, ',', ' ') }} FCFA</flux:text>

    @if (count($this->ambassadorsWithPayableBalance) === 0 && count($this->amicalesWithPayableBalance) === 0)
        <flux:callout icon="information-circle">
            <flux:callout.heading>Rien à payer</flux:callout.heading>
            <flux:callout.text>Aucun ambassadeur actif ni aucune amicale n'a de gain approuvé en attente de paiement.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Bénéficiaire</flux:table.column>
                    <flux:table.column>Numéro Wave</flux:table.column>
                    <flux:table.column align="end">Montant dû</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->ambassadorsWithPayableBalance as $payableRow)
                        <flux:table.row wire:key="payable-ambassador-{{ $payableRow['ambassador']->id }}">
                            <flux:table.cell variant="strong">{{ $payableRow['ambassador']->full_name }}</flux:table.cell>
                            <flux:table.cell>{{ $payableRow['ambassador']->payout_phone_number }}</flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($payableRow['payableAmount'] === null)
                                    <flux:badge size="sm" color="red">Montant invalide</flux:badge>
                                @else
                                    {{ number_format($payableRow['payableAmount'], 0, ',', ' ') }} FCFA
                                    @unless ($payableRow['canBePaid'])
                                        <flux:badge size="sm" color="zinc">Sous le minimum</flux:badge>
                                    @endunless
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($this->abilities['pay'] && $payableRow['canBePaid'])
                                    <div class="flex justify-end gap-1">
                                        <flux:button
                                            size="sm"
                                            icon="check-circle"
                                            wire:click="openManualPayment({{ $payableRow['ambassador']->id }})"
                                        >Déjà payé</flux:button>
                                        <flux:button
                                            size="sm"
                                            variant="primary"
                                            icon="banknotes"
                                            wire:click="payAmbassador({{ $payableRow['ambassador']->id }})"
                                            wire:confirm="Envoyer {{ number_format($payableRow['payableAmount'], 0, ',', ' ') }} FCFA à {{ $payableRow['ambassador']->full_name }} par Wave ?"
                                        >Payer</flux:button>
                                    </div>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach

                    {{-- Amicales: no Wave number and no minimum, they are always paid by hand --}}
                    @foreach ($this->amicalesWithPayableBalance as $amicalePayableRow)
                        <flux:table.row wire:key="payable-amicale-{{ $amicalePayableRow['amicale']->id }}">
                            <flux:table.cell variant="strong">{{ $amicalePayableRow['amicale']->name }} <flux:badge size="sm" color="cyan">Amicale</flux:badge></flux:table.cell>
                            <flux:table.cell>—</flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($amicalePayableRow['payableAmount'] === null)
                                    <flux:badge size="sm" color="red">Montant invalide</flux:badge>
                                @else
                                    {{ number_format($amicalePayableRow['payableAmount'], 0, ',', ' ') }} FCFA
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($this->abilities['pay'] && $amicalePayableRow['payableAmount'] !== null && $amicalePayableRow['payableAmount'] > 0)
                                    <div class="flex justify-end">
                                        <flux:button size="sm" variant="primary" icon="check-circle" wire:click="openAmicaleManualPayment({{ $amicalePayableRow['amicale']->id }})">Déjà payé</flux:button>
                                    </div>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    <flux:separator class="my-8" variant="subtle" />

    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="lg" level="2">Historique des paiements</flux:heading>

        <div class="w-full sm:w-64">
            <flux:select wire:model.live="statusFilter" placeholder="Tous les statuts">
                <flux:select.option value="">Tous les statuts</flux:select.option>
                @foreach ($this->statusOptions as $statusValue => $statusLabel)
                    <flux:select.option :value="$statusValue">{{ $statusLabel }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </div>

    @if ($this->payouts->isEmpty())
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucun paiement</flux:callout.heading>
            <flux:callout.text>Aucun paiement ne correspond à ce filtre.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Date</flux:table.column>
                    <flux:table.column>Bénéficiaire</flux:table.column>
                    <flux:table.column align="end">Montant</flux:table.column>
                    <flux:table.column align="center">Statut</flux:table.column>
                    <flux:table.column align="center">Tentatives</flux:table.column>
                    <flux:table.column>Détail</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->payouts as $payout)
                        <flux:table.row wire:key="payout-{{ $payout->id }}">
                            <flux:table.cell>{{ $payout->created_at->format('d/m/Y H:i') }}</flux:table.cell>
                            <flux:table.cell variant="strong">{{ $payout->beneficiaryName() }}@if ($payout->amicale_id) <flux:badge size="sm" color="cyan">Amicale</flux:badge>@endif</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($payout->amount, 0, ',', ' ') }} FCFA</flux:table.cell>
                            <flux:table.cell align="center">
                                <flux:badge size="sm" :color="$payout->status->badgeColor()">{{ $payout->status->label() }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell align="center">{{ $payout->attempts_count }} / {{ \App\Models\AmbassadorPayout::MAX_ATTEMPTS }}</flux:table.cell>
                            <flux:table.cell class="max-w-xs whitespace-normal text-sm">
                                @if ($payout->failure_reason)
                                    <span class="text-red-600 dark:text-red-400">{{ $payout->failure_reason }}</span>
                                @elseif ($payout->is_manual)
                                    Payé manuellement ({{ $payout->caisse?->name ?? 'Wave' }}) le {{ $payout->paid_at->format('d/m/Y') }}
                                    @if ($payout->payment_reference)
                                        <div class="text-xs text-zinc-500">Réf. {{ $payout->payment_reference }}</div>
                                    @endif
                                @elseif ($payout->paid_at)
                                    Payé le {{ $payout->paid_at->format('d/m/Y H:i') }}
                                @elseif ($payout->provider_payout_id)
                                    Accepté par Wave, en attente de confirmation
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($this->abilities['pay'] && $payout->canBeSent())
                                    <div class="flex justify-end">
                                        <flux:button
                                            size="sm"
                                            icon="arrow-path"
                                            wire:click="retryPayout({{ $payout->id }})"
                                            wire:confirm="Renvoyer {{ number_format($payout->amount, 0, ',', ' ') }} FCFA à {{ $payout->beneficiaryName() }} par Wave ?"
                                        >Renvoyer</flux:button>
                                    </div>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>

        <div class="mt-4">{{ $this->payouts->links() }}</div>
    @endif

    <flux:modal wire:model.self="showManualPaymentModal" wire:key="manual-payment-modal" class="w-full max-w-lg">
        @if ($this->manualPaymentTarget)
            <form wire:submit="recordManualPayment" class="space-y-6" wire:key="manual-payment-form-{{ $manualPaymentAmbassadorId }}-{{ $manualPaymentAmicaleId }}">
                <div>
                    <flux:heading size="lg">Enregistrer un paiement déjà effectué</flux:heading>
                    <flux:text class="mt-1">
                        {{ $this->manualPaymentTarget['name'] }} — montant payé :
                        <strong>{{ number_format($this->manualPaymentTarget['payableAmount'] ?? 0, 0, ',', ' ') }} FCFA</strong>
                    </flux:text>
                </div>

                <flux:callout icon="information-circle">
                    <flux:callout.text>Tout ce qui est approuvé pour ce bénéficiaire est enregistré comme payé. Cet écran n'envoie aucun argent : utilisez-le quand vous avez déjà payé : le montant sort de la caisse et du compte choisis. Un paiement enregistré ne peut ni être modifié ni supprimé.</flux:callout.text>
                </flux:callout>

                <flux:error name="manualPayment" />

                @include('livewire.back-office.partials.payout-source-fields', ['caisseModel' => 'manualPaymentCaisseId', 'accountModel' => 'manualPaymentAccountId'])

                <flux:field>
                    <flux:label>Date du paiement</flux:label>
                    <flux:input type="date" wire:model="manualPaidOn" max="{{ now()->toDateString() }}" />
                    <flux:error name="manualPaidOn" />
                </flux:field>

                <flux:field>
                    <flux:label>Référence</flux:label>
                    <flux:input wire:model="manualPaymentReference" placeholder="Facultatif : identifiant de transaction Wave / Orange Money" />
                    <flux:error name="manualPaymentReference" />
                </flux:field>

                <flux:field>
                    <flux:label>Note</flux:label>
                    <flux:input wire:model="manualPaymentNote" placeholder="Facultatif" />
                    <flux:error name="manualPaymentNote" />
                </flux:field>

                <div class="flex justify-end gap-2">
                    <flux:button type="button" wire:click="closeManualPayment">Annuler</flux:button>
                    <flux:button type="submit" variant="primary">Enregistrer</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Validation des commissions en attente d'un ambassadeur : toutes cochées par défaut --}}
    <flux:modal wire:model.self="showValidationModal" wire:key="ambassador-validation-modal" class="w-full max-w-4xl">
        @if ($showValidationModal && $validatingAmbassadorId)
            <livewire:back-office.ambassador-earnings-dialog :ambassador-id="$validatingAmbassadorId" :validation-mode="true" :key="'validation-'.$validatingAmbassadorId" />
        @elseif ($showValidationModal && $validatingAmicaleId)
            <livewire:back-office.ambassador-earnings-dialog :amicale-id="$validatingAmicaleId" :validation-mode="true" :key="'validation-amicale-'.$validatingAmicaleId" />
        @endif
    </flux:modal>
</div>
