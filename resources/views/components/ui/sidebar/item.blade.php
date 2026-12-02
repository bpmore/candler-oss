@props(['href', 'icon' => null, 'current' => false, 'label' => null])
<a href="{{ $href }}" @if ($current) aria-current="page" @endif @if ($label) aria-label="{{ $label }}" @endif {{ $attributes->class(['c-nav-item']) }}>
    @if ($icon)<x-ui.icon :name="$icon" />@endif
    {{ $slot }}
</a>
