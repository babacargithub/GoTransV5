<div class="mx-auto w-full max-w-6xl">
    <div>
        <flux:heading size="xl" level="1">Statistiques des ambassadeurs</flux:heading>
        <flux:text class="mt-1">Classés par nombre de nouveaux clients</flux:text>
    </div>

    <flux:separator class="my-6" variant="subtle" />

    @if ($this->ambassadorStatistics->isEmpty())
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucun ambassadeur</flux:callout.heading>
            <flux:callout.text>Aucun ambassadeur actif pour le moment.</flux:callout.text>
        </flux:callout>
    @else
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->ambassadorStatistics as $ambassador)
                <flux:card wire:key="ambassador-statistics-{{ $ambassador->id }}" class="space-y-4">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <flux:badge size="sm" color="zinc">{{ $loop->iteration }}</flux:badge>
                                <flux:heading class="truncate">{{ $ambassador->full_name }}</flux:heading>
                            </div>
                            <flux:text size="sm" class="mt-1 font-mono">{{ $ambassador->code }}</flux:text>
                        </div>
                        <div class="flex shrink-0 flex-col items-end gap-1">
                            <flux:badge size="sm" :color="$ambassador->status->badgeColor()">{{ $ambassador->status->label() }}</flux:badge>
                            @unless ($ambassador->isRewardedByCommission())
                                <flux:badge size="sm" color="purple">{{ $ambassador->reward_type->label() }}</flux:badge>
                            @endunless
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <flux:text size="sm">Nouveaux clients</flux:text>
                            <flux:heading size="xl">{{ $ambassador->new_customers_count }}</flux:heading>
                        </div>
                        <div>
                            <flux:text size="sm">Réservations clients existants</flux:text>
                            <flux:heading size="xl">{{ $ambassador->existing_customer_bookings_count }}</flux:heading>
                        </div>
                        <div>
                            <flux:text size="sm">Commissions en attente</flux:text>
                            <flux:heading>{{ number_format((int) $ambassador->pending_commissions_amount, 0, ',', ' ') }} FCFA</flux:heading>
                        </div>
                        <div>
                            <flux:text size="sm">Commissions payées</flux:text>
                            <flux:heading>{{ number_format((int) $ambassador->paid_commissions_amount, 0, ',', ' ') }} FCFA</flux:heading>
                        </div>
                    </div>
                </flux:card>
            @endforeach
        </div>
    @endif
</div>
