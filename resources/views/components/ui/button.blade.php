@props(['href' => null, 'type' => 'button', 'variant' => 'ordinary', 'size' => 'md', 'icon' => null])
@php
    $style = $attributes->except(['icon:trailing', 'icon:variant'])->class(['c-button', 'c-button-primary' => $variant === 'primary', 'c-button-danger' => $variant === 'danger', 'c-button-quiet' => in_array($variant, ['ghost', 'subtle'], true), 'c-button-small' => $size === 'sm']);
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $style }}>
@else
    <button type="{{ $type }}" {{ $style }}>
@endif
    @if ($icon)<x-ui.icon :name="$icon" />@endif
    {{ $slot }}
    @if ($trail = $attributes->get('icon:trailing'))<x-ui.icon :name="$trail" />@endif
@if ($href)
    </a>
@else
    </button>
@endif
