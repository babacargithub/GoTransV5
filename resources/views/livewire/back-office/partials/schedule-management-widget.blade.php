{{-- Shared "Gestion des rendez-vous" widget: flash message + editable rows + save. Used by DepartList (one départ / bus) and TrajetList (all upcoming départs of a trajet). The host Livewire component provides $scheduleManagementRows, $scheduleManagementFlashMessage, saveScheduleManagementRows() and closeScheduleManagement(). --}}
    @if ($scheduleManagementFlashMessage)
        <flux:callout variant="success" icon="check-circle">
            <flux:callout.text>{{ $scheduleManagementFlashMessage }}</flux:callout.text>
        </flux:callout>
    @endif

    @if (count($scheduleManagementRows) === 0)
        <flux:callout icon="information-circle">
            <flux:callout.text>Aucun rendez-vous configuré pour cette sélection.</flux:callout.text>
        </flux:callout>

        @if ($canAddAllStops ?? false)
            <flux:button
                variant="primary"
                icon="plus"
                wire:click="addAllBusStopSchedules"
                wire:loading.attr="disabled"
                wire:target="addAllBusStopSchedules"
            >
                Ajouter tous les arrêts
            </flux:button>
        @endif
    @else
        <form wire:submit="saveScheduleManagementRows" class="space-y-4">
            <div class="space-y-3">
                @foreach ($scheduleManagementRows as $scheduleManagementRowIndex => $scheduleManagementRow)
                    <div
                        class="grid grid-cols-1 gap-3 rounded-lg border border-zinc-200 p-3 sm:grid-cols-[auto_1fr_1fr_auto] sm:items-start dark:border-zinc-700"
                        wire:key="schedule-row-{{ $scheduleManagementRow['id'] }}"
                    >
                        <flux:field variant="inline" class="sm:pt-7">
                            <flux:switch wire:model="scheduleManagementRows.{{ $scheduleManagementRowIndex }}.isActive" />
                            <flux:label>Actif</flux:label>
                        </flux:field>

                        <flux:field>
                            <flux:label>Arrêt</flux:label>
                            <flux:input readonly variant="filled" value="{{ $scheduleManagementRow['pointDepName'] }}" />
                        </flux:field>

                        <flux:field>
                            <flux:label>Point de rendez-vous</flux:label>
                            <flux:input wire:model="scheduleManagementRows.{{ $scheduleManagementRowIndex }}.rendezVousPoint" />
                            <flux:error name="scheduleManagementRows.{{ $scheduleManagementRowIndex }}.rendezVousPoint" />
                        </flux:field>

                        <flux:field>
                            <flux:label>Heure</flux:label>
                            <flux:input type="time" wire:model="scheduleManagementRows.{{ $scheduleManagementRowIndex }}.rendezVousSchedule" />
                            <flux:error name="scheduleManagementRows.{{ $scheduleManagementRowIndex }}.rendezVousSchedule" />
                        </flux:field>
                    </div>
                @endforeach
            </div>

            <div class="flex justify-end gap-2">
                <flux:button variant="ghost" wire:click="closeScheduleManagement">Fermer</flux:button>
                <flux:button type="submit" variant="primary">Enregistrer les modifications</flux:button>
            </div>
        </form>
    @endif

    @if (count($scheduleManagementRows) === 0)
        <div class="flex justify-end">
            <flux:button variant="ghost" wire:click="closeScheduleManagement">Fermer</flux:button>
        </div>
    @endif
