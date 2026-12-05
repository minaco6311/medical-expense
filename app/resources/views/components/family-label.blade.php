@props(['name', 'color' => null])
@php($color = \App\Models\FamilyMember::displayColor($color))
@if ($color)
    <span {{ $attributes->class(['family-label', 'family-label--legacy' => ! isset(\App\Models\FamilyMember::PALETTE[$color])]) }}
          style="--family-color: {{ $color }}">{{ $name }}</span>
@else
    <span {{ $attributes }}>{{ $name }}</span>
@endif
