@props(['name', 'href' => null])
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class(['c-brand']) }}>{{ $slot }}<span>{{ $name }}</span></a>
@else
    <span {{ $attributes->class(['c-brand']) }}>{{ $slot }}<span>{{ $name }}</span></span>
@endif
