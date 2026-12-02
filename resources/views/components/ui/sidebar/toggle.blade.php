@props(['icon' => 'bars-2', 'inset' => null])
<x-ui.button
    :icon="$icon"
    variant="quiet"
    aria-label="{{ __('Open navigation') }}"
    aria-controls="app-navigation"
    x-data
    x-bind:aria-expanded="$store.navigation.open"
    x-on:click="$store.navigation.toggle($el)"
    {{ $attributes }}
/>
