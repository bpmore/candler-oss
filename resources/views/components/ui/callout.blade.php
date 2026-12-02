@props(['variant' => null, 'icon' => null, 'heading'])
<div role="status" {{ $attributes->class(['c-callout', 'c-error' => $variant === 'danger']) }}>
    @if ($icon)<x-ui.icon :name="$icon" />@endif
    {{ $heading }}
</div>
