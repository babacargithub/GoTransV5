@if ($departCard['unavailable'])
    <button
        type="button"
        disabled
        class="bg-brand-cyan text-brand-navy font-semibold px-5 py-2.5 rounded-full opacity-60 cursor-not-allowed"
    >
        Réserver
    </button>
@else
    <a
        href="{{ route('website.bookings.create', array_filter(['depart' => $departCard['depart_id'], 'bus_id' => $busOffer['bus_id']])) }}"
        class="bg-brand-cyan text-brand-navy font-semibold px-5 py-2.5 rounded-full active:brightness-95"
    >
        Réserver
    </a>
@endif
