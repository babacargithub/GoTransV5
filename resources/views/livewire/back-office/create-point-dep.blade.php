<div class="mx-auto w-full max-w-2xl">
    <flux:button
        :href="route('back-office.point-deps.index')"
        variant="ghost"
        size="sm"
        icon="arrow-left"
        class="mb-4"
    >
        Retour aux points de départ
    </flux:button>

    <flux:heading size="xl" level="1">Nouveau point de départ</flux:heading>

    @if ($errorMessage)
        <flux:callout class="mt-4" variant="danger" icon="exclamation-triangle" wire:key="create-point-dep-error">
            <flux:callout.text>{{ $errorMessage }}</flux:callout.text>
        </flux:callout>
    @endif

    <flux:separator class="my-6" variant="subtle" />

    <form wire:submit="save" class="space-y-6">
        <flux:field>
            <flux:label>Trajet</flux:label>
            <flux:select wire:model.live="trajetId" placeholder="Choisir un trajet…">
                @foreach ($this->trajetOptions as $trajetOption)
                    <flux:select.option :value="$trajetOption['id']" wire:key="trajet-option-{{ $trajetOption['id'] }}">{{ $trajetOption['name'] }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="trajetId" />
        </flux:field>

        <flux:field>
            <flux:label>Itinéraire (facultatif)</flux:label>
            <flux:select wire:model="itineraryId" placeholder="Aucun itinéraire">
                <flux:select.option value="">Aucun itinéraire</flux:select.option>
                @foreach ($this->itineraryOptions as $itineraryOption)
                    <flux:select.option :value="$itineraryOption['id']" wire:key="itinerary-option-{{ $itineraryOption['id'] }}">{{ $itineraryOption['name'] }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:description>Le point sera ajouté à cet itinéraire.</flux:description>
            <flux:error name="itineraryId" />
        </flux:field>

        <flux:field>
            <flux:label>Nom</flux:label>
            <flux:input wire:model="pointDepName" />
            <flux:error name="pointDepName" />
        </flux:field>

        <div class="grid gap-6 sm:grid-cols-2">
            <flux:field>
                <flux:label>Heure du matin</flux:label>
                <flux:input type="time" wire:model="morningSchedule" />
                <flux:error name="morningSchedule" />
            </flux:field>

            <flux:field>
                <flux:label>Heure du soir</flux:label>
                <flux:input type="time" wire:model="eveningSchedule" />
                <flux:error name="eveningSchedule" />
            </flux:field>
        </div>

        <flux:field>
            <flux:label>Arrêt bus</flux:label>
            <flux:input wire:model="busStop" />
            <flux:error name="busStop" />
        </flux:field>

        <div class="grid gap-6 sm:grid-cols-2">
            <flux:field>
                <flux:label>Ville</flux:label>
                <flux:input wire:model="city" />
                <flux:error name="city" />
            </flux:field>

            <flux:field>
                <flux:label>Prix du ticket</flux:label>
                <flux:input type="number" wire:model="ticketPrice" />
                <flux:error name="ticketPrice" />
            </flux:field>
        </div>

        <div class="flex items-center justify-end gap-2">
            <flux:button :href="route('back-office.point-deps.index')" variant="ghost">Annuler</flux:button>
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                Créer le point de départ
            </flux:button>
        </div>
    </form>
</div>
