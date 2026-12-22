@php
    use Illuminate\Support\Carbon;

    $trajetLabel = $trajet->public_name ?? $trajet->name;
    $routeDescription = $trajet->departure_city && $trajet->arrival_city
        ? "{$trajet->departure_city} vers {$trajet->arrival_city}"
        : $trajetLabel;

    // One card per départ (CaravaneDepartsResource), listing each of its buses with its own price,
    // pickup hours and "Réserver" button.
    $departCards = collect($trajetDeparts['departs'] ?? [])->map(function (array $depart) {
        $departDate = Carbon::parse($depart['date'])->locale('fr');
        // A départ/bus stays bookable when it's full or closed — the backend puts the customer
        // on the waiting list instead of rejecting them (see StudentBooking's docblock), so
        // neither state greys out the card. Only a départ that has already left is a hard block.
        $departUnavailable = (bool) ($depart['is_passed'] ?? false);
        $time = $departDate->format('H\hi');

        $busOffers = collect($depart['buses'] ?? [])->map(fn (array $bus) => [
            'key' => 'depart-'.$depart['id'].'-bus-'.$bus['id'],
            'bus_id' => $bus['id'],
            'point_departs' => $bus['point_departs'] ?? [],
            'bus_type' => $bus['name'] ?? 'Bus',
            'climatise' => (bool) ($bus['climatise'] ?? false),
            'price' => $bus['ticket_price'] ?? $depart['ticket_price'] ?? null,
        ]);

        if ($busOffers->isEmpty()) {
            $busOffers = collect([[
                'key' => 'depart-'.$depart['id'],
                'bus_id' => null,
                'point_departs' => [],
                'bus_type' => 'Bus',
                'climatise' => false,
                'price' => $depart['ticket_price'] ?? null,
            ]]);
        }

        return [
            'depart_id' => $depart['id'],
            'name' => $depart['name'],
            'date_label' => ucfirst($departDate->translatedFormat('l j F Y')),
            'time' => $time,
            'promotional_message' => ($depart['show_promotional_message'] ?? false) ? ($depart['promotional_message'] ?? null) : null,
            'unavailable' => $departUnavailable,
            'bus_offers' => $busOffers->all(),
        ];
    })->values();
@endphp

<x-layouts.website
    :title="$trajetLabel.' — Départs en bus | Globe One Transport'"
    :description="'Consultez les prochains départs en bus pour la caravane '.$routeDescription.' et réservez votre billet avec Globe One Transport.'"
