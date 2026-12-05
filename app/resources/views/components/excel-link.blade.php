@props(['year'])
<a {{ $attributes->class(['button', 'excel-button']) }} href="{{ route('summary.export', ['year' => $year]) }}">
    <x-excel-icon /> {{ $slot }}
</a>
