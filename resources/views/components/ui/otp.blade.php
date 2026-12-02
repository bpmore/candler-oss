@props(['label' => 'Authentication code', 'name' => 'code', 'length' => 6])
<x-ui.input :name="$name" :label="$label" :maxlength="$length" inputmode="numeric" autocomplete="one-time-code" {{ $attributes->except('label:sr-only') }} />
