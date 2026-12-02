@props(['sticky' => false, 'collapsible' => null])
<aside
    id="app-navigation"
    aria-label="{{ __('Application navigation') }}"
    x-data
    x-bind:class="{ 'c-sidebar-mobile-open': $store.navigation.open }"
    x-on:keydown.escape.window="if ($store.navigation.open) $store.navigation.close(true)"
    {{ $attributes->class(['c-sidebar']) }}
>{{ $slot }}</aside>
