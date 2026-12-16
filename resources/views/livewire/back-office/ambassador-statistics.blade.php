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
                <div wire:key="ambassador-statistics-{{ $ambassador->id }}" class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-xs font-semibold dark:bg-zinc-800">{{ $loop->iteration }}</span>
                                <span class="truncate font-semibold">{{ $ambassador->full_name }}</span>
                            </div>
                            <div class="mt-1 font-mono text-xs text-zinc-500">{{ $ambassador->code }}</div>
                        </div>
                        <div class="flex shrink-0 flex-col items-end gap-1">
                            <flux:badge size="sm" :color="$ambassador->status->badgeColor()">{{ $ambassador->status->label() }}</flux:badge>
                            @unless ($ambassador->isRewardedByCommission())
                                <flux:badge size="sm" color="purple">{{ $ambassador->reward_type->label() }}</flux:badge>
                            @endunless
                        </div>
                    </div>

                    <div class="mt-4 grid grid-cols-2 gap-3 text-sm">
                        <div>
                            <div class="text-zinc-500">Nouveaux clients</div>
                            <div class="text-2xl font-semibold">{{ $ambassador->new_customers_count }}</div>
                        </div>
                        <div>
                            <div class="text-zinc-500">Réservations clients existants</div>
                            <div class="text-2xl font-semibold">{{ $ambassador->existing_customer_bookings_count }}</div>
                        </div>
                        <div>
                            <div class="text-zinc-500">Commissions en attente</div>
                            <div class="font-semibold">{{ number_format((int) $ambassador->pending_commissions_amount, 0, ',', ' ') }} <span class="text-xs font-normal text-zinc-500">FCFA</span></div>
                        </div>
                        <div>
                            <div class="text-zinc-500">Commissions payées</div>
                            <div class="font-semibold">{{ number_format((int) $ambassador->paid_commissions_amount, 0, ',', ' ') }} <span class="text-xs font-normal text-zinc-500">FCFA</span></div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
