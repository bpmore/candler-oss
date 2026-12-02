@props(['label' => null, 'id' => null])
@php($id ??= 'select-'.str()->uuid())
<div data-candler-field>
    @if ($label)<label for="{{ $id }}" data-candler-label>{{ $label }}</label>@endif
    <select id="{{ $id }}" data-candler-control {{ $attributes->class(['c-control']) }}>{{ $slot }}</select>
</div>
