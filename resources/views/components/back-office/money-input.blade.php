{{-- Amount input showing space-separated thousands while typing; the Livewire property gets the plain number. --}}
@props(['property'])

<flux:input
    type="text"
    inputmode="numeric"
    autocomplete="off"
    placeholder="0"
    {{ $attributes }}
    x-on:input="
        const digits = $event.target.value.replace(/\D/g, '');
        $event.target.value = digits.replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
        $wire.set('{{ $property }}', digits === '' ? null : Number(digits));
    "
/>
