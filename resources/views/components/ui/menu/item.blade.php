@props(['as' => null, 'href' => null, 'type' => 'button', 'icon' => null])
<x-ui.button :href="$href" :type="$type" variant="quiet" :icon="$icon" {{ $attributes->class(['c-menu-item']) }}>{{ $slot }}</x-ui.button>
