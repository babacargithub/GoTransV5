{{--
    "Format de contact" dialog, shared by the départ menu and the bus "3 dots"
    menu (see App\Livewire\BackOffice\DepartList::openContactExport). Lets a
    back-office user copy the phone numbers of a point de départ's customers
    to paste into a messaging app (iMessage & co.) for bulk texts — ETAs,
    embouteillages...
--}}
<flux:modal wire:model.self="showContactExportModal" wire:key="contact-export-modal" class="w-full max-w-lg">
    <div x-data="{ copied: false }" class="space-y-6">
        <div>
            <flux:heading size="lg">Format de contact</flux:heading>
            <flux:text class="mt-1">{{ $this->contactExportLabel() }}</flux:text>
        </div>

        <flux:field>
            <flux:label>Points de départ</flux:label>
            @if (count($this->contactExportPointDepOptions) === 0)
                <flux:text class="text-sm text-zinc-500 dark:text-zinc-400">
                    Aucune réservation pour cette sélection.
                </flux:text>
            @else
                <flux:checkbox.group wire:model.live="contactExportSelectedPointDepIds" class="max-h-48 space-y-2 overflow-y-auto">
                    @foreach ($this->contactExportPointDepOptions as $pointDepOption)
                        <flux:checkbox
                            :value="$pointDepOption['id']"
                            :label="$pointDepOption['name'].' ('.$pointDepOption['bookingsCount'].')'"
                            wire:key="contact-export-point-dep-{{ $pointDepOption['id'] }}"
                        />
                    @endforeach
                </flux:checkbox.group>
            @endif
        </flux:field>

        @php($contactExportPhoneNumbers = $this->contactExportPhoneNumbers)

        @if (count($contactExportPhoneNumbers) === 0)
            <flux:callout icon="information-circle">
                <flux:callout.text>Aucun numéro pour cette sélection.</flux:callout.text>
            </flux:callout>
        @else
            <flux:field>
                <flux:label>{{ count($contactExportPhoneNumbers) }} numéro(s)</flux:label>
                <flux:textarea readonly rows="4" class="font-mono text-xs" x-ref="contactExportNumbers">{{ $this->contactExportFormattedText() }}</flux:textarea>
            </flux:field>

            <flux:button
                icon="clipboard-document"
                variant="primary"
                x-on:click="navigator.clipboard.writeText($refs.contactExportNumbers.value).then(() => { copied = true; setTimeout(() => copied = false, 2000); })"
            >
                <span x-text="copied ? 'Copié !' : 'Copier les numéros'"></span>
            </flux:button>
        @endif

        <div class="flex justify-end">
            <flux:button variant="ghost" wire:click="closeContactExport">Fermer</flux:button>
        </div>
    </div>
</flux:modal>
