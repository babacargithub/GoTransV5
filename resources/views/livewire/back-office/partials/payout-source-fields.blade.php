{{-- Caisse and account of a manual payout. Props: $caisseModel, $accountModel (Livewire property names) --}}
<flux:field>
    <flux:label>Caisse à débiter</flux:label>
    <flux:select wire:model="{{ $caisseModel }}">
        <flux:select.option value="">Sélectionner une caisse</flux:select.option>
        @foreach ($this->caisseOptions as $caisseOption)
            <flux:select.option :value="$caisseOption->id">{{ $caisseOption->name }} — {{ number_format($caisseOption->balance, 0, ',', ' ') }} FCFA</flux:select.option>
        @endforeach
    </flux:select>
    <flux:error name="{{ $caisseModel }}" />
</flux:field>

<flux:field>
    <flux:label>Compte à débiter</flux:label>
    <flux:select wire:model="{{ $accountModel }}">
        <flux:select.option value="">Sélectionner un compte</flux:select.option>
        @foreach ($this->accountOptions as $accountOption)
            <flux:select.option :value="$accountOption->id">{{ $accountOption->name }} — {{ number_format($accountOption->balance, 0, ',', ' ') }} FCFA</flux:select.option>
        @endforeach
    </flux:select>
    <flux:error name="{{ $accountModel }}" />
</flux:field>
