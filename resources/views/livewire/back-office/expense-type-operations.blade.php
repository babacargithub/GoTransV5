@php
    $formatFcfa = fn (int $amount): string => number_format($amount, 0, ',', ' ').' FCFA';
    $periodLabel = $dateFrom !== '' && $dateTo !== ''
        ? 'Du '.\Illuminate\Support\Carbon::parse($dateFrom)->locale('fr')->translatedFormat('d F Y').' au '.\Illuminate\Support\Carbon::parse($dateTo)->locale('fr')->translatedFormat('d F Y')
        : 'Toute la période';
@endphp

<div class="mx-auto w-full max-w-7xl">
    <flux:button :href="$this->backToReportUrl()" wire:navigate variant="ghost" icon="arrow-left" size="sm" class="-ms-2 mb-2">Retour au bilan</flux:button>

    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ $this->expenseTypeName() }}</flux:heading>
            <flux:text class="mt-1">Dépenses · {{ $periodLabel }}</flux:text>
        </div>

        <div class="w-full sm:w-72">
            <flux:select wire:model.live="selectedExpenseTypeFilter" label="Type de dépense" data-test="expense-type-filter">
                <flux:select.option value="all">Tous</flux:select.option>
                @foreach ($this->selectableExpenseTypes as $selectableExpenseType)
                    <flux:select.option :value="(string) $selectableExpenseType->id" wire:key="expense-type-option-{{ $selectableExpenseType->id }}">{{ $selectableExpenseType->name }}</flux:select.option>
                @endforeach
                <flux:select.option value="unclassified">Non classé</flux:select.option>
            </flux:select>
        </div>
    </div>

    <flux:separator class="my-6" variant="subtle" />

    @if (count($this->operationRows) === 0)
        <flux:callout icon="information-circle">
            <flux:callout.text>{{ $showsAllExpenseTypes ? 'Aucune dépense sur cette période.' : 'Aucune opération pour ce type de dépense sur cette période.' }}</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Date</flux:table.column>
                    <flux:table.column>Libellé</flux:table.column>
                    @if ($showsAllExpenseTypes)
                        <flux:table.column>Type</flux:table.column>
                    @endif
                    <flux:table.column>Caisse</flux:table.column>
                    <flux:table.column>Compte</flux:table.column>
                    <flux:table.column>Saisi par</flux:table.column>
                    <flux:table.column align="end">Montant</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->operationRows as $operationRow)
                        <flux:table.row wire:key="expense-operation-{{ $operationRow['id'] }}">
                            <flux:table.cell class="whitespace-nowrap">
                                {{ $operationRow['date'] }}
                                @if ($operationRow['countedForMonth'])
                                    <flux:badge size="sm" color="amber" class="ms-1">Compte pour {{ $operationRow['countedForMonth'] }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell variant="strong">{{ $operationRow['label'] }}</flux:table.cell>
                            @if ($showsAllExpenseTypes)
                                <flux:table.cell>{{ $operationRow['expenseTypeName'] }}</flux:table.cell>
                            @endif
                            <flux:table.cell>{{ $operationRow['caisseNames'] }}</flux:table.cell>
                            <flux:table.cell>{{ $operationRow['accountName'] }}</flux:table.cell>
                            <flux:table.cell>{{ $operationRow['userName'] }}</flux:table.cell>
                            <flux:table.cell align="end" class="whitespace-nowrap">{{ $formatFcfa($operationRow['amount']) }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach

                    <flux:table.row>
                        <flux:table.cell :colspan="$showsAllExpenseTypes ? 6 : 5" variant="strong">Total ({{ count($this->operationRows) }} opération(s))</flux:table.cell>
                        <flux:table.cell align="end" variant="strong" class="whitespace-nowrap" data-test="operations-total">{{ $formatFcfa($this->totalAmount) }}</flux:table.cell>
                    </flux:table.row>
                </flux:table.rows>
            </flux:table>
        </div>
    @endif
</div>
