<details class="relative" data-hours-popover>
    <summary class="flex items-center gap-1 rounded-full border border-brand-navy px-3 py-2 text-sm font-semibold text-brand-navy cursor-pointer list-none whitespace-nowrap active:bg-brand-cyan/20">
        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 2"/>
        </svg>
        <span>Heures</span>
    </summary>
    {{-- One line per pickup point, e.g. "Thies -- 8h00 devant la mairie" (Bus::pointDepartsWithSchedules). --}}
    <ul class="absolute bottom-full left-1/2 z-10 mb-2 w-64 -translate-x-1/2 divide-y divide-line rounded-xl border border-line bg-white px-3 py-1 text-xs shadow-lg">
        @forelse ($pointDeparts as $pointDepartWithSchedule)
            <li class="py-1.5 text-brand-navy">{{ $pointDepartWithSchedule }}</li>
        @empty
            <li class="py-1.5 text-muted-foreground">Départ à {{ $time }}</li>
        @endforelse
    </ul>
</details>
