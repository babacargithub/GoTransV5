<div class="space-y-4">
    <div>
        <flux:heading size="lg" level="2">Gains de {{ $this->beneficiaryName }}</flux:heading>
        <flux:text class="mt-1">
            @if ($validationMode)
                Toutes les commissions en attente sont cochées : décochez celles à ne pas valider. Valider une commission la rend payable sans attendre la fin de son délai.
            @else
                Approuver un gain en attente le rend payable sans attendre la fin de son délai.
            @endif
        </flux:text>
    </div>

    <x-flash-toasts />

    @if ($validationMode)
        @if ($this->canApproveEarnings() && $this->pendingEarnings->isNotEmpty())
            <div class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:field>
                    <flux:label>Motif de la validation</flux:label>
                    <flux:input wire:model="approvalReason" />
                    <flux:error name="approvalReason" />
                    <flux:error name="selectedEarningIds" />
                </flux:field>

                <div class="flex justify-end">
                    <flux:button
                        variant="primary"
                        icon="check"
                        wire:click="approveSelectedEarnings"
                        wire:confirm="Valider {{ count($selectedEarningIds) }} commission(s) ? Elles deviendront payables."
                        wire:loading.attr="disabled"
                        wire:target="approveSelectedEarnings"
                    >Tout valider ({{ count($selectedEarningIds) }})</flux:button>
                </div>
            </div>
        @endif
    @else
        <flux:select wire:model.live="statusFilter" aria-label="Filtrer les gains">
            <flux:select.option value="">Tous les gains</flux:select.option>
            @foreach (\App\Enums\AmbassadorEarningStatus::cases() as $earningStatus)
                <flux:select.option value="{{ $earningStatus->value }}">{{ $earningStatus->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    @endif

    @php($earningsToDisplay = $validationMode ? $this->pendingEarnings : $this->earnings)

    @if ($earningsToDisplay->isEmpty())
        <flux:callout icon="information-circle">
            <flux:callout.text>Aucun gain pour ce filtre.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    @if ($this->canApproveEarnings() || $this->canCancelEarnings())
                        <flux:table.column>
                            <flux:checkbox wire:click="toggleAllPendingOfPage" aria-label="Sélectionner les gains en attente de la page" />
                        </flux:table.column>
                    @endif
                    <flux:table.column>Gain</flux:table.column>
                    <flux:table.column align="end">Montant</flux:table.column>
                    <flux:table.column>Échéance</flux:table.column>
                    <flux:table.column align="center">Statut</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($earningsToDisplay as $earning)
                        <flux:table.row wire:key="dialog-earning-{{ $earning->id }}">
                            @if ($this->canApproveEarnings() || $this->canCancelEarnings())
                                <flux:table.cell>
                                    @if ($earning->status === \App\Enums\AmbassadorEarningStatus::Pending)
                                        <flux:checkbox wire:model.live="selectedEarningIds" value="{{ $earning->id }}" aria-label="Sélectionner ce gain" />
                                    @endif
                                </flux:table.cell>
                            @endif
                            <flux:table.cell>
                                <div class="font-medium">{{ $earning->type->label() }}</div>
                                @if ($earning->label)
                                    <div class="text-xs text-zinc-500">{{ $earning->label }}</div>
                                @endif
                                @if ($earning->early_approval_reason)
                                    <div class="text-xs text-zinc-500">Approuvé avant échéance : {{ $earning->early_approval_reason }}</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($earning->amount, 0, ',', ' ') }} FCFA</flux:table.cell>
                            <flux:table.cell>{{ ($earning->approved_at ?? $earning->approvable_at)?->format('d/m/Y H:i') ?? '—' }}</flux:table.cell>
                            <flux:table.cell align="center">
                                <flux:badge size="sm" :color="$earning->status->badgeColor()">{{ $earning->status->label() }}</flux:badge>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>

        @unless ($validationMode)
            <div>{{ $this->earnings->links() }}</div>
        @endunless
    @endif

    @if (! $validationMode && $this->canApproveEarnings() && count($selectedEarningIds) > 0)
        <div class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:field>
                <flux:label>Motif de l'approbation ({{ count($selectedEarningIds) }} gain(s) sélectionné(s))</flux:label>
                <flux:input wire:model="approvalReason" placeholder="Ex. test bêta validé par l'équipe" />
                <flux:error name="approvalReason" />
                <flux:error name="selectedEarningIds" />
            </flux:field>

            <div class="flex justify-end">
                <flux:button
                    variant="primary"
                    icon="check"
                    wire:click="approveSelectedEarnings"
                    wire:confirm="Approuver {{ count($selectedEarningIds) }} gain(s) avant leur échéance ? Ils deviendront payables."
                    wire:loading.attr="disabled"
                    wire:target="approveSelectedEarnings"
                >Approuver la sélection</flux:button>
            </div>
        </div>
    @endif
    @if ($this->canCancelEarnings() && count($selectedEarningIds) > 0)
        <div class="space-y-3 rounded-lg border border-red-200 p-4 dark:border-red-900">
            <flux:field>
                <flux:label>Motif de l'annulation ({{ count($selectedEarningIds) }} commission(s) cochée(s))</flux:label>
                <flux:description>Les commissions cochées ne seront jamais payées : le montant mis de côté pour elles retourne au compte Charges.</flux:description>
                <flux:input wire:model="cancellationReason" placeholder="Ex. réservation frauduleuse" />
                <flux:error name="cancellationReason" />
                <flux:error name="cancellation" />
            </flux:field>

            <div class="flex justify-end">
                <flux:button
                    variant="danger"
                    icon="x-mark"
                    wire:click="cancelSelectedEarnings"
                    wire:confirm="Annuler {{ count($selectedEarningIds) }} commission(s) ? Elles ne seront jamais payées et leur montant retournera au compte Charges. Cette action est définitive."
                    wire:loading.attr="disabled"
                    wire:target="cancelSelectedEarnings"
                >Annuler les commissions</flux:button>
            </div>
        </div>
    @endif
</div>