>
    <section class="max-w-3xl mx-auto px-4 py-10 text-brand-navy">
        <nav aria-label="Fil d'Ariane" class="mb-6 text-sm">
            <a href="{{ route('website.home') }}" class="underline">Caravanes</a>
            <span aria-hidden="true"> / </span>
            <span>{{ $trajetLabel }}</span>
        </nav>

        <header class="mb-8">
            <h1 class="text-3xl font-bold">Départs — {{ $trajetLabel }}</h1>
            @if ($trajet->departure_city && $trajet->arrival_city)
                <p class="mt-1 text-lg">{{ $trajet->departure_city }} → {{ $trajet->arrival_city }}</p>
            @endif
        </header>

        {{-- Timeline of departures --}}
        <div class="relative pl-5">
            <div class="absolute left-[5px] top-3 bottom-3 w-px bg-line"></div>

            @forelse ($departCards as $departCard)
                @php($hasSeveralBuses = count($departCard['bus_offers']) > 1)
                <div class="relative {{ ! $loop->last ? 'mb-4' : '' }}">
                    <span class="absolute -left-5 top-5 w-3 h-3 rounded-full bg-brand-navy"></span>

                    <div @class([
                        'rounded-2xl border-[0.4px] border-brand-cyan bg-white p-4 shadow-[0_4px_14px_rgba(29,200,254,0.25)]',
                        'opacity-60' => $departCard['unavailable'],
                    ])>
                        @if ($hasSeveralBuses)
                            {{-- Several bus types: one card, one row (label, price, hours, Réserver) per bus. --}}
                            <div class="flex items-start gap-3">
                                @include('website.caravanes.partials.bus-icon')
                                <div class="flex-1 min-w-0">
                                    <p class="font-semibold text-base leading-snug break-words text-brand-navy">{{ $departCard['name'] }}</p>
                                    <p class="text-sm text-muted-foreground mt-0.5">
                                        {{ $departCard['date_label'] }}
                                        @if ($departCard['unavailable'])
                                            · Terminé
                                        @endif
                                    </p>
                                    @if (! empty($departCard['promotional_message']))
                                        <p class="mt-1.5 text-xs text-brand-cyan">{!! $departCard['promotional_message'] !!}</p>
                                    @endif
                                </div>
                                @include('website.caravanes.partials.share-link', ['dateLabel' => $departCard['date_label']])
                            </div>

                            <div class="mt-3 divide-y divide-line border-t border-line pl-4">
                                @foreach ($departCard['bus_offers'] as $busOffer)
                                    <div class="py-3 last:pb-0">
                                        <div class="flex items-center justify-between gap-3">
                                            <div class="flex min-w-0 flex-wrap items-center gap-1.5">
                                                {{-- Every bus is labelled (ordinary one included) so customers can tell them apart. --}}
                                                <span class="inline-flex items-center rounded-full bg-brand-navy px-2.5 py-0.5 text-xs font-semibold text-white">
                                                    {{ $busOffer['bus_type'] }}
                                                </span>
                                                @if ($busOffer['climatise'])
                                                    <span class="inline-flex items-center rounded-full bg-brand-cyan/30 px-2.5 py-0.5 text-xs font-semibold text-brand-navy">Climatisé</span>
                                                @endif
                                            </div>
                                            @if (! is_null($busOffer['price']))
                                                <p class="flex-shrink-0 whitespace-nowrap text-right font-semibold text-brand-navy">
                                                    {{ number_format($busOffer['price'], 0, ',', ' ') }}
                                                    <span class="text-muted-foreground text-xs font-normal">CFA</span>
                                                </p>
                                            @endif
                                        </div>
                                        <div class="mt-3 flex items-center justify-end gap-2">
                                            @include('website.caravanes.partials.hours-popover', ['pointDeparts' => $busOffer['point_departs'], 'time' => $departCard['time']])
                                            @include('website.caravanes.partials.reserver-button', ['departCard' => $departCard, 'busOffer' => $busOffer])
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            {{-- Single bus type: the original compact card. --}}
                            @php($busOffer = $departCard['bus_offers'][0])
                            <div class="flex items-start gap-3">
                                @include('website.caravanes.partials.bus-icon')
                                <div class="flex-1 min-w-0">
                                    <p class="font-semibold text-base leading-snug break-words text-brand-navy">{{ $departCard['name'] }}</p>
                                    <p class="text-sm text-muted-foreground mt-0.5">
                                        {{ $departCard['date_label'] }}
                                        @if ($departCard['unavailable'])
                                            · Terminé
                                        @endif
                                    </p>
                                    <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                        @if (strcasecmp(trim($busOffer['bus_type']), 'Bus non climatisé') !== 0)
                                            <span class="inline-flex items-center rounded-full bg-brand-navy px-2.5 py-0.5 text-xs font-semibold text-white">{{ $busOffer['bus_type'] }}</span>
                                        @endif
                                        @if ($busOffer['climatise'])
                                            <span class="inline-flex items-center rounded-full bg-brand-cyan/30 px-2.5 py-0.5 text-xs font-semibold text-brand-navy">Climatisé</span>
                                        @endif
                                    </div>
                                    @if (! empty($departCard['promotional_message']))
                                        <p class="mt-1.5 text-xs text-brand-cyan">{!! $departCard['promotional_message'] !!}</p>
                                    @endif
                                </div>
                                <div class="text-right flex-shrink-0">
                                    @if (! is_null($busOffer['price']))
                                        <p class="font-semibold text-lg text-brand-navy">{{ number_format($busOffer['price'], 0, ',', ' ') }}</p>
                                        <p class="text-muted-foreground text-xs">CFA</p>
                                    @endif
                                </div>
                            </div>

                            <div class="flex items-center justify-between gap-2 mt-3 pt-3 border-t border-line">
                                @include('website.caravanes.partials.share-link', ['dateLabel' => $departCard['date_label']])
                                @include('website.caravanes.partials.hours-popover', ['pointDeparts' => $busOffer['point_departs'], 'time' => $departCard['time']])
                                @include('website.caravanes.partials.reserver-button', ['departCard' => $departCard, 'busOffer' => $busOffer])
                            </div>
                        @endif
                    </div>
                </div>
            @empty
                <p class="text-center text-muted-foreground text-sm py-10">
                    Aucun départ n'est programmé pour cette caravane pour l'instant.
                </p>
            @endforelse
        </div>
    </section>
<script>
    document.addEventListener('click', function (event) {
        document.querySelectorAll('details[data-hours-popover][open]').forEach(function (popover) {
            if (! popover.contains(event.target)) {
                popover.removeAttribute('open');
            }
        });
    });
</script>
</x-layouts.website>
