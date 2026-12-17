{{--
    Customer tag pill. `color` is a hex value (#rrggbb) chosen with the colour picker;
    the text switches between white and near-black so it stays readable on any colour.
--}}
@props(['color' => '#71717a'])

@php
    $hexColor = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $color) ? $color : '#71717a';
    $redChannel = hexdec(substr($hexColor, 1, 2));
    $greenChannel = hexdec(substr($hexColor, 3, 2));
    $blueChannel = hexdec(substr($hexColor, 5, 2));
    $perceivedBrightness = ($redChannel * 299 + $greenChannel * 587 + $blueChannel * 114) / 1000;
    $textColor = $perceivedBrightness > 150 ? '#18181b' : '#ffffff';
@endphp

<span {{ $attributes->class('inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium') }} style="background-color: {{ $hexColor }}; color: {{ $textColor }};">{{ $slot }}</span>
