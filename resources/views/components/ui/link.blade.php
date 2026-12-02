@props(['href' => null])
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class(['c-link']) }}>{{ $slot }}</a>
@else
    <button type="button" {{ $attributes->class(['c-link']) }}>{{ $slot }}</button>
@endif
